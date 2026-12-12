<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\User;

class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('platform.branches.manage');
    }

    public function view(User $user, Branch $branch): bool
    {
        return $user->can('platform.branches.manage') && $this->withinScope($user, $branch);
    }

    public function create(User $user): bool
    {
        return $user->can('platform.branches.manage');
    }

    public function update(User $user, Branch $branch): bool
    {
        return $user->can('platform.branches.manage') && $this->withinScope($user, $branch);
    }

    public function delete(User $user, Branch $branch): bool
    {
        return $user->can('platform.branches.manage') && $this->withinScope($user, $branch);
    }

    private function withinScope(User $user, Branch $branch): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        if ((int) $user->company_id !== (int) $branch->company_id) {
            return false;
        }

        return $user->branch_id === null || (int) $user->branch_id === (int) $branch->id;
    }
}
