<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class WorkItemPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.work-items.view');
    }

    public function view(User $user, WorkItem $workItem): bool
    {
        return $user->can('master.work-items.view') && $this->withinScope($user, $workItem);
    }

    public function create(User $user): bool
    {
        return $user->can('master.work-items.create');
    }

    public function update(User $user, WorkItem $workItem): bool
    {
        return $user->can('master.work-items.update') && $this->withinScope($user, $workItem);
    }

    public function delete(User $user, WorkItem $workItem): bool
    {
        return $user->can('master.work-items.delete') && $this->withinScope($user, $workItem);
    }
}
