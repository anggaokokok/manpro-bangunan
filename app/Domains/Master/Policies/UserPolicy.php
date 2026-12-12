<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class UserPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('platform.users.manage');
    }

    public function view(User $user, User $model): bool
    {
        return $user->can('platform.users.manage') && $this->withinScope($user, $model);
    }

    public function create(User $user): bool
    {
        return $user->can('platform.users.manage');
    }

    public function update(User $user, User $model): bool
    {
        return $user->can('platform.users.manage') && $this->withinScope($user, $model);
    }

    public function delete(User $user, User $model): bool
    {
        return $user->can('platform.users.manage') && $this->withinScope($user, $model);
    }
}
