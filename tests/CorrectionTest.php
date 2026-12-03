<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\Timeclock\Pointeuse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Corrections et suppressions par un gérant. Acteurs : 1 Alice, 2 Bob (magasin 10), 3 Dina (magasin 11 Tokyo), 6 Carl (gérant
 * du 10), 7 Gus (gérant du 11), 8 Olga (droit global), 9 Eva (magasin 10 : voir sans corriger).
 */
final class CorrectionTest extends TestCase
{
    private CarbonImmutable $maintenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenant = CarbonImmutable::parse('2027-03-20 12:00:00', 'UTC');

        foreach ([1 => 'Alice', 2 => 'Bob', 3 => 'Dina', 6 => 'Carl', 7 => 'Gus', 8 => 'Olga', 9 => 'Eva'] as $id => $nom) {
            $this->utilisateur($id, $nom);
        }
        $this->magasin(10);
        $this->magasin(11, 'Asia/Tokyo');

        $this->droits(6, ['timeclock.view', 'timeclock.manage'], 10);
        $this->droits(7, ['timeclock.view', 'timeclock.manage'], 11);
        $this->droits(8, ['timeclock.view', 'timeclock.manage']);
        $this->droits(9, ['timeclock.view'], 10);
        $this->droits(1, ['timeclock.clock'], 10);
        $this->affecter(1, 10);

        $this->pointage(1, 1, 10, '2027-03-10 07:05:00', '2027-03-10 11:10:00');
        $this->pointage(2, 2, 10, '2027-03-10 08:00:00', '2027-03-10 12:00:00');
        $this->pointage(3, 3, 11, '2027-03-10 00:00:00', '2027-03-10 08:00:00');
    }

    /** @return array<string, mixed> */
    private function ligne(int $id): array
    {
        return (array) DB::table('timeclock_pointages')->where('id', $id)->first();
    }

    public function test_correction_en_heure_du_magasin_avec_journal(): void
    {
        Pointeuse::corriger(6, 1, '2027-03-10 08:00', '2027-03-10 12:00', '  Oubli de pointage  ', $this->maintenant);

        $ligne = $this->ligne(1);
        $this->assertSame('2027-03-10 07:00:00', $ligne['debut_utc']);
        $this->assertSame('2027-03-10 11:00:00', $ligne['fin_utc']);
        $this->assertSame(10, (int) $ligne['store_id']);
        $this->assertSame(1, (int) $ligne['user_id']);

        $journal = (array) DB::table('timeclock_corrections')->first();
        $this->assertSame(1, (int) $journal['pointage_id']);
        $this->assertSame(6, (int) $journal['acteur_id']);
        $this->assertSame('correction', $journal['action']);
        $this->assertSame('2027-03-10 07:05:00', $journal['ancien_debut_utc']);
        $this->assertSame('2027-03-10 11:10:00', $journal['ancien_fin_utc']);
        $this->assertSame('2027-03-10 07:00:00', $journal['nouveau_debut_utc']);
        $this->assertSame('2027-03-10 11:00:00', $journal['nouveau_fin_utc']);
        $this->assertSame('Oubli de pointage', $journal['motif']);
        $this->assertSame('2027-03-20 12:00:00', $journal['cree_le']);
    }

    public function test_la_correction_suit_le_fuseau_du_magasin_et_le_jour_local(): void
    {
        // Tokyo = UTC+9 : 2027-03-11 09:00 local = 2027-03-11 00:00 UTC, jour local 11.
        Pointeuse::corriger(7, 3, '2027-03-11 09:00', '2027-03-11 17:00', 'Erreur de jour', $this->maintenant);

        $this->assertSame('2027-03-11 00:00:00', $this->ligne(3)['debut_utc']);
        $this->assertSame('2027-03-11 08:00:00', $this->ligne(3)['fin_utc']);
        $this->assertSame('2027-03-11', $this->ligne(3)['date_locale']);
    }

    public function test_motif_obligatoire_et_rien_n_est_ecrit_en_cas_d_erreur(): void
    {
        foreach ([['', 'motif'], ['   ', 'motif']] as [$motif, $champ]) {
            try {
                Pointeuse::corriger(6, 1, '2027-03-10 08:00', '2027-03-10 12:00', $motif, $this->maintenant);
                $this->fail();
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($champ, $e->errors());
            }
        }

        $this->assertSame('2027-03-10 07:05:00', $this->ligne(1)['debut_utc']);
        $this->assertSame(0, DB::table('timeclock_corrections')->count());
    }

    public function test_motif_trop_long_refuse(): void
    {
        $this->expectException(ValidationException::class);
        Pointeuse::corriger(6, 1, '2027-03-10 08:00', '2027-03-10 12:00', str_repeat('a', Pointeuse::MOTIF_MAX + 1), $this->maintenant);
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function saisiesInvalides(): array
    {
        return [
            'fin avant début' => ['2027-03-10 12:00', '2027-03-10 08:00', 'fin'],
            'format de début' => ['demain', '2027-03-10 08:00', 'debut'],
            'format de fin' => ['2027-03-10 08:00', 'bientôt', 'fin'],
            'début vide' => ['', '2027-03-10 08:00', 'debut'],
            'début dans le futur' => ['2027-03-21 08:00', null, 'debut'],
            'fin dans le futur' => ['2027-03-20 08:00', '2027-03-21 08:00', 'fin'],
            'date impossible' => ['2027-02-30 08:00', null, 'debut'],
        ];
    }

    #[DataProvider('saisiesInvalides')]
    public function test_saisies_invalides_refusees(string $debut, ?string $fin, string $champ): void
    {
        try {
            Pointeuse::corriger(6, 1, $debut, $fin, 'Motif', $this->maintenant);
            $this->fail('La saisie aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($champ, $e->errors());
        }

        $this->assertSame('2027-03-10 07:05:00', $this->ligne(1)['debut_utc']);
    }

    public function test_une_correction_ne_peut_pas_chevaucher_un_autre_pointage_du_meme_employe(): void
    {
        $this->pointage(4, 1, 10, '2027-03-10 13:00:00', '2027-03-10 15:00:00');

        try {
            Pointeuse::corriger(6, 1, '2027-03-10 08:05', '2027-03-10 15:00', 'Trop long', $this->maintenant);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame(__('timeclock.error_overlap'), $e->errors()['fin'][0]);
        }

        // Pointages voisins qui se touchent : permis. Pointage d'un autre employé qui chevauche : sans effet.
        Pointeuse::corriger(6, 1, '2027-03-10 08:05', '2027-03-10 14:00', 'Rallongé jusqu\'au suivant', $this->maintenant);
        Pointeuse::corriger(6, 2, '2027-03-10 08:00', '2027-03-10 12:30', 'Autre employé', $this->maintenant);
        $this->assertSame('2027-03-10 13:00:00', $this->ligne(1)['fin_utc']);
    }

    public function test_un_pointage_supprime_ne_gene_pas_le_chevauchement(): void
    {
        $this->pointage(4, 1, 10, '2027-03-10 13:00:00', '2027-03-10 15:00:00');
        DB::table('timeclock_pointages')->where('id', 4)->update(['deleted_at' => '2027-03-10 16:00:00']);

        Pointeuse::corriger(6, 1, '2027-03-10 08:05', '2027-03-10 15:00', 'Ok', $this->maintenant);

        $this->assertSame('2027-03-10 14:00:00', $this->ligne(1)['fin_utc']);
    }

    public function test_rouvrir_un_pointage_est_refuse_si_un_autre_est_ouvert(): void
    {
        $this->pointage(4, 1, 10, '2027-03-11 07:00:00');

        try {
            Pointeuse::corriger(6, 1, '2027-03-10 08:05', null, 'Réouverture', $this->maintenant);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fin', $e->errors());
        }

        $this->assertSame('2027-03-10 11:10:00', $this->ligne(1)['fin_utc']);
        $this->assertNull($this->ligne(1)['ouvert_pour']);
    }

    public function test_rouvrir_puis_clore_met_a_jour_le_pointage_ouvert(): void
    {
        Pointeuse::corriger(6, 1, '2027-03-10 08:05', null, 'Sortie annulée', $this->maintenant);
        $this->assertNull($this->ligne(1)['fin_utc']);
        $this->assertSame(1, (int) $this->ligne(1)['ouvert_pour']);

        Pointeuse::corriger(6, 1, '2027-03-10 08:05', '2027-03-10 12:10', 'Sortie rétablie', $this->maintenant);
        $this->assertNull($this->ligne(1)['ouvert_pour']);
        $this->assertSame(2, DB::table('timeclock_corrections')->count());
    }

    public function test_un_gerant_ne_corrige_que_les_pointages_de_ses_magasins(): void
    {
        // Gus (magasin 11) sur un pointage du magasin 10, Carl (magasin 10) sur un pointage du 11 : 404, rien d'écrit.
        foreach ([[7, 1], [6, 3]] as [$acteur, $id]) {
            try {
                Pointeuse::corriger($acteur, $id, '2027-03-10 08:00', '2027-03-10 09:00', 'Intrus', $this->maintenant);
                $this->fail();
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('2027-03-10 07:05:00', $this->ligne(1)['debut_utc']);
        $this->assertSame('2027-03-10 00:00:00', $this->ligne(3)['debut_utc']);
        $this->assertSame(0, DB::table('timeclock_corrections')->count());
    }

    public function test_sans_droit_de_gestion_aucune_correction_ni_suppression_meme_de_son_pointage(): void
    {
        // Eva a `view` seulement, Alice n'a que `clock` : 404 (aucune fuite).
        foreach ([9, 1] as $acteur) {
            try {
                Pointeuse::corriger($acteur, 1, '2027-03-10 08:00', '2027-03-10 09:00', 'Non', $this->maintenant);
                $this->fail();
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }

            try {
                Pointeuse::supprimer($acteur, 1, 'Non', $this->maintenant);
                $this->fail();
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertNull($this->ligne(1)['deleted_at']);
    }

    public function test_le_droit_global_corrige_partout(): void
    {
        Pointeuse::corriger(8, 3, '2027-03-10 09:00', '2027-03-10 18:00', 'Propriétaire', $this->maintenant);
        Pointeuse::corriger(8, 1, '2027-03-10 08:00', '2027-03-10 12:00', 'Propriétaire', $this->maintenant);

        $this->assertSame(2, DB::table('timeclock_corrections')->count());
    }

    public function test_pointage_inconnu_ou_supprime_est_introuvable(): void
    {
        $this->expectException(NotFoundHttpException::class);
        Pointeuse::corriger(8, 99, '2027-03-10 08:00', '2027-03-10 09:00', 'Inconnu', $this->maintenant);
    }

    public function test_suppression_journalisee_et_libere_l_employe(): void
    {
        $this->pointage(4, 1, 10, '2027-03-11 07:00:00');

        Pointeuse::supprimer(6, 4, 'Pointé par erreur', $this->maintenant);

        $ligne = $this->ligne(4);
        $this->assertNotNull($ligne['deleted_at']);
        $this->assertNull($ligne['ouvert_pour']);

        $journal = (array) DB::table('timeclock_corrections')->first();
        $this->assertSame('suppression', $journal['action']);
        $this->assertSame(4, (int) $journal['pointage_id']);
        $this->assertSame('2027-03-11 07:00:00', $journal['ancien_debut_utc']);
        $this->assertNull($journal['nouveau_debut_utc']);
        $this->assertSame('Pointé par erreur', $journal['motif']);

        // Alice peut de nouveau pointer.
        $this->assertGreaterThan(4, Pointeuse::entrer(1, 10, $this->maintenant));

        // Un pointage supprimé n'est plus corrigeable.
        $this->expectException(NotFoundHttpException::class);
        Pointeuse::corriger(6, 4, '2027-03-11 08:00', '2027-03-11 09:00', 'Trop tard', $this->maintenant);
    }

    public function test_suppression_sans_motif_refusee(): void
    {
        $this->expectException(ValidationException::class);
        Pointeuse::supprimer(6, 1, ' ', $this->maintenant);
    }

    public function test_le_journal_d_un_pointage_est_lisible_par_le_gerant_de_son_magasin_seulement(): void
    {
        Pointeuse::corriger(6, 1, '2027-03-10 08:00', '2027-03-10 12:00', 'Premier', $this->maintenant);

        $this->assertCount(1, Pointeuse::journal(6, 1));
        $this->assertSame('Carl', Pointeuse::journal(6, 1)[0]->acteur);
        $this->assertCount(1, Pointeuse::journal(8, 1));

        // Gérant d'un autre magasin, simple lecteur, employé concerné, pointage inconnu : 404.
        foreach ([[7, 1], [9, 1], [1, 1], [6, 99]] as [$acteur, $id]) {
            try {
                Pointeuse::journal($acteur, $id);
                $this->fail("Le journal de {$id} ne devait pas être lisible par {$acteur}.");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
