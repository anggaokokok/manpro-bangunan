<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy Contract: baca digerbang contract.contracts.view dengan
 * scope lenient (withinReadScope), mutasi digerbang permission-nya
 * masing-masing dengan scope strict (withinScope). Kontrak
 * Completed/Terminated tidak dapat diubah lewat update, dan
 * kontrak milik proyek Closed tidak dapat diubah/dihapus.
 */
class ContractPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.contracts.view');
    }

    public function view(User $user, Contract $contract): bool
    {
        return $user->can('contract.contracts.view') && $this->withinReadScope($user, $contract);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.contracts.create');
    }

    public function update(User $user, Contract $contract): bool
    {
        return $user->can('contract.contracts.update')
            && $this->withinScope($user, $contract)
            && $contract->project?->status !== Project::STATUS_CLOSED
            && $contract->status !== Contract::STATUS_COMPLETED
            && $contract->status !== Contract::STATUS_TERMINATED;
    }

    public function delete(User $user, Contract $contract): bool
    {
        return $user->can('contract.contracts.delete')
            && $this->withinScope($user, $contract)
            && $contract->project?->status !== Project::STATUS_CLOSED;
    }
}
