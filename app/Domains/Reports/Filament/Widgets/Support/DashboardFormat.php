<?php

namespace App\Domains\Reports\Filament\Widgets\Support;

/**
 * Formatter string murni untuk dashboard direksi: nominal dan
 * persen diturunkan dengan bcmath dari string service apa
 * adanya (tidak pernah lewat float), pengelompokan ribuan
 * dilakukan pada string digit, pemisah desimal Indonesia.
 */
class DashboardFormat
{
    /**
     * Format nominal: IDR diprefix "Rp" tanpa spasi, mata uang
     * lain diprefix kode terupper-trim diikuti spasi. Pecahan
     * `,00` dibuang; pecahan lain dipertahankan 2 digit.
     */
    public static function money(string $amount, string $currency): string
    {
        $normalized = bcadd(trim($amount), '0', 2);
        $negative = bccomp($normalized, '0', 2) < 0;
        $absolute = $negative ? substr($normalized, 1) : $normalized;
        [$integer, $decimal] = array_pad(explode('.', $absolute, 2), 2, '00');

        $grouped = self::groupInteger($integer);
        $fraction = $decimal === '00' ? '' : ','.$decimal;
        $code = strtoupper(trim($currency));
        $prefix = $code === 'IDR' ? 'Rp' : $code.' ';

        return ($negative ? '-' : '').$prefix.$grouped.$fraction;
    }

    /**
     * Format persen: normalisasi 4dp, nol pecahan di ujung
     * dibuang, pemisah desimal koma, sufiks %.
     */
    public static function percent(string $percent): string
    {
        $normalized = bcadd(trim($percent), '0', 4);
        $trimmed = rtrim(rtrim($normalized, '0'), '.');

        return str_replace('.', ',', $trimmed === '' || $trimmed === '-' ? '0' : $trimmed).'%';
    }

    /**
     * Persen rencana = aktual − varian (varian = aktual −
     * rencana); null bila varian null (tanpa baseline).
     */
    public static function plannedPercent(string $actual, ?string $variance): ?string
    {
        return $variance === null ? null : bcsub($actual, $variance, 4);
    }

    private static function groupInteger(string $integer): string
    {
        $digits = ltrim($integer, '0');
        $digits = $digits === '' ? '0' : $digits;
        $groups = str_split(strrev($digits), 3);

        return strrev(implode('.', $groups));
    }
}
