<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class EquipmentPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.equipment.view');
    }

    public function view(User $user, Equipment $equipment): bool
    {
        return $user->can('master.equipment.view') && $this->withinScope($user, $equipment);
    }

    public function create(User $user): bool
    {
        return $user->can('master.equipment.create');
    }

    public function update(User $user, Equipment $equipment): bool
    {
        return $user->can('master.equipment.update') && $this->withinScope($user, $equipment);
    }

    public function delete(User $user, Equipment $equipment): bool
    {
        return $user->can('master.equipment.delete') && $this->withinScope($user, $equipment);
    }
}
