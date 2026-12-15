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
        $trimmed = self::trimDecimalZeros($normalized);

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

    /**
     * Tanggal `Y-m-d` valid → `d/m/Y`; null → null; input yang
     * tidak valid dikembalikan apa adanya.
     */
    public static function dateId(?string $ymd): ?string
    {
        if ($ymd === null) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if ($date === false || $date->format('Y-m-d') !== $ymd) {
            return $ymd;
        }

        return $date->format('d/m/Y');
    }

    /**
     * Persen bertanda: `+` bila positif, `-` bila negatif, tanpa
     * tanda bila nol; pecahan nol di ujung dibuang, koma desimal.
     */
    public static function signedPercent(string $percent): string
    {
        $normalized = bcadd(trim($percent), '0', 4);
        $comparison = bccomp($normalized, '0', 4);
        $trimmed = self::trimDecimalZeros($normalized);
        $core = $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
        $sign = $comparison > 0 ? '+' : '';

        return $sign.str_replace('.', ',', $core).'%';
    }

    /**
     * Jepit persen ke rentang 0–100 untuk lebar bar (hanya
     * untuk tampilan lebar, bukan untuk teks angka).
     */
    public static function clampPercent(?string $percent): ?string
    {
        if ($percent === null) {
            return null;
        }

        if (bccomp($percent, '0', 4) < 0) {
            return '0';
        }

        return bccomp($percent, '100', 4) > 0 ? '100' : bcadd($percent, '0', 4);
    }

    /**
     * Pangsa persen amount dari base; null bila base ≤ 0.
     */
    public static function sharePercent(string $amount, string $base): ?string
    {
        return bccomp($base, '0', 4) <= 0 ? null : bcdiv(bcmul($amount, '100', 4), $base, 4);
    }

    /**
     * Nilai absolut string: buang tanda `-` di depan bila ada.
     */
    public static function absolute(string $amount): string
    {
        return str_starts_with($amount, '-') ? substr($amount, 1) : $amount;
    }

    private static function trimDecimalZeros(string $normalized): string
    {
        return rtrim(rtrim($normalized, '0'), '.');
    }

    private static function groupInteger(string $integer): string
    {
        $digits = ltrim($integer, '0');
        $digits = $digits === '' ? '0' : $digits;
        $groups = str_split(strrev($digits), 3);

        return strrev(implode('.', $groups));
    }
}
