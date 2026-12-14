<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Company;
use App\Domains\Quality\Models\LabTest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabTest>
 */
class LabTestFactory extends Factory
{
    protected $model = LabTest::class;

    /**
     * Define the model's default state.
     *
     * company/project/item/teknisi tidak otomatis se-scope (pola
     * QualityInspectionFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek RabItem induknya.
     * Baris Recorded beserta hasil dibuat langsung lewat override
     * di test — jalur resmi Draft -> Recorded hanya lewat
     * LabTestService.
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
            'test_type' => LabTest::TYPE_CONCRETE,
            'sample_date' => fake()->date(),
            'test_date' => null,
            'status' => LabTest::STATUS_DRAFT,
            'result_status' => null,
            'result_value' => null,
            'result_unit' => null,
            'tested_by' => null,
            'tested_at' => null,
            'external_certificate_number' => null,
            'notes' => null,
        ];
    }
}
