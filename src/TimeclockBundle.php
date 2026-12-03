<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock;

use Illuminate\Support\Facades\Auth;
use Kintai\Contract\Bundle;
use Kintai\Contract\Navigation;
use Kintai\Contract\Pointage\FournisseurPointages;
use Kintai\Contract\Widget;

/**
 * Bundle officiel « pointage » : entrée et sortie des employés, historique, corrections par les gérants (avec journal),
 * et fourniture des heures réelles au noyau par `fournisseursPointages()` (révision 3 du contrat). Il ne dépend que du
 * contrat du noyau (`Kintai\Contract`) et lit les tables `users`, `stores`, `store_user`, `shifts` et les rôles du noyau
 * par requêtes.
 */
final class TimeclockBundle extends Bundle
{
    public function routes(): string
    {
        return 'routes.php';
    }

    public function vues(): string
    {
        return 'resources/views';
    }

    public function langues(): string
    {
        return 'lang';
    }

    public function migrations(): string
    {
        return 'database/migrations';
    }

    /**
     * `clock` : pointer et lire son propre historique (dans les magasins où le droit est détenu) ; `view` : lire les
     * pointages des autres ; `manage` : corriger et supprimer (avec motif, journalisé). Toutes par magasin.
     *
     * @return array<string, list<string>>
     */
    public function permissions(): array
    {
        return ['timeclock' => ['clock', 'view', 'manage']];
    }

    /** @return list<Navigation> */
    public function navigation(): array
    {
        // Deux entrées : un gérant qui lit les pointages sans pointer lui-même n'a pas `clock` et doit quand même atteindre la gestion.
        return [
            new Navigation('timeclock.nav', 'index', 'timeclock.clock', 40),
            new Navigation('timeclock.nav_manage', 'manage', 'timeclock.view', 41),
        ];
    }

    /**
     * Widget « Pointer » : état de l'utilisateur connecté et boutons d'entrée et de sortie (lu au rendu du tableau de bord,
     * dans la requête de l'utilisateur).
     *
     * @return list<Widget>
     */
    public function widgets(): array
    {
        return [new Widget('pointer', 'widgets.pointer', 'timeclock.clock', 40, fn (): array => [
            'etat' => Pointeuse::etat((int) Auth::id()),
        ])];
    }

    /** @return list<FournisseurPointages> */
    public function fournisseursPointages(): array
    {
        return [new FournisseurTimeclock];
    }
}
