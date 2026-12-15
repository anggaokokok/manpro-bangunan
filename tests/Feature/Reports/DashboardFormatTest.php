<?php

namespace Tests\Feature\Reports;

use App\Domains\Reports\Filament\Widgets\Support\DashboardFormat;
use Tests\TestCase;

/**
 * Formatter murni dashboard: grouping ribuan dari string
 * (termasuk nominal 20 digit tanpa float), desimal koma
 * Indonesia, dan persen rencana dari varian.
 */
class DashboardFormatTest extends TestCase
{
    public function test_money_formats_idr_grouping_and_decimals(): void
    {
        $this->assertSame('Rp105.000.000', DashboardFormat::money('105000000.00', 'IDR'));
        $this->assertSame('Rp1.500,50', DashboardFormat::money('1500.50', 'IDR'));
        $this->assertSame('-Rp1.500,50', DashboardFormat::money('-1500.50', 'IDR'));
        $this->assertSame('Rp0', DashboardFormat::money('0.00', 'IDR'));
        $this->assertSame('Rp999,99', DashboardFormat::money('999.99', 'IDR'));
        $this->assertSame('Rp1.000,50', DashboardFormat::money('1000.5', 'IDR'));
        $this->assertSame('Rp1.000.000', DashboardFormat::money('1000000.00', 'IDR'));
    }

    public function test_money_formats_huge_amount_without_float_and_other_currencies(): void
    {
        $this->assertSame('Rp12.345.678.901.234.567.890', DashboardFormat::money('12345678901234567890.00', 'IDR'));
        $this->assertSame('USD 250.000', DashboardFormat::money('250000.00', 'USD'));
        $this->assertSame('USD 250.000', DashboardFormat::money('250000.00', 'usd'));
        $this->assertSame('-USD 250.000', DashboardFormat::money('-250000.00', 'USD'));
    }

    public function test_percent_trims_trailing_zeros_and_uses_comma_decimal(): void
    {
        $this->assertSame('32%', DashboardFormat::percent('32.0000'));
        $this->assertSame('-18%', DashboardFormat::percent('-18.0000'));
        $this->assertSame('12,3456%', DashboardFormat::percent('12.3456'));
        $this->assertSame('12,34%', DashboardFormat::percent('12.3400'));
        $this->assertSame('0%', DashboardFormat::percent('0.0000'));
        $this->assertSame('100%', DashboardFormat::percent('100.0000'));
    }

    public function test_planned_percent_is_actual_minus_variance_or_null_without_baseline(): void
    {
        $this->assertSame('50.0000', DashboardFormat::plannedPercent('32.0000', '-18.0000'));
        $this->assertSame('40.0000', DashboardFormat::plannedPercent('50.0000', '10.0000'));
        $this->assertNull(DashboardFormat::plannedPercent('32.0000', null));
        $this->assertNull(DashboardFormat::plannedPercent('0.0000', null));
    }
}
