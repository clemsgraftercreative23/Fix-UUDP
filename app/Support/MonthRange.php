<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Rentang tanggal untuk filter "bulan X s/d bulan Y".
 *
 * Dulu tiap controller memakai "Y-m-30" sebagai batas akhir: transaksi tanggal
 * 30 (setelah jam 00:00) dan 31 hilang, dan Februari selalu kosong karena
 * 30 Februari bukan tanggal yang valid di MySQL.
 */
class MonthRange
{
    /**
     * @param int|string $first bulan awal (1-12)
     * @param int|string $last  bulan akhir (1-12)
     * @return string[] [awal bulan pertama 00:00:00, akhir bulan terakhir 23:59:59]
     */
    public static function between($first, $last, ?int $year = null): array
    {
        $year = $year ?: (int) date('Y');
        $clamp = function ($month) {
            return max(1, min(12, (int) $month));
        };

        return [
            Carbon::create($year, $clamp($first), 1)->startOfMonth()->toDateTimeString(),
            Carbon::create($year, $clamp($last), 1)->endOfMonth()->toDateTimeString(),
        ];
    }
}
