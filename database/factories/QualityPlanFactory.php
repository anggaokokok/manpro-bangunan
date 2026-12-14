<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Quality\Models\QualityPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QualityPlan>
 */
class QualityPlanFactory extends Factory
{
    protected $model = QualityPlan::class;

    /**
     * Define the model's default state.
     *
     * company/project/item tidak otomatis se-scope (pola
     * ProgressEntryFactory): fixture wajib override eksplisit agar
     * company/branch sejalan dengan proyek pemiliknya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'rab_item_id' => null,
            'title' => fake()->words(3, true),
            'notes' => null,
        ];
    }
}
