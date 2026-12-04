<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Kintai\Bundles\Timeclock\FournisseurTimeclock;
use Kintai\Bundles\Timeclock\TimeclockBundle;
use Kintai\Contract\Pointage\FournisseurPointages;
use Kintai\Contract\Pointage\Pointage;

/** Heures réelles fournies au noyau (contrat révision 3). */
final class FournisseurTest extends TestCase
{
    private FournisseurTimeclock $fournisseur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fournisseur = new FournisseurTimeclock;

        $this->pointage(1, 1, 10, '2027-03-10 07:05:00', '2027-03-10 11:10:00');
        $this->pointage(2, 2, 10, '2027-03-10 08:00:00');
        $this->pointage(3, 3, 11, '2027-03-10 08:00:00', '2027-03-10 12:00:00');
        $this->pointage(4, 1, 10, '2027-03-12 08:00:00', '2027-03-12 09:00:00');
        $this->pointage(5, 1, 10, '2027-03-10 13:00:00', '2027-03-10 14:00:00');
        DB::table('timeclock_pointages')->where('id', 5)->update(['deleted_at' => '2027-03-10 15:00:00']);
    }

    /**
     * @param  list<Pointage>  $pointages
     * @return list<int>
     */
    private function utilisateurs(array $pointages): array
    {
        return array_map(fn (Pointage $p): int => $p->utilisateurId, $pointages);
    }

    public function test_le_bundle_declare_le_fournisseur(): void
    {
        $fournisseurs = (new TimeclockBundle)->fournisseursPointages();

        $this->assertCount(1, $fournisseurs);
        $this->assertInstanceOf(FournisseurPointages::class, $fournisseurs[0]);
    }

    public function test_fenetre_et_magasin_sont_respectes_et_les_supprimes_exclus(): void
    {
        $pointages = $this->fournisseur->pointagesDu(
            10, CarbonImmutable::parse('2027-03-10 00:00:00', 'UTC'), CarbonImmutable::parse('2027-03-10 23:59:59', 'UTC'),
        );

        $this->assertSame([1, 2], $this->utilisateurs($pointages));
        $this->assertSame(10, $pointages[0]->magasinId);
    }

    public function test_les_instants_sont_en_utc_et_le_pointage_ouvert_n_a_pas_de_fin(): void
    {
        $pointages = $this->fournisseur->pointagesDu(
            10, CarbonImmutable::parse('2027-03-10 00:00:00', 'UTC'), CarbonImmutable::parse('2027-03-10 23:59:59', 'UTC'),
        );

        $this->assertSame('UTC', $pointages[0]->debut->timezoneName);
        $this->assertSame('2027-03-10 07:05:00', $pointages[0]->debut->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-10 11:10:00', $pointages[0]->fin?->format('Y-m-d H:i:s'));
        $this->assertNull($pointages[1]->fin);
    }

    public function test_la_fenetre_peut_etre_donnee_dans_un_autre_fuseau(): void
    {
        // 2027-03-10 16:00 à Tokyo = 07:00 UTC : le pointage de 07:05 UTC est dedans, pas celui de 08:00 (hors borne haute 17:00 = 08:00).
        $pointages = $this->fournisseur->pointagesDu(
            10, CarbonImmutable::parse('2027-03-10 16:00:00', 'Asia/Tokyo'), CarbonImmutable::parse('2027-03-10 16:30:00', 'Asia/Tokyo'),
        );

        $this->assertSame([1], $this->utilisateurs($pointages));
    }

    public function test_une_ligne_invalide_est_ignoree_sans_perdre_les_autres(): void
    {
        // Fin antérieure au début (donnée corrompue) : `Pointage` lèverait ; les autres pointages doivent rester.
        $this->pointage(6, 4, 10, '2027-03-10 10:00:00', '2027-03-10 09:00:00');

        $pointages = $this->fournisseur->pointagesDu(
            10, CarbonImmutable::parse('2027-03-10 00:00:00', 'UTC'), CarbonImmutable::parse('2027-03-10 23:59:59', 'UTC'),
        );

        $this->assertSame([1, 2], $this->utilisateurs($pointages));
    }

    public function test_magasin_sans_pointage_ou_fenetre_inversee_donne_une_liste_vide(): void
    {
        $jour = CarbonImmutable::parse('2027-03-10 00:00:00', 'UTC');

        $this->assertSame([], $this->fournisseur->pointagesDu(99, $jour, $jour->endOfDay()));
        $this->assertSame([], $this->fournisseur->pointagesDu(10, $jour->endOfDay(), $jour));
    }
}
