<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleTask>
 */
class ScheduleTaskFactory extends Factory
{
    protected $model = ScheduleTask::class;

    /**
     * Define the model's default state.
     *
     * company/project/revisi tidak otomatis sejalan (pola
     * RabItemFactory): fixture wajib override eksplisit mengikuti
     * proyek induknya, termasuk code yang unik per proyek.
     * Tanggal default konsisten dengan duration_days inklusif 10.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'rab_revision_id' => null,
            'code' => strtoupper(fake()->unique()->lexify('????')),
            'name' => fake()->words(2, true),
            'description' => fake()->word(),
            'planned_start_date' => '2026-01-01',
            'planned_end_date' => '2026-01-10',
            'duration_days' => 10,
            'status' => ScheduleTask::STATUS_PLANNED,
        ];
    }
}
