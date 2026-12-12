<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProgressEntry>
 */
class ProgressEntryFactory extends Factory
{
    protected $model = ProgressEntry::class;

    /**
     * company/project/laporan/item/pengukur tidak otomatis
     * se-scope (pola DailyReportFactory): fixture wajib override
     * eksplisit agar company/branch sejalan dengan proyek dan
     * laporan/item induknya. Baris berstatus selain Draft
     * (mis. Approved untuk fixture kumulatif) dibuat langsung
     * lewat override `status` di test — jalur resmi Draft ->
     * Submitted -> Approved hanya lewat service Task 2/4/5.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'daily_report_id' => DailyReport::factory(),
            'rab_item_id' => RabItem::factory(),
            'opname_period_id' => null,
            'measured_by' => User::factory(),
            'verified_by' => null,
            'progress_date' => fake()->date(),
            'period_volume' => '1.0000',
            'cumulative_volume' => null,
            'notes' => null,
            'status' => ProgressEntry::STATUS_DRAFT,
            'client_uuid' => null,
            'submitted_at' => null,
            'approved_at' => null,
        ];
    }
}
