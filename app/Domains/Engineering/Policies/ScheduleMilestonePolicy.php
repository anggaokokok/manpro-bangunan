<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ScheduleMilestone: baca digerbang
 * engineering.schedule-milestones.view dengan scope lenient
 * (withinReadScope), mutasi digerbang permission-nya
 * masing-masing dengan scope strict (withinScope) terhadap
 * record yang scope-nya diturunkan dari proyek induknya.
 */
class ScheduleMilestonePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.schedule-milestones.view');
    }

    public function view(User $user, ScheduleMilestone $milestone): bool
    {
        return $user->can('engineering.schedule-milestones.view') && $this->withinReadScope($user, $milestone);
    }

    public function create(User $user): bool
    {
        return $user->can('engineering.schedule-milestones.create');
    }

    public function update(User $user, ScheduleMilestone $milestone): bool
    {
        return $user->can('engineering.schedule-milestones.update')
            && $this->withinScope($user, $milestone)
            && $milestone->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ScheduleMilestone $milestone): bool
    {
        return $user->can('engineering.schedule-milestones.delete')
            && $this->withinScope($user, $milestone)
            && $milestone->project?->status !== Project::STATUS_CLOSED;
    }
}
