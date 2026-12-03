<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MigrationTest extends TestCase
{
    public function test_les_tables_ont_les_colonnes_attendues(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'user_id', 'store_id', 'shift_id', 'debut_utc', 'fin_utc', 'date_locale', 'ouvert_pour', 'created_at', 'updated_at', 'deleted_at'],
            Schema::getColumnListing('timeclock_pointages'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'pointage_id', 'acteur_id', 'action', 'ancien_debut_utc', 'ancien_fin_utc', 'nouveau_debut_utc', 'nouveau_fin_utc', 'motif', 'cree_le'],
            Schema::getColumnListing('timeclock_corrections'),
        );
    }

    public function test_un_seul_pointage_ouvert_par_employe_mais_autant_de_fermes_que_voulu(): void
    {
        $base = ['user_id' => 1, 'store_id' => 10, 'debut_utc' => '2027-03-10 08:00:00', 'date_locale' => '2027-03-10'];

        // Plusieurs pointages clos (ouvert_pour nul) : permis.
        DB::table('timeclock_pointages')->insert([$base + ['fin_utc' => '2027-03-10 09:00:00'], $base + ['fin_utc' => '2027-03-10 10:00:00']]);
        DB::table('timeclock_pointages')->insert($base + ['ouvert_pour' => 1]);
        DB::table('timeclock_pointages')->insert(['user_id' => 2] + $base + ['ouvert_pour' => 2]);

        $this->expectException(QueryException::class);
        DB::table('timeclock_pointages')->insert($base + ['ouvert_pour' => 1]);
    }

    public function test_les_migrations_sont_prefixees_par_le_slug(): void
    {
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $fichier) {
            $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_timeclock_.+\.php$/', basename($fichier));
        }
    }

    public function test_la_migration_se_defait(): void
    {
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $fichier) {
            (require $fichier)->down();
        }

        foreach (['timeclock_pointages', 'timeclock_corrections'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
    }
}
