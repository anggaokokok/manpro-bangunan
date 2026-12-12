<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class UnitPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.units.view');
    }

    public function view(User $user, Unit $unit): bool
    {
        return $user->can('master.units.view') && $this->withinScope($user, $unit);
    }

    public function create(User $user): bool
    {
        return $user->can('master.units.create');
    }

    public function update(User $user, Unit $unit): bool
    {
        return $user->can('master.units.update') && $this->withinScope($user, $unit);
    }

    public function delete(User $user, Unit $unit): bool
    {
        return $user->can('master.units.delete') && $this->withinScope($user, $unit);
    }
}
