<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Kintai\Bundles\Timeclock\Pointeuse;

/**
 * Historique propre et liste de gestion. Acteurs : 1 Alice, 2 Bob (magasin 10), 3 Dina (magasin 11 Tokyo), 6 Carl (gérant
 * du 10 : view), 7 Gus (gérant du 11), 8 Olga (droit global), 9 Eva (magasin 10, clock seulement).
 */
final class HistoriqueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([1 => 'Alice', 2 => 'Bob', 3 => 'Dina', 6 => 'Carl', 7 => 'Gus', 8 => 'Olga', 9 => 'Eva'] as $id => $nom) {
            $this->utilisateur($id, $nom);
        }
        $this->magasin(10);
        $this->magasin(11, 'Asia/Tokyo');

        $this->droits(1, ['timeclock.clock'], 10);
        $this->droits(2, ['timeclock.clock'], 10);
        $this->droits(9, ['timeclock.clock'], 10);
        $this->droits(3, ['timeclock.clock'], 11);
        $this->droits(6, ['timeclock.clock', 'timeclock.view'], 10);
        $this->droits(7, ['timeclock.view'], 11);
        $this->droits(8, ['timeclock.view']);

        $this->shift(1, 1, 10, '2027-03-10 07:00:00', '2027-03-10 11:00:00');
        $this->pointage(1, 1, 10, '2027-03-10 07:05:00', '2027-03-10 11:10:00', 1);
        $this->pointage(2, 2, 10, '2027-03-10 08:00:00', '2027-03-10 12:00:00');
        $this->pointage(3, 3, 11, '2027-03-10 00:00:00', '2027-03-10 08:00:00');
        $this->pointage(4, 1, 10, '2027-03-12 07:00:00');
        $this->pointage(5, 1, 10, '2027-03-11 07:00:00', '2027-03-11 09:00:00');
        DB::table('timeclock_pointages')->where('id', 5)->update(['deleted_at' => '2027-03-11 10:00:00']);
    }

    /**
     * @param  list<\stdClass>  $lignes
     * @return list<int>
     */
    private function ids(array $lignes): array
    {
        return array_map(fn (\stdClass $l): int => (int) $l->id, $lignes);
    }

    public function test_l_historique_ne_contient_que_les_pointages_de_l_employe_hors_supprimes(): void
    {
        $this->assertSame([4, 1], $this->ids(Pointeuse::historique(1, '2027-03-01', '2027-03-31')));
        $this->assertSame([2], $this->ids(Pointeuse::historique(2, '2027-03-01', '2027-03-31')));
        $this->assertSame([], Pointeuse::historique(9, '2027-03-01', '2027-03-31'));
    }

    public function test_l_historique_respecte_la_periode_et_donne_la_duree(): void
    {
        $lignes = Pointeuse::historique(1, '2027-03-10', '2027-03-10');

        $this->assertSame([1], $this->ids($lignes));
        $this->assertSame(245, $lignes[0]->duree_minutes);
        $this->assertSame('Magasin 10', $lignes[0]->magasin);
        $this->assertSame('2027-03-10 08:05', $lignes[0]->debut_local->format('Y-m-d H:i'));

        $ouvert = Pointeuse::historique(1, '2027-03-12', '2027-03-12');
        $this->assertNull($ouvert[0]->duree_minutes);
        $this->assertNull($ouvert[0]->fin_local);
    }

    public function test_le_gerant_lit_son_magasin_seulement(): void
    {
        $this->assertSame([4, 2, 1], $this->ids(Pointeuse::liste(6, null, '2027-03-01', '2027-03-31')));

        // Demander un magasin hors périmètre ne révèle rien.
        $this->assertSame([], Pointeuse::liste(6, 11, '2027-03-01', '2027-03-31'));
        $this->assertSame([3], $this->ids(Pointeuse::liste(7, null, '2027-03-01', '2027-03-31')));
    }

    public function test_le_droit_global_lit_tous_les_magasins_et_filtre(): void
    {
        $this->assertSame([4, 2, 1, 3], $this->ids(Pointeuse::liste(8, null, '2027-03-01', '2027-03-31')));
        $this->assertSame([3], $this->ids(Pointeuse::liste(8, 11, '2027-03-01', '2027-03-31')));
    }

    public function test_sans_view_la_liste_des_autres_est_vide(): void
    {
        // Eva et Alice n'ont que `clock` : même avec un magasin en paramètre, rien.
        $this->assertSame([], Pointeuse::liste(9, null, '2027-03-01', '2027-03-31'));
        $this->assertSame([], Pointeuse::liste(1, 10, '2027-03-01', '2027-03-31'));
    }

    public function test_la_liste_donne_le_prevu_a_cote_du_reel(): void
    {
        $lignes = Pointeuse::liste(6, 10, '2027-03-10', '2027-03-10');

        $this->assertSame([2, 1], $this->ids($lignes));
        $this->assertSame('Alice', $lignes[1]->employe);
        $this->assertSame('08:00', $lignes[1]->prevu_debut_local->format('H:i'));
        $this->assertSame('12:00', $lignes[1]->prevu_fin_local->format('H:i'));
        $this->assertNull($lignes[0]->prevu_debut_local);
    }

    public function test_le_filtre_de_magasins_suit_le_droit_de_lecture(): void
    {
        $this->assertSame([10 => 'Magasin 10'], Pointeuse::magasinsLisibles(6));
        $this->assertSame([10 => 'Magasin 10', 11 => 'Magasin 11'], Pointeuse::magasinsLisibles(8));
        $this->assertSame([], Pointeuse::magasinsLisibles(9));
    }

    public function test_la_periode_par_defaut_couvre_les_magasins_en_avance_sur_utc(): void
    {
        $maintenant = CarbonImmutable::parse('2027-03-10 20:00:00', 'UTC');

        $this->assertSame(['2027-02-08', '2027-03-11'], Pointeuse::periodeParDefaut($maintenant));

        // 20:00 UTC = 05:00 le 11 à Tokyo : le pointage du jour local (11) reste dans la période par défaut.
        $this->magasin(20, 'Asia/Tokyo');
        $this->utilisateur(20, 'Tokyo');
        $this->affecter(20, 20);
        $this->droits(20, ['timeclock.clock'], 20);
        Pointeuse::entrer(20, 20, $maintenant);

        $this->assertCount(1, Pointeuse::historique(20, ...Pointeuse::periodeParDefaut($maintenant)));
    }

    public function test_une_periode_inversee_ou_invalide_donne_une_liste_vide(): void
    {
        $this->assertSame([], Pointeuse::liste(8, null, '2027-03-31', '2027-03-01'));
        $this->assertSame([], Pointeuse::liste(8, null, 'n\'importe quoi', '2027-03-01'));
    }
}
