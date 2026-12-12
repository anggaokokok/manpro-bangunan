<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleTaskDependency>
 */
class ScheduleTaskDependencyFactory extends Factory
{
    protected $model = ScheduleTaskDependency::class;

    /**
     * Define the model's default state.
     *
     * company/project/kedua task tidak otomatis sejalan (pola
     * RabItemFactory): fixture wajib override eksplisit agar
     * kedua task dan proyeknya se-scope se-proyek.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'predecessor_task_id' => ScheduleTask::factory(),
            'successor_task_id' => ScheduleTask::factory(),
            'type' => ScheduleTaskDependency::TYPE_FS,
            'lag_days' => 0,
        ];
    }
}
