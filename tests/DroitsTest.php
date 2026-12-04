<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Kintai\Bundles\Timeclock\Pointeuse;
use Kintai\Contract\Droits\DroitsMagasin;

/** Droits par magasin : le bundle passe par le service `DroitsMagasin` du contrat (ici un faux lié au conteneur). */
final class DroitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->droits(1, ['timeclock.view', 'timeclock.create']);          // global
        $this->droits(2, ['timeclock.view'], 10);                         // magasin 10
        $this->droits(2, ['timeclock.manage', 'timeclock.view'], 11);      // magasin 11 (doublon de view)
    }

    private function service(): DroitsMagasin
    {
        return app(DroitsMagasin::class);
    }

    public function test_un_droit_global_vaut_pour_tout_magasin_et_pour_l_organisation(): void
    {
        $this->assertNull(Pointeuse::perimetre(1, 'timeclock.create'));
        $this->assertTrue($this->service()->peut(1, 'timeclock.create', null));
        $this->assertTrue($this->service()->peut(1, 'timeclock.create', 99));
        $this->assertFalse($this->service()->peut(1, 'timeclock.manage', 99));
    }

    public function test_un_droit_de_magasin_ne_vaut_que_pour_ce_magasin(): void
    {
        $this->assertSame([10, 11], Pointeuse::perimetre(2, 'timeclock.view'));
        $this->assertTrue($this->service()->peut(2, 'timeclock.view', 10));
        $this->assertFalse($this->service()->peut(2, 'timeclock.view', 12));
    }

    public function test_quelque_part_ne_suffit_pas_pour_l_organisation(): void
    {
        $this->assertFalse($this->service()->peut(2, 'timeclock.manage', null));
        $this->assertTrue($this->service()->peut(2, 'timeclock.manage', 11));
    }

    public function test_sans_droit_rien_n_est_permis(): void
    {
        $this->assertSame([], Pointeuse::perimetre(3, 'timeclock.view'));
        $this->assertFalse($this->service()->peut(3, 'timeclock.view', 10));
    }
}
