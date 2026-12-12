<?php

namespace Database\Factories;

use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Equipment>
 */
class EquipmentFactory extends Factory
{
    protected $model = Equipment::class;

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
            'code' => 'EQP-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->words(2, true),
            'category' => fake()->word(),
            'notes' => fake()->word(),
            'is_active' => true,
        ];
    }
}
