<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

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
            'code' => 'PRJ-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->words(3, true),
            'client_id' => Client::factory(),
            'project_manager_id' => User::factory(),
            'estimated_value' => null,
            'currency_code' => 'IDR',
            'start_date' => null,
            'end_date' => null,
            'status' => Project::STATUS_DRAFT,
        ];
    }
}
