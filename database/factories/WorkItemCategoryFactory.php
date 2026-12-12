<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\WorkItemCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkItemCategory>
 */
class WorkItemCategoryFactory extends Factory
{
    protected $model = WorkItemCategory::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'name' => fake()->unique()->word(),
            'is_active' => true,
        ];
    }
}
