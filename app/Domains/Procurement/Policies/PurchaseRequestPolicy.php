<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\PurchaseRequest;

/**
 * Policy header MRQ: baca digerbang
 * procurement.purchase-requests.view dengan scope lenient
 * (withinReadScope), create digerbang .create, dan update
 * digerbang .update dengan scope strict (withinScope) plus
 * proyek bukan Closed. Digunakan juga sebagai gerbang
 * visibilitas aksi submit/cancel/update baris (lifecycle tetap
 * hanya lewat PurchaseRequestService). Tidak ada permission
 * delete: arsip dokumen memakai cancel (pola amendment),
 * sehingga ability delete selalu false.
 */
class PurchaseRequestPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.purchase-requests.view');
    }

    public function view(User $user, PurchaseRequest $purchaseRequest): bool
    {
        return $user->can('procurement.purchase-requests.view')
            && $this->withinReadScope($user, $purchaseRequest);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.purchase-requests.create');
    }

    public function update(User $user, PurchaseRequest $purchaseRequest): bool
    {
        return $user->can('procurement.purchase-requests.update')
            && $this->withinScope($user, $purchaseRequest)
            && $purchaseRequest->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, PurchaseRequest $purchaseRequest): bool
    {
        // Selalu false: tidak ada permukaan delete untuk MRQ
        // (arsip dokumen memakai cancel; permission delete tidak
        // di-seed) — ability ini dipertahankan eksplisit-false
        // agar penolakan deterministik (pola ContractAmendmentPolicy).
        return false;
    }
}
