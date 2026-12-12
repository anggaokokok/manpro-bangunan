<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\MaterialCategory;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class MaterialCategoryPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.categories.view');
    }

    public function view(User $user, MaterialCategory $category): bool
    {
        return $user->can('master.categories.view') && $this->withinScope($user, $category);
    }

    public function create(User $user): bool
    {
        return $user->can('master.categories.create');
    }

    public function update(User $user, MaterialCategory $category): bool
    {
        return $user->can('master.categories.update') && $this->withinScope($user, $category);
    }

    public function delete(User $user, MaterialCategory $category): bool
    {
        return $user->can('master.categories.delete') && $this->withinScope($user, $category);
    }
}
