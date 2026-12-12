<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleMilestone>
 */
class ScheduleMilestoneFactory extends Factory
{
    protected $model = ScheduleMilestone::class;

    /**
     * Define the model's default state.
     *
     * company/project/task tidak otomatis sejalan (pola
     * RabItemFactory): fixture wajib override eksplisit mengikuti
     * proyek induknya, termasuk code yang unik per proyek.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'schedule_task_id' => null,
            'code' => strtoupper(fake()->unique()->lexify('????')),
            'name' => fake()->words(2, true),
            'planned_date' => '2026-01-10',
            'description' => fake()->word(),
        ];
    }
}
