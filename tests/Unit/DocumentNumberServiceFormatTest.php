<?php

namespace Tests\Unit;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentNumberServiceFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_format_with_company_branch_project_type_year_and_sequence(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);

        $number = app(DocumentNumberService::class)->format(
            $company->id, $branch->id, 'PRJ001', 'INV', 1, null, new \DateTimeImmutable('2026-01-15')
        );

        $this->assertSame('KNS-JKT-PRJ001-INV-2026-000001', $number);
    }

    public function test_format_without_branch_and_project_uses_hq_and_prj_keys(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);

        $number = app(DocumentNumberService::class)->format(
            $company->id, null, null, 'INV', 2, null, new \DateTimeImmutable('2026-01-15')
        );

        $this->assertSame('KNS-HQ-PRJ-INV-2026-000002', $number);
    }

    public function test_format_with_custom_template(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);

        $number = app(DocumentNumberService::class)->format(
            $company->id, null, null, 'INV', 1, '{TYPE}-{YEAR}-{SEQ}', new \DateTimeImmutable('2026-01-15')
        );

        $this->assertSame('INV-2026-000001', $number);
    }
}
