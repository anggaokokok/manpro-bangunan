<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy RabItem mengikuti revisi induknya untuk scope (pola
 * TenderBidPolicy terhadap tender): baca memakai permission
 * engineering.rab-items.view dengan scope lenient terhadap
 * revisi; update/delete memakai permission-nya masing-masing
 * dengan scope strict terhadap revisi dan mensyaratkan revisi
 * Draft, sama seperti guard RabRevisionService.
 */
class RabItemPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.rab-items.view');
    }

    public function view(User $user, RabItem $item): bool
    {
        $revision = $item->rabRevision;

        return $revision !== null
            && $user->can('engineering.rab-items.view')
            && $this->withinReadScope($user, $revision);
    }

    public function create(User $user): bool
    {
        return $user->can('engineering.rab-items.create');
    }

    public function update(User $user, RabItem $item): bool
    {
        $revision = $item->rabRevision;

        return $revision !== null
            && $user->can('engineering.rab-items.update')
            && $this->withinScope($user, $revision)
            && $item->project?->status !== Project::STATUS_CLOSED
            && $revision->status === RabRevision::STATUS_DRAFT;
    }

    public function delete(User $user, RabItem $item): bool
    {
        $revision = $item->rabRevision;

        return $revision !== null
            && $user->can('engineering.rab-items.delete')
            && $this->withinScope($user, $revision)
            && $item->project?->status !== Project::STATUS_CLOSED
            && $revision->status === RabRevision::STATUS_DRAFT;
    }
}
