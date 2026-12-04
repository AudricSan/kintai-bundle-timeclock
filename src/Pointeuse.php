<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Droits\DroitsMagasin;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Règles du pointage (tables `timeclock_pointages` et `timeclock_corrections`). Tout est revérifié en base à chaque
 * appel : ni un identifiant de pointage, ni un magasin venus du client ne prouvent un droit.
 *
 *  - pointer : pour soi seulement, dans un magasin actif dont on est membre actif et où l'on détient `timeclock.clock` ;
 *    un seul pointage ouvert par employé (imposé par l'index unique sur `ouvert_pour`) ;
 *  - historique : le sien ; liste de gestion : les magasins où l'on détient `timeclock.view` (global = tous) ;
 *  - corriger et supprimer : `timeclock.manage` dans le magasin du pointage, motif obligatoire, journal ; hors périmètre,
 *    un pointage inconnu, supprimé ou de ses propres heures sans droit de gestion répond 404 (aucune fuite) ;
 *  - instants stockés en UTC ; `date_locale` et les saisies de correction suivent le fuseau du magasin.
 */
final class Pointeuse
{
    public const MOTIF_MAX = 255;

    public const LIMITE_LISTE = 200;

    /** Un shift commençant dans les 2 h à venir (ou déjà commencé et non fini) est rattaché à l'entrée. */
    private const TOLERANCE_SHIFT_MINUTES = 120;

    /** Dérive d'horloge tolérée pour une saisie « dans le futur ». */
    private const DERIVE_FUTUR_SECONDES = 120;

    private const FORMAT_BASE = 'Y-m-d H:i:s';

    /**
     * Pointe l'entrée de `$userId`. Sans `$magasinId`, le seul magasin possible est choisi (sinon le choix est exigé).
     * Renvoie l'identifiant du pointage.
     *
     * @throws ValidationException
     */
    public static function entrer(int $userId, ?int $magasinId, ?CarbonImmutable $maintenant = null): int
    {
        $maintenant = self::instant($maintenant);
        $cibles = self::magasinsPointables($userId);

        if ($cibles === []) {
            throw self::erreur('store_id', 'timeclock.error_no_store');
        }

        if ($magasinId === null) {
            if (count($cibles) > 1) {
                throw self::erreur('store_id', 'timeclock.error_store_required');
            }

            $magasinId = (int) array_key_first($cibles);
        } elseif (! isset($cibles[$magasinId])) {
            throw self::erreur('store_id', 'timeclock.error_store_not_allowed');
        }

        $fuseau = (string) DB::table('stores')->where('id', $magasinId)->value('fuseau');
        $shift = DB::table('shifts')
            ->where('user_id', $userId)->where('store_id', $magasinId)->whereNull('deleted_at')
            ->where('debut_utc', '<=', $maintenant->addMinutes(self::TOLERANCE_SHIFT_MINUTES)->format(self::FORMAT_BASE))
            ->where('fin_utc', '>=', $maintenant->format(self::FORMAT_BASE))
            ->orderByDesc('debut_utc')->orderByDesc('id')
            ->value('id');

        try {
            return (int) DB::table('timeclock_pointages')->insertGetId([
                'user_id' => $userId,
                'store_id' => $magasinId,
                'shift_id' => $shift === null ? null : (int) $shift,
                'debut_utc' => $maintenant->format(self::FORMAT_BASE),
                'date_locale' => $maintenant->setTimezone(self::fuseau($fuseau))->format('Y-m-d'),
                'ouvert_pour' => $userId,
                'created_at' => $maintenant->format(self::FORMAT_BASE),
                'updated_at' => $maintenant->format(self::FORMAT_BASE),
            ]);
        } catch (QueryException $e) {
            // Index unique `ouvert_pour` : un pointage est déjà ouvert (y compris pointé à l'instant par un autre onglet).
            if (self::pointageOuvert($userId) !== null) {
                throw self::erreur('store_id', 'timeclock.error_already_open');
            }

            throw $e;
        }
    }

    /**
     * Pointe la sortie du pointage ouvert de `$userId` (sans exiger de nouveau le droit : un employé dont le droit a été
     * retiré ne reste pas bloqué en service). Renvoie l'identifiant du pointage.
     *
     * @throws ValidationException
     */
    public static function sortir(int $userId, ?CarbonImmutable $maintenant = null): int
    {
        $maintenant = self::instant($maintenant);
        $ouvert = self::pointageOuvert($userId);

        if ($ouvert === null) {
            throw self::erreur('pointage', 'timeclock.error_no_open');
        }

        // Jamais de durée négative (horloge reculée) : la sortie ne précède pas l'entrée.
        $fin = $maintenant->lt(self::depuisBase((string) $ouvert->debut_utc)) ? (string) $ouvert->debut_utc : $maintenant->format(self::FORMAT_BASE);

        DB::table('timeclock_pointages')->where('id', $ouvert->id)->update([
            'fin_utc' => $fin,
            'ouvert_pour' => null,
            'updated_at' => $maintenant->format(self::FORMAT_BASE),
        ]);

        return (int) $ouvert->id;
    }

    /**
     * État de l'employé : pointage ouvert (ou nul) et magasins où il peut pointer (id => nom).
     *
     * @return array{ouvert: ?stdClass, magasins: array<int, string>}
     */
    public static function etat(int $userId): array
    {
        $ouvert = self::requeteLignes()->where('p.user_id', $userId)->whereNull('p.deleted_at')->whereNotNull('p.ouvert_pour')->first();

        return [
            'ouvert' => $ouvert instanceof stdClass ? self::habiller($ouvert) : null,
            'magasins' => self::magasinsPointables($userId),
        ];
    }

    /**
     * Période affichée par défaut (jours locaux Y-m-d) : les 30 derniers jours jusqu'à demain, en UTC. Les jours locaux sont
     * ceux de chaque magasin : sans ce jour de marge, un magasin en avance sur UTC (Tokyo : +9 h) perdrait ses pointages du jour.
     *
     * @return array{string, string}
     */
    public static function periodeParDefaut(?CarbonImmutable $maintenant = null): array
    {
        $maintenant = self::instant($maintenant);

        return [$maintenant->subDays(30)->format('Y-m-d'), $maintenant->addDay()->format('Y-m-d')];
    }

    /**
     * Historique propre de `$userId` sur les jours locaux [`$du`, `$au`] (Y-m-d), le plus récent d'abord.
     *
     * @return list<stdClass>
     */
    public static function historique(int $userId, string $du, string $au): array
    {
        if (! self::periodeValide($du, $au)) {
            return [];
        }

        return self::habillerTout(
            self::requeteLignes()->where('p.user_id', $userId)->whereNull('p.deleted_at')
                ->whereBetween('p.date_locale', [$du, $au])
                ->orderByDesc('p.debut_utc')->orderByDesc('p.id')->limit(self::LIMITE_LISTE),
        );
    }

    /**
     * Pointages de l'équipe pour la gestion : magasins où `$acteurId` détient `timeclock.view`, jours locaux [`$du`, `$au`].
     * Chaque ligne porte `employe`, l'horaire prévu du shift rattaché (`prevu_debut_local`, `prevu_fin_local`) et le nombre de
     * corrections. Un magasin hors périmètre ne donne rien.
     *
     * @return list<stdClass>
     */
    public static function liste(int $acteurId, ?int $magasinId, string $du, string $au): array
    {
        if (! self::periodeValide($du, $au)) {
            return [];
        }

        $perimetre = self::perimetre($acteurId, 'timeclock.view');

        if ($perimetre === []) {
            return [];
        }

        $requete = self::requeteLignes()
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->leftJoin('shifts as sh', 'sh.id', '=', 'p.shift_id')
            ->whereNull('p.deleted_at')
            ->whereBetween('p.date_locale', [$du, $au])
            ->addSelect('u.nom as employe', 'sh.debut_utc as prevu_debut_utc', 'sh.fin_utc as prevu_fin_utc')
            ->selectSub(DB::table('timeclock_corrections as c')->selectRaw('count(*)')->whereColumn('c.pointage_id', 'p.id'), 'corrections')
            ->orderByDesc('p.debut_utc')->orderByDesc('p.id')->limit(self::LIMITE_LISTE);

        if ($perimetre !== null) {
            $requete->whereIn('p.store_id', $perimetre);
        }

        if ($magasinId !== null) {
            $requete->where('p.store_id', $magasinId);
        }

        return self::habillerTout($requete);
    }

    /**
     * Corrige début et fin d'un pointage (saisies en heure du magasin, `Y-m-d H:i` ; `$finLocal` vide = pointage ouvert).
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     */
    public static function corriger(int $acteurId, int $pointageId, string $debutLocal, ?string $finLocal, string $motif, ?CarbonImmutable $maintenant = null): void
    {
        $maintenant = self::instant($maintenant);
        $pointage = self::pointageGerable($acteurId, $pointageId);
        $fuseau = self::fuseau((string) $pointage->fuseau);
        $erreurs = [];

        $motif = trim($motif);
        $erreur = self::erreurMotif($motif);

        if ($erreur !== null) {
            $erreurs['motif'] = $erreur;
        }

        $debut = self::analyser($debutLocal, $fuseau);
        $fin = null;
        $limite = $maintenant->addSeconds(self::DERIVE_FUTUR_SECONDES);

        if ($debut === null) {
            $erreurs['debut'] = __('timeclock.error_date_invalid');
        } elseif ($debut->gt($limite)) {
            $erreurs['debut'] = __('timeclock.error_future');
        }

        if ($finLocal !== null && trim($finLocal) !== '') {
            $fin = self::analyser($finLocal, $fuseau);

            if ($fin === null) {
                $erreurs['fin'] = __('timeclock.error_date_invalid');
            } elseif ($fin->gt($limite)) {
                $erreurs['fin'] = __('timeclock.error_future');
            } elseif ($debut !== null && $fin->lt($debut)) {
                $erreurs['fin'] = __('timeclock.error_end_before_start');
            }
        }

        if ($erreurs !== [] || $debut === null) {
            throw ValidationException::withMessages($erreurs);
        }

        DB::transaction(function () use ($pointage, $acteurId, $debut, $fin, $motif, $maintenant, $fuseau): void {
            self::verifierChevauchement((int) $pointage->user_id, (int) $pointage->id, $debut, $fin);

            try {
                DB::table('timeclock_pointages')->where('id', $pointage->id)->update([
                    'debut_utc' => $debut->format(self::FORMAT_BASE),
                    'fin_utc' => $fin?->format(self::FORMAT_BASE),
                    'date_locale' => $debut->setTimezone($fuseau)->format('Y-m-d'),
                    'ouvert_pour' => $fin === null ? $pointage->user_id : null,
                    'updated_at' => $maintenant->format(self::FORMAT_BASE),
                ]);
            } catch (QueryException $e) {
                throw self::erreur('fin', 'timeclock.error_already_open');
            }

            self::journaliser($pointage, $acteurId, 'correction', $motif, $maintenant, $debut, $fin);
        });
    }

    /**
     * Supprime (douce) un pointage, avec motif et journal. Le pointage supprimé ne compte plus nulle part.
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     */
    public static function supprimer(int $acteurId, int $pointageId, string $motif, ?CarbonImmutable $maintenant = null): void
    {
        $maintenant = self::instant($maintenant);
        $pointage = self::pointageGerable($acteurId, $pointageId);
        $motif = trim($motif);
        $erreur = self::erreurMotif($motif);

        if ($erreur !== null) {
            throw ValidationException::withMessages(['motif' => $erreur]);
        }

        DB::transaction(function () use ($pointage, $acteurId, $motif, $maintenant): void {
            DB::table('timeclock_pointages')->where('id', $pointage->id)->update([
                'deleted_at' => $maintenant->format(self::FORMAT_BASE),
                'ouvert_pour' => null,
                'updated_at' => $maintenant->format(self::FORMAT_BASE),
            ]);

            self::journaliser($pointage, $acteurId, 'suppression', $motif, $maintenant, null, null);
        });
    }

    /**
     * Journal des corrections d'un pointage, même supprimé (le plus récent d'abord), pour un gérant qui détient
     * `timeclock.manage` dans son magasin ; pointage inconnu ou hors périmètre : 404.
     *
     * @return list<stdClass>
     *
     * @throws NotFoundHttpException
     */
    public static function journal(int $acteurId, int $pointageId): array
    {
        $magasin = DB::table('timeclock_pointages')->where('id', $pointageId)->value('store_id');

        if ($magasin === null || ! self::droits()->peut($acteurId, 'timeclock.manage', (int) $magasin)) {
            throw new NotFoundHttpException(__('timeclock.error_not_found'));
        }

        /** @var list<stdClass> $lignes */
        $lignes = DB::table('timeclock_corrections as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.acteur_id')
            ->where('c.pointage_id', $pointageId)
            ->orderByDesc('c.id')
            ->get(['c.*', 'u.nom as acteur'])->all();

        return $lignes;
    }

    /**
     * Magasins non supprimés dont `$acteurId` lit les pointages (`timeclock.view`), pour le filtre de la gestion (id => nom).
     *
     * @return array<int, string>
     */
    public static function magasinsLisibles(int $acteurId): array
    {
        $perimetre = self::perimetre($acteurId, 'timeclock.view');

        if ($perimetre === []) {
            return [];
        }

        $requete = DB::table('stores')->whereNull('deleted_at')->orderBy('nom');

        if ($perimetre !== null) {
            $requete->whereIn('id', $perimetre);
        }

        $magasins = [];

        foreach ($requete->get(['id', 'nom']) as $magasin) {
            $magasins[(int) $magasin->id] = (string) $magasin->nom;
        }

        return $magasins;
    }

    /**
     * Magasins où l'employé peut pointer : actifs, non supprimés, dont il est membre actif, avec `timeclock.clock`
     * (id => nom). Un compte désactivé ne pointe pas.
     *
     * @return array<int, string>
     */
    public static function magasinsPointables(int $userId): array
    {
        if (! DB::table('users')->where('id', $userId)->where('actif', true)->exists()) {
            return [];
        }

        $requete = DB::table('stores as s')
            ->join('store_user as su', 'su.store_id', '=', 's.id')
            ->where('su.user_id', $userId)->where('su.actif', true)
            ->where('s.actif', true)->whereNull('s.deleted_at')
            ->orderBy('s.nom');

        $perimetre = self::perimetre($userId, 'timeclock.clock');

        if ($perimetre !== null) {
            $requete->whereIn('s.id', $perimetre);
        }

        $magasins = [];

        foreach ($requete->get(['s.id', 's.nom']) as $magasin) {
            $magasins[(int) $magasin->id] = (string) $magasin->nom;
        }

        return $magasins;
    }

    /**
     * Magasins d'une permission : `null` = tous (rôle global), liste = ceux de ses rôles de magasin, liste vide = aucun.
     *
     * @return list<int>|null
     */
    public static function perimetre(int $acteurId, string $cle): ?array
    {
        return self::droits()->magasinsPour($acteurId, $cle);
    }

    /** Service de droits par magasin du contrat (révision 6), résolu par le conteneur. */
    private static function droits(): DroitsMagasin
    {
        return app(DroitsMagasin::class);
    }

    private static function pointageOuvert(int $userId): ?stdClass
    {
        $ligne = DB::table('timeclock_pointages')->where('user_id', $userId)->whereNull('deleted_at')->whereNotNull('ouvert_pour')->first();

        return $ligne instanceof stdClass ? $ligne : null;
    }

    /**
     * Pointage non supprimé que l'acteur peut gérer (`timeclock.manage` dans son magasin), avec le fuseau du magasin.
     *
     * @throws NotFoundHttpException
     */
    private static function pointageGerable(int $acteurId, int $pointageId): stdClass
    {
        $pointage = DB::table('timeclock_pointages as p')
            ->join('stores as s', 's.id', '=', 'p.store_id')
            ->where('p.id', $pointageId)->whereNull('p.deleted_at')
            ->first(['p.*', 's.fuseau']);

        if (! $pointage instanceof stdClass || ! self::droits()->peut($acteurId, 'timeclock.manage', (int) $pointage->store_id)) {
            throw new NotFoundHttpException(__('timeclock.error_not_found'));
        }

        return $pointage;
    }

    /** @throws ValidationException */
    private static function verifierChevauchement(int $userId, int $pointageId, CarbonImmutable $debut, ?CarbonImmutable $fin): void
    {
        $requete = DB::table('timeclock_pointages')
            ->where('user_id', $userId)->where('id', '!=', $pointageId)->whereNull('deleted_at')
            ->where(fn (Builder $q) => $q->whereNull('fin_utc')->orWhere('fin_utc', '>', $debut->format(self::FORMAT_BASE)));

        if ($fin !== null) {
            $requete->where('debut_utc', '<', $fin->format(self::FORMAT_BASE));
        }

        if ($requete->exists()) {
            throw self::erreur('fin', 'timeclock.error_overlap');
        }
    }

    private static function journaliser(stdClass $avant, int $acteurId, string $action, string $motif, CarbonImmutable $maintenant, ?CarbonImmutable $debut, ?CarbonImmutable $fin): void
    {
        DB::table('timeclock_corrections')->insert([
            'pointage_id' => $avant->id,
            'acteur_id' => $acteurId,
            'action' => $action,
            'ancien_debut_utc' => $avant->debut_utc,
            'ancien_fin_utc' => $avant->fin_utc,
            'nouveau_debut_utc' => $debut?->format(self::FORMAT_BASE),
            'nouveau_fin_utc' => $fin?->format(self::FORMAT_BASE),
            'motif' => $motif,
            'cree_le' => $maintenant->format(self::FORMAT_BASE),
        ]);
    }

    private static function erreurMotif(string $motif): ?string
    {
        if ($motif === '') {
            return __('timeclock.error_reason_required');
        }

        return mb_strlen($motif) > self::MOTIF_MAX ? __('timeclock.error_reason_too_long', ['max' => self::MOTIF_MAX]) : null;
    }

    /** Saisie « Y-m-d H:i » (ou « Y-m-dTH:i » d'un champ datetime-local) lue dans le fuseau du magasin, renvoyée en UTC. */
    private static function analyser(string $saisie, DateTimeZone $fuseau): ?CarbonImmutable
    {
        $saisie = str_replace('T', ' ', trim($saisie));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $saisie, $fuseau);

        // Une date impossible (30 février) est « corrigée » par PHP : le formatage inverse doit redonner la saisie.
        if ($date === false || $date->format('Y-m-d H:i') !== $saisie) {
            return null;
        }

        return CarbonImmutable::instance($date)->utc();
    }

    private static function periodeValide(string $du, string $au): bool
    {
        foreach ([$du, $au] as $jour) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $jour);

            if ($date === false || $date->format('Y-m-d') !== $jour) {
                return false;
            }
        }

        return $du <= $au;
    }

    /** Lignes de pointage avec magasin et fuseau, avant filtres. */
    private static function requeteLignes(): Builder
    {
        return DB::table('timeclock_pointages as p')
            ->join('stores as s', 's.id', '=', 'p.store_id')
            ->select('p.*', 's.nom as magasin', 's.fuseau');
    }

    /** @return list<stdClass> */
    private static function habillerTout(Builder $requete): array
    {
        /** @var list<stdClass> $lignes */
        $lignes = array_map(self::habiller(...), $requete->get()->all());

        return $lignes;
    }

    /** Ajoute les heures locales (fuseau du magasin) et la durée en minutes (nulle tant que le pointage est ouvert). */
    private static function habiller(stdClass $ligne): stdClass
    {
        $fuseau = self::fuseau((string) $ligne->fuseau);
        $debut = self::depuisBase((string) $ligne->debut_utc);
        $fin = $ligne->fin_utc === null ? null : self::depuisBase((string) $ligne->fin_utc);

        $ligne->debut_local = $debut->setTimezone($fuseau);
        $ligne->fin_local = $fin?->setTimezone($fuseau);
        $ligne->duree_minutes = $fin === null ? null : (int) floor(($fin->getTimestamp() - $debut->getTimestamp()) / 60);

        if (property_exists($ligne, 'prevu_debut_utc')) {
            $ligne->prevu_debut_local = $ligne->prevu_debut_utc === null ? null : self::depuisBase((string) $ligne->prevu_debut_utc)->setTimezone($fuseau);
            $ligne->prevu_fin_local = $ligne->prevu_fin_utc === null ? null : self::depuisBase((string) $ligne->prevu_fin_utc)->setTimezone($fuseau);
        }

        return $ligne;
    }

    private static function depuisBase(string $instant): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::FORMAT_BASE, $instant, 'UTC');
    }

    private static function instant(?CarbonImmutable $maintenant): CarbonImmutable
    {
        return ($maintenant ?? CarbonImmutable::now('UTC'))->utc();
    }

    /** Fuseau d'un magasin ; un identifiant invalide retombe sur UTC plutôt que d'interrompre le pointage. */
    private static function fuseau(string $identifiant): DateTimeZone
    {
        try {
            return new DateTimeZone($identifiant);
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    private static function erreur(string $champ, string $cle): ValidationException
    {
        return ValidationException::withMessages([$champ => __($cle)]);
    }
}
