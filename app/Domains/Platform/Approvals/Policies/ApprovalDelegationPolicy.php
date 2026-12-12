<?php

namespace App\Domains\Platform\Approvals\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Gerbang delegasi: approvals.config.manage (katalog Task 3 tidak
 * memiliki permission delegasi khusus; delegasi adalah bagian dari
 * konfigurasi approval) + scope company aktor terhadap delegasi.
 */
class ApprovalDelegationPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('approvals.config.manage');
    }

    public function view(User $user, ApprovalDelegation $delegation): bool
    {
        return $user->can('approvals.config.manage') && $this->withinScope($user, $delegation);
    }

    public function create(User $user): bool
    {
        return $user->can('approvals.config.manage');
    }

    public function update(User $user, ApprovalDelegation $delegation): bool
    {
        return $user->can('approvals.config.manage') && $this->withinScope($user, $delegation);
    }

    public function delete(User $user, ApprovalDelegation $delegation): bool
    {
        return $user->can('approvals.config.manage') && $this->withinScope($user, $delegation);
    }
}
