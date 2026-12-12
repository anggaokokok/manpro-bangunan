<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;

class CompanyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('platform.companies.manage');
    }

    public function view(User $user, Company $company): bool
    {
        return $user->can('platform.companies.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('platform.companies.manage');
    }

    public function update(User $user, Company $company): bool
    {
        return $user->can('platform.companies.manage');
    }

    public function delete(User $user, Company $company): bool
    {
        return $user->can('platform.companies.manage');
    }
}
