<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\PurchaseRequestLine;

/**
 * Policy baris MRQ mengikuti header induknya (pola
 * DocumentTransmittalLinePolicy terhadap transmittal): tidak ada
 * permission katalog terpisah untuk baris. Baca memakai
 * procurement.purchase-requests.view dengan scope lenient
 * terhadap header; create memakai .create header; update memakai
 * permission header dengan scope strict terhadap header plus
 * proyek header bukan Closed, mengikuti gerbang header. Mutasi
 * baris sesungguhnya hanya lewat
 * PurchaseRequestService::create/updateDraft. Delete selalu
 * false: tidak ada permukaan hapus baris terpisah (penggantian
 * baris Draft lewat updateDraft header).
 */
class PurchaseRequestLinePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.purchase-requests.view');
    }

    public function view(User $user, PurchaseRequestLine $line): bool
    {
        $purchaseRequest = $line->purchaseRequest;

        return $purchaseRequest !== null
            && $user->can('procurement.purchase-requests.view')
            && $this->withinReadScope($user, $purchaseRequest);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.purchase-requests.create');
    }

    public function update(User $user, PurchaseRequestLine $line): bool
    {
        $purchaseRequest = $line->purchaseRequest;

        return $purchaseRequest !== null
            && $user->can('procurement.purchase-requests.update')
            && $this->withinScope($user, $purchaseRequest)
            && $purchaseRequest->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, PurchaseRequestLine $line): bool
    {
        // Selalu false: baris tidak punya permukaan hapus terpisah
        // (pola PurchaseRequestPolicy).
        return false;
    }
}
