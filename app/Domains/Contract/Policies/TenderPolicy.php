<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\Tender;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy Tender: baca digerbang contract.tenders.view dengan scope
 * lenient (withinReadScope — baris branch-null terlihat se-company),
 * mutasi digerbang permission-nya masing-masing dengan scope strict
 * (withinScope). Transisi award/cancel hanya dari tender Open adalah
 * aturan TenderService.
 */
class TenderPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.tenders.view');
    }

    public function view(User $user, Tender $tender): bool
    {
        return $user->can('contract.tenders.view') && $this->withinReadScope($user, $tender);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.tenders.create');
    }

    public function update(User $user, Tender $tender): bool
    {
        return $user->can('contract.tenders.update') && $this->withinScope($user, $tender);
    }

    public function delete(User $user, Tender $tender): bool
    {
        return $user->can('contract.tenders.delete') && $this->withinScope($user, $tender);
    }
}
