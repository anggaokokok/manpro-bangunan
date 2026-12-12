<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ScheduleTaskDependency: baca digerbang
 * engineering.schedule-dependencies.view dengan scope lenient
 * (withinReadScope), mutasi digerbang permission-nya
 * masing-masing dengan scope strict (withinScope) terhadap
 * record yang scope-nya diturunkan dari proyek kedua task.
 */
class ScheduleTaskDependencyPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.schedule-dependencies.view');
    }

    public function view(User $user, ScheduleTaskDependency $dependency): bool
    {
        return $user->can('engineering.schedule-dependencies.view') && $this->withinReadScope($user, $dependency);
    }

    public function create(User $user): bool
    {
        return $user->can('engineering.schedule-dependencies.create');
    }

    public function update(User $user, ScheduleTaskDependency $dependency): bool
    {
        return $user->can('engineering.schedule-dependencies.update')
            && $this->withinScope($user, $dependency)
            && $dependency->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ScheduleTaskDependency $dependency): bool
    {
        return $user->can('engineering.schedule-dependencies.delete')
            && $this->withinScope($user, $dependency)
            && $dependency->project?->status !== Project::STATUS_CLOSED;
    }
}
