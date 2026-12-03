<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Kintai\Contract\Pointage\FournisseurPointages;
use Kintai\Contract\Pointage\Pointage;
use Throwable;

/**
 * Heures réelles fournies au noyau : pointages non supprimés d'un magasin qui commencent dans la fenêtre, en UTC. Une ligne
 * invalide (fin avant début, donnée corrompue) est ignorée seule : `Pointage` lèverait, et le noyau écarterait alors tous
 * les pointages du bundle pour ce magasin.
 */
final class FournisseurTimeclock implements FournisseurPointages
{
    private const FORMAT_BASE = 'Y-m-d H:i:s';

    /** @return list<Pointage> */
    public function pointagesDu(int $magasinId, CarbonInterface $du, CarbonInterface $au): array
    {
        $du = CarbonImmutable::instance($du)->utc();
        $au = CarbonImmutable::instance($au)->utc();

        if ($au->lt($du)) {
            return [];
        }

        $pointages = [];

        $lignes = DB::table('timeclock_pointages')
            ->where('store_id', $magasinId)->whereNull('deleted_at')
            ->whereBetween('debut_utc', [$du->format(self::FORMAT_BASE), $au->format(self::FORMAT_BASE)])
            ->orderBy('debut_utc')->orderBy('id')
            ->get(['user_id', 'store_id', 'debut_utc', 'fin_utc']);

        foreach ($lignes as $ligne) {
            try {
                $pointages[] = new Pointage(
                    (int) $ligne->user_id,
                    (int) $ligne->store_id,
                    CarbonImmutable::createFromFormat(self::FORMAT_BASE, (string) $ligne->debut_utc, 'UTC'),
                    $ligne->fin_utc === null ? null : CarbonImmutable::createFromFormat(self::FORMAT_BASE, (string) $ligne->fin_utc, 'UTC'),
                );
            } catch (Throwable) {
                continue;
            }
        }

        return $pointages;
    }
}
