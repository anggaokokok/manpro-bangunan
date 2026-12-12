<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class RolePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->company_id === null && $user->can('platform.roles.manage');
    }

    public function view(User $user, Role $model): bool
    {
        return $user->company_id === null
            && $user->can('platform.roles.manage')
            && $this->withinScope($user, $model);
    }

    public function create(User $user): bool
    {
        return $user->company_id === null && $user->can('platform.roles.manage');
    }

    public function update(User $user, Role $model): bool
    {
        return $user->company_id === null
            && $user->can('platform.roles.manage')
            && $this->withinScope($user, $model);
    }

    public function delete(User $user, Role $model): bool
    {
        return $user->company_id === null
            && $user->can('platform.roles.manage')
            && $this->withinScope($user, $model);
    }
}
