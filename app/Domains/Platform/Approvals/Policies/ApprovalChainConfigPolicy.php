<?php

namespace App\Domains\Platform\Approvals\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalChainConfig;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Gerbang konfigurasi rantai: approvals.config.manage + scope
 * company/branch aktor. Resource adalah jalur UI untuk remap
 * rantai; pengajuan yang sedang berjalan tidak terpengaruh karena
 * step-nya sudah disnapshot saat submit.
 */
class ApprovalChainConfigPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('approvals.config.manage');
    }

    public function view(User $user, ApprovalChainConfig $config): bool
    {
        return $user->can('approvals.config.manage') && $this->withinScope($user, $config);
    }

    public function create(User $user): bool
    {
        return $user->can('approvals.config.manage');
    }

    public function update(User $user, ApprovalChainConfig $config): bool
    {
        return $user->can('approvals.config.manage') && $this->withinScope($user, $config);
    }

    public function delete(User $user, ApprovalChainConfig $config): bool
    {
        return $user->can('approvals.config.manage') && $this->withinScope($user, $config);
    }
}
