<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class MaterialPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.materials.view');
    }

    public function view(User $user, Material $material): bool
    {
        return $user->can('master.materials.view') && $this->withinScope($user, $material);
    }

    public function create(User $user): bool
    {
        return $user->can('master.materials.create');
    }

    public function update(User $user, Material $material): bool
    {
        return $user->can('master.materials.update') && $this->withinScope($user, $material);
    }

    public function delete(User $user, Material $material): bool
    {
        return $user->can('master.materials.delete') && $this->withinScope($user, $material);
    }

    /**
     * Penandaan/perubahan klasifikasi kritis khusus Engineering: wajib
     * dalam scope company/cabang (rumus ChecksCompanyBranch), berperan
     * Engineering, dan memegang permission set_criticality. Metode ini
     * dinilai langsung oleh MaterialService — bukan lewat Gate::before —
     * sehingga tidak ada bypass peran untuk aktor platform mana pun.
     */
    public function updateCriticality(User $user, Material $material): bool
    {
        return $this->withinScope($user, $material)
            && $user->hasRole('Engineering')
            && $user->can('master.materials.set_criticality');
    }
}
