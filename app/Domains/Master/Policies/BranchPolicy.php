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
        return $user->can('platform.branches.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('platform.branches.manage');
    }

    public function update(User $user, Branch $branch): bool
    {
        return $user->can('platform.branches.manage');
    }

    public function delete(User $user, Branch $branch): bool
    {
        return $user->can('platform.branches.manage');
    }
}
