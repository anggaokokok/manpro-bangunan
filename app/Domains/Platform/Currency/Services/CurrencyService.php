<?php

namespace App\Domains\Platform\Currency\Services;

use App\Domains\Platform\Currency\Models\Currency;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use DateTimeImmutable;
use DomainException;

/**
 * Snapshot kurs multi-mata-uang untuk transaksi keuangan (Task 7+).
 *
 * Semua nilai uang/kurs adalah string decimal di boundary; tidak ada
 * float. snapshotRate mengambil rate baris exchange_rates terakhir
 * dengan effective_at <= $at untuk pasangan persis itu. Ruling P-15:
 * bila $companyId diberikan, rate milik company itu diutamakan, lalu
 * rate global (company_id null); rate milik company lain tidak pernah
 * dipakai. Hasil dinormalisasi bcadd($rate, '0', 6).
 */
class CurrencyService
{
    /**
     * Kode mata uang default: baris is_default dari tabel currencies,
     * dengan fallback fondasi 'IDR' (dibuat CurrencySeeder) bila belum
     * ada baris default.
     */
    public function defaultCurrency(): string
    {
        $code = Currency::query()
            ->where('is_default', true)
            ->orderBy('id')
            ->value('code');

        return $code !== null ? strtoupper(trim((string) $code)) : 'IDR';
    }

    /**
     * Rate snapshot untuk pasangan persis pada saat $at; null bila belum
     * ada rate yang effective. from == to selalu '1.000000' tanpa
     * menyentuh tabel.
     */
    public function snapshotRate(string $fromCurrency, string $toCurrency, DateTimeImmutable $at, ?int $companyId = null): ?string
    {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === $to) {
            return '1.000000';
        }

        $rate = $companyId !== null ? $this->latestRate($from, $to, $at, $companyId) : null;
        $rate ??= $this->latestRate($from, $to, $at, null);

        return $rate !== null ? bcadd($rate, '0', 6) : null;
    }

    /**
     * Konversi amount dengan rate snapshot: bcmul($amount, rate, 2)
     * (bcmath memotong ke 2dp). Signature $companyId opsional mengikuti
     * snapshotRate (ruling P-15) agar konversi per-company memakai rate
     * yang sama; panggilan 4-argumen brief tetap kompatibel.
     *
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND bila rate snapshot tidak ada
     */
    public function convert(string $amount, string $fromCurrency, string $toCurrency, DateTimeImmutable $at, ?int $companyId = null): string
    {
        $rate = $this->snapshotRate($fromCurrency, $toCurrency, $at, $companyId);

        if ($rate === null) {
            throw new DomainException('EXCHANGE_RATE_NOT_FOUND');
        }

        return bcmul($amount, $rate, 2);
    }

    /**
     * Rate terakhir dengan effective_at <= $at pada satu pool kepemilikan:
     * company tertentu bila $companyId diberikan, selain itu hanya pool
     * global (company_id null). Seri effective_at dipecahkan id terbesar
     * (baris terbaru yang dibuat menang).
     */
    private function latestRate(string $fromCurrency, string $toCurrency, DateTimeImmutable $at, ?int $companyId): ?string
    {
        $query = ExchangeRate::query()
            ->where('from_currency', $fromCurrency)
            ->where('to_currency', $toCurrency)
            ->where('effective_at', '<=', $at->format('Y-m-d H:i:s'))
            ->orderByDesc('effective_at')
            ->orderByDesc('id');

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        } else {
            $query->whereNull('company_id');
        }

        $rate = $query->value('rate');

        return $rate !== null ? (string) $rate : null;
    }
}
