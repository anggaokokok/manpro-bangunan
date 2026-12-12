<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Company;
use App\Domains\Platform\Currency\Models\Currency;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Currency\Services\CurrencyService;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrencyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_rate_picks_latest_effective_at_or_before_date(): void
    {
        $company = Company::factory()->create();
        ExchangeRate::factory()->create(['company_id' => $company->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15000.000000', 'effective_at' => '2026-01-01 00:00:00']);
        ExchangeRate::factory()->create(['company_id' => $company->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '16000.000000', 'effective_at' => '2026-02-01 00:00:00']);

        $service = app(CurrencyService::class);
        $this->assertSame('IDR', $service->defaultCurrency());
        // Ruling P-15 (menang atas brief bila bertentangan): rate di atas
        // milik company, jadi snapshotRate/convert dipanggil dengan
        // companyId itu; panggilan 3-argumen brief hanya menyelesaikan
        // pool global dan tidak akan menemukan rate milik company.
        $this->assertSame('15000.000000', $service->snapshotRate('USD', 'IDR', new \DateTimeImmutable('2026-01-15'), $company->id));
        $this->assertSame('30000.00', $service->convert('2', 'USD', 'IDR', new \DateTimeImmutable('2026-01-15'), $company->id));
        $this->assertSame('1.000000', $service->snapshotRate('IDR', 'IDR', new \DateTimeImmutable('2026-01-15')));
    }

    public function test_snapshot_rate_prefers_own_company_rate_then_global_rate(): void
    {
        // Ruling P-15: snapshotRate(from, to, at, ?companyId) mengutamakan
        // rate company sendiri, lalu rate global; tidak pernah rate company lain.
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $companyC = Company::factory()->create();

        ExchangeRate::factory()->create(['company_id' => $companyA->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15000.000000', 'effective_at' => '2026-01-01 00:00:00']);
        ExchangeRate::factory()->create(['company_id' => null, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '14000.000000', 'effective_at' => '2026-01-10 00:00:00']);
        ExchangeRate::factory()->create(['company_id' => $companyB->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '17000.000000', 'effective_at' => '2026-01-01 00:00:00']);

        $service = app(CurrencyService::class);
        $at = new \DateTimeImmutable('2026-01-15');

        // Rate company sendiri menang atas global yang effective_at-nya lebih baru.
        $this->assertSame('15000.000000', $service->snapshotRate('USD', 'IDR', $at, $companyA->id));
        $this->assertSame('17000.000000', $service->snapshotRate('USD', 'IDR', $at, $companyB->id));
        // Company tanpa rate sendiri jatuh ke global; panggilan 3-argumen tetap global.
        $this->assertSame('14000.000000', $service->snapshotRate('USD', 'IDR', $at, $companyC->id));
        $this->assertSame('14000.000000', $service->snapshotRate('USD', 'IDR', $at));
        $this->assertSame('30000.00', $service->convert('2', 'USD', 'IDR', $at, $companyA->id));
    }

    public function test_convert_without_any_rate_throws_exchange_rate_not_found(): void
    {
        $service = app(CurrencyService::class);
        $at = new \DateTimeImmutable('2026-01-15');

        $this->assertNull($service->snapshotRate('EUR', 'USD', $at));

        try {
            $service->convert('100', 'EUR', 'USD', $at);
            $this->fail('convert() tanpa rate harus melempar DomainException.');
        } catch (\DomainException $e) {
            $this->assertSame('EXCHANGE_RATE_NOT_FOUND', $e->getMessage());
        }
    }

    public function test_currency_seeder_creates_idr_default_idempotently(): void
    {
        $this->seed(CurrencySeeder::class);
        $this->seed(CurrencySeeder::class);

        $this->assertSame(1, Currency::query()->where('code', 'IDR')->count());
        $this->assertTrue((bool) Currency::query()->where('code', 'IDR')->value('is_default'));
        $this->assertSame('IDR', app(CurrencyService::class)->defaultCurrency());
    }
}
