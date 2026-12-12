<?php

namespace App\Domains\Documents\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy register korespondensi: baca digerbang
 * documents.correspondences.view dengan scope lenient
 * (withinReadScope) — termasuk record milik proyek Closed, yang
 * riwayat suratnya tetap terbaca (pola Task 5); create digerbang
 * .create; update/delete digerbang permission-nya masing-masing
 * dengan scope strict (withinScope) plus proyek bukan Closed
 * (Task 3: gerbang Closed pada policy mengikuti invariant
 * read-only proyek Closed di samping guard service). Lifecycle
 * Registered->Archived dan penempelan lampiran tetap hanya lewat
 * ProjectCorrespondenceService; policy ini hanya gerbang UI/aksi.
 */
class ProjectCorrespondencePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('documents.correspondences.view');
    }

    public function view(User $user, ProjectCorrespondence $correspondence): bool
    {
        return $user->can('documents.correspondences.view')
            && $this->withinReadScope($user, $correspondence);
    }

    public function create(User $user): bool
    {
        return $user->can('documents.correspondences.create');
    }

    public function update(User $user, ProjectCorrespondence $correspondence): bool
    {
        return $user->can('documents.correspondences.update')
            && $this->withinScope($user, $correspondence)
            && $correspondence->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ProjectCorrespondence $correspondence): bool
    {
        return $user->can('documents.correspondences.delete')
            && $this->withinScope($user, $correspondence)
            && $correspondence->project?->status !== Project::STATUS_CLOSED;
    }
}
