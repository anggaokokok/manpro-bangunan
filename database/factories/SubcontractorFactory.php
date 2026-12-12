<?php

namespace Database\Factories;

use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subcontractor>
 */
class SubcontractorFactory extends Factory
{
    protected $model = Subcontractor::class;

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
            'code' => 'SUB-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->company(),
            'address' => fake()->word(),
            'contact_name' => fake()->word(),
            'contact_phone' => fake()->word(),
            'specialization' => fake()->word(),
            'is_active' => true,
        ];
    }
}
