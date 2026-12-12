<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ScheduleTaskRabAllocation: baca digerbang
 * engineering.schedule-allocations.view dengan scope lenient
 * (withinReadScope), mutasi digerbang permission-nya
 * masing-masing dengan scope strict (withinScope) terhadap
 * record alokasi yang scope-nya diturunkan dari task.
 */
class ScheduleTaskRabAllocationPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.schedule-allocations.view');
    }

    public function view(User $user, ScheduleTaskRabAllocation $allocation): bool
    {
        return $user->can('engineering.schedule-allocations.view') && $this->withinReadScope($user, $allocation);
    }

    public function create(User $user): bool
    {
        return $user->can('engineering.schedule-allocations.create');
    }

    public function update(User $user, ScheduleTaskRabAllocation $allocation): bool
    {
        return $user->can('engineering.schedule-allocations.update')
            && $this->withinScope($user, $allocation)
            && $allocation->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ScheduleTaskRabAllocation $allocation): bool
    {
        return $user->can('engineering.schedule-allocations.delete')
            && $this->withinScope($user, $allocation)
            && $allocation->project?->status !== Project::STATUS_CLOSED;
    }
}
