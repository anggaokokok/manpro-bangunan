<?php

namespace Database\Factories;

use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    protected $model = Client::class;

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
            'code' => 'CLI-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->company(),
            'address' => fake()->word(),
            'contact_name' => fake()->word(),
            'contact_phone' => fake()->word(),
            'contact_email' => fake()->word(),
            'is_active' => true,
        ];
    }
}
