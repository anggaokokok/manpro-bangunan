<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItemCategory;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class WorkItemCategoryPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.work-item-categories.view');
    }

    public function view(User $user, WorkItemCategory $category): bool
    {
        return $user->can('master.work-item-categories.view') && $this->withinScope($user, $category);
    }

    public function create(User $user): bool
    {
        return $user->can('master.work-item-categories.create');
    }

    public function update(User $user, WorkItemCategory $category): bool
    {
        return $user->can('master.work-item-categories.update') && $this->withinScope($user, $category);
    }

    public function delete(User $user, WorkItemCategory $category): bool
    {
        return $user->can('master.work-item-categories.delete') && $this->withinScope($user, $category);
    }
}
