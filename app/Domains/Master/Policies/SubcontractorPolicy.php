<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class SubcontractorPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.subcontractors.view');
    }

    public function view(User $user, Subcontractor $subcontractor): bool
    {
        return $user->can('master.subcontractors.view') && $this->withinScope($user, $subcontractor);
    }

    public function create(User $user): bool
    {
        return $user->can('master.subcontractors.create');
    }

    public function update(User $user, Subcontractor $subcontractor): bool
    {
        return $user->can('master.subcontractors.update') && $this->withinScope($user, $subcontractor);
    }

    public function delete(User $user, Subcontractor $subcontractor): bool
    {
        return $user->can('master.subcontractors.delete') && $this->withinScope($user, $subcontractor);
    }
}
