<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class SupplierPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.suppliers.view');
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $user->can('master.suppliers.view') && $this->withinScope($user, $supplier);
    }

    public function create(User $user): bool
    {
        return $user->can('master.suppliers.create');
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $user->can('master.suppliers.update') && $this->withinScope($user, $supplier);
    }

    public function delete(User $user, Supplier $supplier): bool
    {
        return $user->can('master.suppliers.delete') && $this->withinScope($user, $supplier);
    }
}
