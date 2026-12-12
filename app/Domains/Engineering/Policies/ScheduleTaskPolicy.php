<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ScheduleTask: baca digerbang
 * engineering.schedule-tasks.view dengan scope lenient
 * (withinReadScope — baris branch-null terlihat se-company),
 * mutasi digerbang permission-nya masing-masing dengan scope
 * strict (withinScope), mengikuti proyek induknya.
 */
class ScheduleTaskPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.schedule-tasks.view');
    }

    public function view(User $user, ScheduleTask $task): bool
    {
        return $user->can('engineering.schedule-tasks.view') && $this->withinReadScope($user, $task);
    }

    public function create(User $user): bool
    {
        return $user->can('engineering.schedule-tasks.create');
    }

    public function update(User $user, ScheduleTask $task): bool
    {
        return $user->can('engineering.schedule-tasks.update')
            && $this->withinScope($user, $task)
            && $task->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ScheduleTask $task): bool
    {
        return $user->can('engineering.schedule-tasks.delete')
            && $this->withinScope($user, $task)
            && $task->project?->status !== Project::STATUS_CLOSED;
    }
}
