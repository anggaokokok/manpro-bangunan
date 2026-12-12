<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ContractGuarantee mengikuti kontrak induknya: tidak ada
 * permission katalog baru untuk guarantee. Baca memakai permission
 * contract.contracts.view dengan scope lenient terhadap kontrak;
 * update/delete memakai permission update/delete kontrak dengan
 * scope strict terhadap kontrak.
 */
class ContractGuaranteePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.contracts.view');
    }

    public function view(User $user, ContractGuarantee $guarantee): bool
    {
        $contract = $guarantee->contract;

        return $contract !== null
            && $user->can('contract.contracts.view')
            && $this->withinReadScope($user, $contract);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.contracts.create');
    }

    public function update(User $user, ContractGuarantee $guarantee): bool
    {
        $contract = $guarantee->contract;

        return $contract !== null
            && $user->can('contract.contracts.update')
            && $this->withinScope($user, $contract)
            && $contract->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ContractGuarantee $guarantee): bool
    {
        $contract = $guarantee->contract;

        return $contract !== null
            && $user->can('contract.contracts.delete')
            && $this->withinScope($user, $contract)
            && $contract->project?->status !== Project::STATUS_CLOSED;
    }
}
