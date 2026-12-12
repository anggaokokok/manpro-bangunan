<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DailyReport>
 */
class DailyReportFactory extends Factory
{
    protected $model = DailyReport::class;

    /**
     * company/project/reporter tidak otomatis se-scope (pola
     * PurchaseRequestFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek dan pelapornya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'report_date' => fake()->date(),
            'status' => DailyReport::STATUS_DRAFT,
            'reported_by' => User::factory(),
            'weather' => null,
            'work_summary' => null,
            'obstacles' => null,
            'instructions' => null,
            'submitted_at' => null,
            'locked_at' => null,
            'client_uuid' => null,
        ];
    }
}
