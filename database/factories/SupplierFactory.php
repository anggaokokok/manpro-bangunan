<?php

namespace Database\Factories;

use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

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
            'code' => 'SUP-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->company(),
            'address' => fake()->word(),
            'contact_name' => fake()->word(),
            'contact_phone' => fake()->word(),
            'tax_id' => fake()->word(),
            'is_active' => true,
        ];
    }
}
