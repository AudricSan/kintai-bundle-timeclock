<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\Timeclock\Pointeuse;

/**
 * Entrée et sortie. Acteurs : 1 Alice (magasin 10 Paris, droit de pointer), 2 Bob (magasin 10, sans droit), 3 Dina (magasin
 * 11 Tokyo), 4 Hana (membre des deux, droit global), 5 Ines (membre inactive de 10).
 */
final class PointerTest extends TestCase
{
    private CarbonImmutable $maintenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenant = CarbonImmutable::parse('2027-03-10 08:00:00', 'UTC');

        foreach ([1 => 'Alice', 2 => 'Bob', 3 => 'Dina', 4 => 'Hana', 5 => 'Ines'] as $id => $nom) {
            $this->utilisateur($id, $nom);
        }
        $this->magasin(10);
        $this->magasin(11, 'Asia/Tokyo');
        $this->magasin(12, 'Europe/Paris', '2027-01-01 00:00:00');

        $this->affecter(1, 10);
        $this->affecter(2, 10);
        $this->affecter(3, 11);
        $this->affecter(4, 10);
        $this->affecter(4, 11);
        $this->affecter(5, 10, false);

        $this->droits(1, ['timeclock.clock'], 10);
        $this->droits(3, ['timeclock.clock'], 11);
        $this->droits(4, ['timeclock.clock']);
        $this->droits(5, ['timeclock.clock'], 10);
    }

    /** @return array<string, mixed> */
    private function ligne(int $id): array
    {
        return (array) DB::table('timeclock_pointages')->where('id', $id)->first();
    }

    public function test_entree_puis_sortie_stockent_l_utc_et_le_jour_local_du_magasin(): void
    {
        $id = Pointeuse::entrer(1, null, $this->maintenant);

        $ligne = $this->ligne($id);
        $this->assertSame(1, (int) $ligne['user_id']);
        $this->assertSame(10, (int) $ligne['store_id']);
        $this->assertSame('2027-03-10 08:00:00', $ligne['debut_utc']);
        $this->assertSame('2027-03-10', $ligne['date_locale']);
        $this->assertNull($ligne['fin_utc']);
        $this->assertSame(1, (int) $ligne['ouvert_pour']);

        $this->assertSame($id, Pointeuse::sortir(1, $this->maintenant->addMinutes(95)));

        $ligne = $this->ligne($id);
        $this->assertSame('2027-03-10 09:35:00', $ligne['fin_utc']);
        $this->assertNull($ligne['ouvert_pour']);
    }

    public function test_le_jour_local_suit_le_fuseau_du_magasin(): void
    {
        // 23:30 UTC = 08:30 le lendemain à Tokyo.
        $id = Pointeuse::entrer(3, 11, CarbonImmutable::parse('2027-03-10 23:30:00', 'UTC'));

        $this->assertSame('2027-03-11', $this->ligne($id)['date_locale']);
        $this->assertSame('2027-03-10 23:30:00', $this->ligne($id)['debut_utc']);
    }

    public function test_un_seul_pointage_ouvert_par_employe(): void
    {
        Pointeuse::entrer(1, null, $this->maintenant);

        try {
            Pointeuse::entrer(1, null, $this->maintenant->addMinute());
            $this->fail('Une seconde entrée aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame(__('timeclock.error_already_open'), $e->errors()['store_id'][0]);
        }

        $this->assertSame(1, DB::table('timeclock_pointages')->count());
    }

    public function test_la_base_interdit_deux_pointages_ouverts_pour_le_meme_employe(): void
    {
        Pointeuse::entrer(4, 10, $this->maintenant);

        // Même en contournant le service : l'index unique protège (double clic concurrent).
        $this->expectException(QueryException::class);
        DB::table('timeclock_pointages')->insert([
            'user_id' => 4, 'store_id' => 11, 'debut_utc' => '2027-03-10 08:01:00', 'date_locale' => '2027-03-10', 'ouvert_pour' => 4,
        ]);
    }

    public function test_le_pointage_ferme_permet_une_nouvelle_entree(): void
    {
        $premier = Pointeuse::entrer(1, null, $this->maintenant);
        Pointeuse::sortir(1, $this->maintenant->addHour());
        $second = Pointeuse::entrer(1, null, $this->maintenant->addHours(2));

        $this->assertNotSame($premier, $second);
    }

    public function test_sortie_sans_entree_refusee(): void
    {
        $this->expectException(ValidationException::class);
        Pointeuse::sortir(1, $this->maintenant);
    }

    public function test_sans_droit_de_pointer_dans_ce_magasin_refuse(): void
    {
        // Bob est membre du magasin 10 mais n'a pas `timeclock.clock`.
        try {
            Pointeuse::entrer(2, 10, $this->maintenant);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store_id', $e->errors());
        }

        $this->assertSame(0, DB::table('timeclock_pointages')->count());
    }

    public function test_un_droit_de_pointer_dans_un_autre_magasin_ne_suffit_pas(): void
    {
        // Dina a le droit à Tokyo (11) mais n'est pas membre de 10.
        $this->expectException(ValidationException::class);
        Pointeuse::entrer(3, 10, $this->maintenant);
    }

    public function test_membre_inactif_magasin_supprime_ou_inconnu_refuses(): void
    {
        $this->affecter(1, 12);

        foreach ([[5, 10], [1, 12], [1, 99]] as [$utilisateur, $magasin]) {
            try {
                Pointeuse::entrer($utilisateur, $magasin, $this->maintenant);
                $this->fail("Entrée de {$utilisateur} dans {$magasin} aurait dû être refusée.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, DB::table('timeclock_pointages')->count());
    }

    public function test_un_compte_desactive_ne_pointe_pas(): void
    {
        DB::table('users')->where('id', 1)->update(['actif' => false]);

        $this->expectException(ValidationException::class);
        Pointeuse::entrer(1, 10, $this->maintenant);
    }

    public function test_plusieurs_magasins_le_choix_est_obligatoire_et_controle(): void
    {
        try {
            Pointeuse::entrer(4, null, $this->maintenant);
            $this->fail('Le magasin aurait dû être exigé.');
        } catch (ValidationException $e) {
            $this->assertSame(__('timeclock.error_store_required'), $e->errors()['store_id'][0]);
        }

        $id = Pointeuse::entrer(4, 11, $this->maintenant);
        $this->assertSame(11, (int) $this->ligne($id)['store_id']);
    }

    public function test_aucun_magasin_possible_refuse(): void
    {
        $this->utilisateur(9, 'Zoe');

        try {
            Pointeuse::entrer(9, null, $this->maintenant);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame(__('timeclock.error_no_store'), $e->errors()['store_id'][0]);
        }
    }

    public function test_l_entree_se_rattache_au_shift_qui_couvre_l_instant(): void
    {
        $this->shift(1, 1, 10, '2027-03-10 07:30:00', '2027-03-10 12:00:00');
        // Autres : shift d'un collègue, shift supprimé, shift d'un autre magasin, shift trop lointain.
        $this->shift(2, 2, 10, '2027-03-10 07:30:00', '2027-03-10 12:00:00');
        $this->shift(3, 1, 10, '2027-03-10 07:45:00', '2027-03-10 12:00:00', '2027-03-09 00:00:00');
        $this->shift(4, 1, 11, '2027-03-10 07:30:00', '2027-03-10 12:00:00');
        $this->shift(5, 1, 10, '2027-03-10 13:00:00', '2027-03-10 18:00:00');

        $id = Pointeuse::entrer(1, null, $this->maintenant);

        $this->assertSame(1, (int) $this->ligne($id)['shift_id']);
    }

    public function test_sans_shift_a_proximite_aucun_rattachement(): void
    {
        $this->shift(1, 1, 10, '2027-03-10 08:30:00', '2027-03-10 12:00:00');   // commence dans 30 min : retenu
        $this->shift(2, 4, 10, '2027-03-10 12:00:00', '2027-03-10 16:00:00');   // commence dans 4 h : trop tôt
        $this->shift(3, 4, 10, '2027-03-10 02:00:00', '2027-03-10 07:00:00');   // déjà fini

        $this->assertSame(1, (int) $this->ligne(Pointeuse::entrer(1, null, $this->maintenant))['shift_id']);
        $this->assertNull($this->ligne(Pointeuse::entrer(4, 10, $this->maintenant))['shift_id']);
    }

    public function test_l_etat_dit_si_un_pointage_est_ouvert_et_ou_pointer(): void
    {
        $etat = Pointeuse::etat(4);
        $this->assertNull($etat['ouvert']);
        $this->assertSame([10 => 'Magasin 10', 11 => 'Magasin 11'], $etat['magasins']);

        Pointeuse::entrer(4, 11, $this->maintenant);
        $etat = Pointeuse::etat(4);

        $this->assertSame(11, (int) $etat['ouvert']->store_id);
        $this->assertSame('Magasin 11', $etat['ouvert']->magasin);
        $this->assertSame('2027-03-10 17:00', $etat['ouvert']->debut_local->format('Y-m-d H:i'));
    }

    public function test_deux_employes_pointent_chacun_pour_soi(): void
    {
        $this->droits(2, ['timeclock.clock'], 10);

        $a = Pointeuse::entrer(1, null, $this->maintenant);
        $b = Pointeuse::entrer(2, null, $this->maintenant);

        // Alice ne ferme que son pointage.
        $this->assertSame($a, Pointeuse::sortir(1, $this->maintenant->addHour()));
        $this->assertNull($this->ligne($a)['ouvert_pour']);
        $this->assertSame(2, (int) $this->ligne($b)['ouvert_pour']);
        $this->assertNull($this->ligne($b)['fin_utc']);
    }
}
