<?php

namespace Database\Factories;

use App\Domains\Master\Models\Worker;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Worker>
 */
class WorkerFactory extends Factory
{
    protected $model = Worker::class;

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
            'code' => 'WRK-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->name(),
            'phone' => fake()->word(),
            'trade' => fake()->word(),
            'is_active' => true,
        ];
    }
}
