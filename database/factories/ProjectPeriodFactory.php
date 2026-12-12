<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectPeriod>
 */
class ProjectPeriodFactory extends Factory
{
    protected $model = ProjectPeriod::class;

    /**
     * Define the model's default state.
     *
     * branch_key/project_key tidak diisi di sini: hook saving model
     * selalu menghitungnya dari branch_id/project_id.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => null,
            'year' => fake()->numberBetween(2000, 2099),
            'month' => fake()->numberBetween(1, 12),
            'status' => ProjectPeriod::STATUS_OPEN,
            'locked_at' => null,
            'locked_by' => null,
        ];
    }
}
