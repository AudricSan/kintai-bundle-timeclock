<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Http;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Kintai\Bundles\Timeclock\Pointeuse;

/**
 * Pages et actions du pointage. Le contrôleur ne décide rien : droits, périmètre par magasin et validation sont dans
 * `Pointeuse`, qui lève 404/422 (rendus par le noyau). L'utilisateur est toujours celui de la session : aucun identifiant
 * d'employé n'est lu dans la requête.
 */
final class TimeclockController
{
    public function __construct(private readonly Factory $vues) {}

    /** Mon pointage : état, boutons d'entrée et de sortie, historique de la période. */
    public function index(Request $request): View
    {
        [$du, $au] = $this->periode($request);

        return $this->vues->first(['timeclock::index'], [
            'etat' => Pointeuse::etat($this->utilisateur($request)),
            'historique' => Pointeuse::historique($this->utilisateur($request), $du, $au),
            'du' => $du,
            'au' => $au,
            'peutGerer' => Pointeuse::perimetre($this->utilisateur($request), 'timeclock.view') !== [],
        ]);
    }

    public function enter(Request $request): RedirectResponse
    {
        $magasin = $request->input('store_id');

        Pointeuse::entrer($this->utilisateur($request), is_scalar($magasin) && $magasin !== '' ? (int) $magasin : null);

        return redirect()->route('bundle.timeclock.index')->with('statut', __('timeclock.clocked_in'));
    }

    public function leave(Request $request): RedirectResponse
    {
        Pointeuse::sortir($this->utilisateur($request));

        return redirect()->route('bundle.timeclock.index')->with('statut', __('timeclock.clocked_out'));
    }

    /** Gestion : pointages des magasins que l'utilisateur peut lire, avec l'horaire prévu à côté du réel. */
    public function manage(Request $request): View
    {
        [$du, $au] = $this->periode($request);
        $acteur = $this->utilisateur($request);
        $magasin = $request->query('store_id');
        $magasinId = is_scalar($magasin) && $magasin !== '' ? (int) $magasin : null;

        return $this->vues->first(['timeclock::gestion'], [
            'lignes' => Pointeuse::liste($acteur, $magasinId, $du, $au),
            'magasins' => Pointeuse::magasinsLisibles($acteur),
            'magasinId' => $magasinId,
            'gerables' => Pointeuse::perimetre($acteur, 'timeclock.manage'),
            'peutPointer' => Pointeuse::perimetre($acteur, 'timeclock.clock') !== [],
            'du' => $du,
            'au' => $au,
            'limite' => Pointeuse::LIMITE_LISTE,
        ]);
    }

    public function correct(Request $request): RedirectResponse
    {
        Pointeuse::corriger(
            $this->utilisateur($request),
            (int) $request->route('pointage'),
            $this->texte($request, 'debut'),
            $this->texte($request, 'fin'),
            $this->texte($request, 'motif'),
        );

        return redirect()->route('bundle.timeclock.manage', $this->filtres($request))->with('statut', __('timeclock.corrected'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Pointeuse::supprimer($this->utilisateur($request), (int) $request->route('pointage'), $this->texte($request, 'motif'));

        return redirect()->route('bundle.timeclock.manage', $this->filtres($request))->with('statut', __('timeclock.deleted'));
    }

    public function journal(Request $request): View
    {
        return $this->vues->first(['timeclock::journal'], [
            'corrections' => Pointeuse::journal($this->utilisateur($request), (int) $request->route('pointage')),
        ]);
    }

    private function utilisateur(Request $request): int
    {
        return (int) $request->user()?->id;
    }

    private function texte(Request $request, string $champ): string
    {
        $valeur = $request->input($champ);

        return is_string($valeur) ? $valeur : '';
    }

    /**
     * Période demandée (jours locaux Y-m-d) ; une borne absente prend la valeur par défaut (voir `Pointeuse::periodeParDefaut`).
     *
     * @return array{string, string}
     */
    private function periode(Request $request): array
    {
        [$duDefaut, $auDefaut] = Pointeuse::periodeParDefaut();
        $du = $request->query('du');
        $au = $request->query('au');

        return [is_string($du) && $du !== '' ? $du : $duDefaut, is_string($au) && $au !== '' ? $au : $auDefaut];
    }

    /**
     * Filtres à conserver après une action de gestion (champs cachés du formulaire).
     *
     * @return array<string, string>
     */
    private function filtres(Request $request): array
    {
        $filtres = [];

        foreach (['store_id', 'du', 'au'] as $cle) {
            $valeur = $request->input($cle);

            if (is_string($valeur) && $valeur !== '') {
                $filtres[$cle] = $valeur;
            }
        }

        return $filtres;
    }
}
