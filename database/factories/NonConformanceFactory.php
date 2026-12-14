<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Quality\Models\NonConformance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NonConformance>
 */
class NonConformanceFactory extends Factory
{
    protected $model = NonConformance::class;

    /**
     * Define the model's default state.
     *
     * company/project/item/aktor tidak otomatis se-scope (pola
     * LabTestFactory): fixture wajib override eksplisit agar
     * company/branch sejalan dengan proyek RabItem induknya. Lifecycle
     * Open -> Closed beserta `number` hanya lewat
     * NonConformanceService — factory dipakai untuk fixture baca.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'number' => 'NCR-FACTORY-'.fake()->unique()->numerify('######'),
            'rab_item_id' => RabItem::factory(),
            'progress_entry_id' => null,
            'quality_inspection_id' => null,
            'lab_test_id' => null,
            'reported_date' => fake()->date(),
            'description' => fake()->sentence(),
            'corrective_action' => null,
            'status' => NonConformance::STATUS_OPEN,
            'opened_by' => User::factory(),
            'closed_by' => null,
            'closed_at' => null,
            'closed_date' => null,
            'closure_notes' => null,
        ];
    }
}
