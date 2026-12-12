<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy RabRevision: baca digerbang engineering.rab-revisions.view
 * dengan scope lenient (withinReadScope — baris branch-null terlihat
 * se-company), mutasi digerbang permission-nya masing-masing
 * dengan scope strict (withinScope). Update hanya untuk revisi
 * Draft (selain guard service yang sama).
 */
class RabRevisionPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.rab-revisions.view');
    }

    public function view(User $user, RabRevision $revision): bool
    {
        return $user->can('engineering.rab-revisions.view') && $this->withinReadScope($user, $revision);
    }

    public function create(User $user): bool
    {
        return $user->can('engineering.rab-revisions.create');
    }

    public function update(User $user, RabRevision $revision): bool
    {
        return $user->can('engineering.rab-revisions.update')
            && $this->withinScope($user, $revision)
            && $revision->project?->status !== Project::STATUS_CLOSED
            && $revision->status === RabRevision::STATUS_DRAFT;
    }

    public function delete(User $user, RabRevision $revision): bool
    {
        return $user->can('engineering.rab-revisions.delete')
            && $this->withinScope($user, $revision)
            && $revision->project?->status !== Project::STATUS_CLOSED;
    }
}
