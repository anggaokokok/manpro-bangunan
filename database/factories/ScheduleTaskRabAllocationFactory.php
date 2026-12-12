<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduleTaskRabAllocation>
 */
class ScheduleTaskRabAllocationFactory extends Factory
{
    protected $model = ScheduleTaskRabAllocation::class;

    /**
     * Define the model's default state.
     *
     * company/project/task/item tidak otomatis sejalan (pola
     * ScheduleTaskDependencyFactory): fixture wajib override
     * eksplisit agar task dan item se-proyek dan se-revisi.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'schedule_task_id' => ScheduleTask::factory(),
            'rab_item_id' => RabItem::factory(),
            'allocated_weight_percent' => '10.0000',
        ];
    }
}
