<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\TenderClarification;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy TenderClarification mengikuti tender induknya (pola
 * ContractGuaranteePolicy): tidak ada permission katalog baru untuk
 * klarifikasi. Baca memakai permission contract.tenders.view dengan
 * scope lenient terhadap tender; update/delete memakai permission
 * update/delete tender dengan scope strict terhadap tender.
 */
class TenderClarificationPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.tenders.view');
    }

    public function view(User $user, TenderClarification $clarification): bool
    {
        $tender = $clarification->tender;

        return $tender !== null
            && $user->can('contract.tenders.view')
            && $this->withinReadScope($user, $tender);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.tenders.create');
    }

    public function update(User $user, TenderClarification $clarification): bool
    {
        $tender = $clarification->tender;

        return $tender !== null
            && $user->can('contract.tenders.update')
            && $this->withinScope($user, $tender);
    }

    public function delete(User $user, TenderClarification $clarification): bool
    {
        $tender = $clarification->tender;

        return $tender !== null
            && $user->can('contract.tenders.delete')
            && $this->withinScope($user, $tender);
    }
}
