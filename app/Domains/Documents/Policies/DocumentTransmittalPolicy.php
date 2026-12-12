<?php

namespace App\Domains\Documents\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy header transmittal: baca digerbang
 * documents.transmittals.view dengan scope lenient
 * (withinReadScope), create digerbang .create, dan
 * update/delete digerbang permission-nya masing-masing dengan
 * scope strict (withinScope) plus proyek bukan Closed (Task 3:
 * gerbang Closed pada policy mengikuti invariant read-only
 * proyek Closed di samping guard service). Lifecycle
 * Draft->Sent->Received tetap hanya lewat
 * DocumentTransmittalService; policy ini hanya gerbang UI/aksi.
 */
class DocumentTransmittalPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('documents.transmittals.view');
    }

    public function view(User $user, DocumentTransmittal $transmittal): bool
    {
        return $user->can('documents.transmittals.view')
            && $this->withinReadScope($user, $transmittal);
    }

    public function create(User $user): bool
    {
        return $user->can('documents.transmittals.create');
    }

    public function update(User $user, DocumentTransmittal $transmittal): bool
    {
        return $user->can('documents.transmittals.update')
            && $this->withinScope($user, $transmittal)
            && $transmittal->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, DocumentTransmittal $transmittal): bool
    {
        return $user->can('documents.transmittals.delete')
            && $this->withinScope($user, $transmittal)
            && $transmittal->project?->status !== Project::STATUS_CLOSED;
    }
}
