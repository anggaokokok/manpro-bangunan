<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\TenderBid;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy TenderBid mengikuti tender induknya (pola
 * ContractGuaranteePolicy): tidak ada permission katalog baru untuk
 * bid. Baca memakai permission contract.tenders.view dengan scope
 * lenient terhadap tender; update/delete memakai permission
 * update/delete tender dengan scope strict terhadap tender. Bid
 * adalah submission — tidak ada halaman edit/update pada resource;
 * is_winner hanya diubah TenderService::award.
 */
class TenderBidPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.tenders.view');
    }

    public function view(User $user, TenderBid $bid): bool
    {
        $tender = $bid->tender;

        return $tender !== null
            && $user->can('contract.tenders.view')
            && $this->withinReadScope($user, $tender);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.tenders.create');
    }

    public function update(User $user, TenderBid $bid): bool
    {
        $tender = $bid->tender;

        return $tender !== null
            && $user->can('contract.tenders.update')
            && $this->withinScope($user, $tender);
    }

    public function delete(User $user, TenderBid $bid): bool
    {
        $tender = $bid->tender;

        return $tender !== null
            && $user->can('contract.tenders.delete')
            && $this->withinScope($user, $tender);
    }
}
