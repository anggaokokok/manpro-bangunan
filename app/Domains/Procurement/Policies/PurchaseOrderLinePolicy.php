<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\PurchaseOrderLine;

/**
 * Policy baris PO mengikuti header induknya (pola
 * PurchaseRequestLinePolicy terhadap MRQ): tidak ada permission
 * katalog terpisah untuk baris. Baca memakai
 * procurement.purchase-orders.view dengan scope lenient terhadap
 * header; create memakai .create header; update memakai
 * permission header dengan scope strict terhadap header plus
 * proyek header bukan Closed, mengikuti gerbang header. Mutasi
 * baris sesungguhnya hanya lewat
 * PurchaseOrderService::createDraft/updateDraftLines. Delete
 * selalu false: tidak ada permukaan hapus baris terpisah
 * (penggantian baris Draft lewat updateDraftLines header).
 */
class PurchaseOrderLinePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.purchase-orders.view');
    }

    public function view(User $user, PurchaseOrderLine $line): bool
    {
        $purchaseOrder = $line->purchaseOrder;

        return $purchaseOrder !== null
            && $user->can('procurement.purchase-orders.view')
            && $this->withinReadScope($user, $purchaseOrder);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.purchase-orders.create');
    }

    public function update(User $user, PurchaseOrderLine $line): bool
    {
        $purchaseOrder = $line->purchaseOrder;

        return $purchaseOrder !== null
            && $user->can('procurement.purchase-orders.update')
            && $this->withinScope($user, $purchaseOrder)
            && $purchaseOrder->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, PurchaseOrderLine $line): bool
    {
        // Selalu false: baris tidak punya permukaan hapus terpisah
        // (pola PurchaseOrderPolicy).
        return false;
    }
}
