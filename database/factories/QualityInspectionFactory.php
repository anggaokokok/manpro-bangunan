<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Quality\Models\QualityInspection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QualityInspection>
 */
class QualityInspectionFactory extends Factory
{
    protected $model = QualityInspection::class;

    /**
     * Define the model's default state.
     *
     * company/project/item/peminta tidak otomatis se-scope (pola
     * ProgressEntryFactory): fixture wajib override eksplisit agar
     * company/branch sejalan dengan proyek RabItem induknya. Baris
     * berstatus Recorded beserta hasil dibuat langsung lewat
     * override di test — jalur resmi Draft -> Recorded hanya lewat
     * QualityInspectionService.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'rab_item_id' => RabItem::factory(),
            'progress_entry_id' => null,
            'inspection_type' => QualityInspection::TYPE_RFI,
            'inspection_date' => fake()->date(),
            'status' => QualityInspection::STATUS_DRAFT,
            'result' => null,
            'requested_by' => User::factory(),
            'inspected_by' => null,
            'inspected_at' => null,
            'notes' => null,
        ];
    }
}
