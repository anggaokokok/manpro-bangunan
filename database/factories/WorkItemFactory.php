<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Master\Models\WorkItemCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkItem>
 */
class WorkItemFactory extends Factory
{
    protected $model = WorkItem::class;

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
            'code' => 'WI-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->words(2, true),
            'unit_id' => Unit::factory(),
            'category_id' => WorkItemCategory::factory(),
            'specification' => fake()->word(),
            'currency_code' => 'IDR',
            'is_active' => true,
        ];
    }
}
