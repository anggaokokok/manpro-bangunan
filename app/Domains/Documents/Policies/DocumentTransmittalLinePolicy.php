<?php

namespace App\Domains\Documents\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentTransmittalLine;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy baris transmittal mengikuti header induknya (pola
 * TenderBidPolicy terhadap tender): tidak ada permission katalog
 * terpisah untuk baris. Baca memakai
 * documents.transmittals.view dengan scope lenient terhadap
 * header; create memakai .create header; update/delete memakai
 * permission header terkait dengan scope strict terhadap header
 * plus proyek header bukan Closed, mengikuti gerbang header.
 * Mutasi baris sesungguhnya hanya lewat
 * DocumentTransmittalService::addLine/removeLine.
 */
class DocumentTransmittalLinePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('documents.transmittals.view');
    }

    public function view(User $user, DocumentTransmittalLine $line): bool
    {
        $transmittal = $line->transmittal;

        return $transmittal !== null
            && $user->can('documents.transmittals.view')
            && $this->withinReadScope($user, $transmittal);
    }

    public function create(User $user): bool
    {
        return $user->can('documents.transmittals.create');
    }

    public function update(User $user, DocumentTransmittalLine $line): bool
    {
        $transmittal = $line->transmittal;

        return $transmittal !== null
            && $user->can('documents.transmittals.update')
            && $this->withinScope($user, $transmittal)
            && $transmittal->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, DocumentTransmittalLine $line): bool
    {
        $transmittal = $line->transmittal;

        return $transmittal !== null
            && $user->can('documents.transmittals.delete')
            && $this->withinScope($user, $transmittal)
            && $transmittal->project?->status !== Project::STATUS_CLOSED;
    }
}
