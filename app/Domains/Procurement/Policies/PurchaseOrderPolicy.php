<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\PurchaseOrder;

/**
 * Policy header PO: viewAny/view oleh
 * procurement.purchase-orders.view dengan scope lenient
 * (withinReadScope), create oleh .create, dan update oleh
 * .update dengan scope strict (withinScope) plus proyek bukan
 * Closed. Digunakan juga sebagai gerbang edit Draft dan —
 * mulai Task 4 — aksi issue/cancel. Tidak ada permission
 * delete: arsip dokumen memakai cancel (pola amendment),
 * sehingga ability delete selalu false.
 */
class PurchaseOrderPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.purchase-orders.view');
    }

    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('procurement.purchase-orders.view')
            && $this->withinReadScope($user, $purchaseOrder);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.purchase-orders.create');
    }

    public function update(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('procurement.purchase-orders.update')
            && $this->withinScope($user, $purchaseOrder)
            && $purchaseOrder->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        // Selalu false: tidak ada permukaan delete untuk PO
        // (arsip dokumen memakai cancel; permission delete tidak
        // di-seed) — ability ini dipertahankan eksplisit-false
        // agar penolakan deterministik (pola PurchaseRequestPolicy).
        return false;
    }
}
