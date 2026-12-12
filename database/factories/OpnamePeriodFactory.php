<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpnamePeriod>
 */
class OpnamePeriodFactory extends Factory
{
    protected $model = OpnamePeriod::class;

    /**
     * company/project tidak otomatis se-scope (pola
     * DailyReportFactory): fixture wajib override eksplisit agar
     * company/branch sejalan dengan proyek pemilik kelompok.
     * Jalur resmi pembuatan tetap OpnamePeriodService::create
     * (nomor kanonis + validasi overlap).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'number' => fake()->unique()->numerify('OPN-######'),
            'period_type' => OpnamePeriod::PERIOD_TYPE_MONTHLY,
            'period_start' => '2026-03-01',
            'period_end' => '2026-03-31',
            'status' => OpnamePeriod::STATUS_DRAFT,
            'submitted_by' => null,
            'submitted_at' => null,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
        ];
    }
}
