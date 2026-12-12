<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy TenderParticipant mengikuti tender induknya (pola
 * ContractGuaranteePolicy): tidak ada permission katalog baru untuk
 * peserta. Baca memakai permission contract.tenders.view dengan
 * scope lenient terhadap tender; update/delete memakai permission
 * update/delete tender dengan scope strict terhadap tender.
 */
class TenderParticipantPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.tenders.view');
    }

    public function view(User $user, TenderParticipant $participant): bool
    {
        $tender = $participant->tender;

        return $tender !== null
            && $user->can('contract.tenders.view')
            && $this->withinReadScope($user, $tender);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.tenders.create');
    }

    public function update(User $user, TenderParticipant $participant): bool
    {
        $tender = $participant->tender;

        return $tender !== null
            && $user->can('contract.tenders.update')
            && $this->withinScope($user, $tender);
    }

    public function delete(User $user, TenderParticipant $participant): bool
    {
        $tender = $participant->tender;

        return $tender !== null
            && $user->can('contract.tenders.delete')
            && $this->withinScope($user, $tender);
    }
}
