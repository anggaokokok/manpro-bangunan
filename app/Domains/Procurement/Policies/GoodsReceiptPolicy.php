<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\GoodsReceipt;

/**
 * Policy header penerimaan barang: viewAny/view oleh
 * procurement.goods-receipts.view dengan scope lenient
 * (withinReadScope), create oleh .create, dan update oleh
 * .update dengan scope strict (withinScope) plus proyek bukan
 * Closed. Gerbang update juga menaungi aksi attach surat jalan
 * dan confirm dari resource. Tidak ada permission delete: arsip
 * dokumen tidak punya permukaan hapus penerimaan, sehingga
 * ability delete selalu false.
 */
class GoodsReceiptPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.goods-receipts.view');
    }

    public function view(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $user->can('procurement.goods-receipts.view')
            && $this->withinReadScope($user, $goodsReceipt);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.goods-receipts.create');
    }

    public function update(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $user->can('procurement.goods-receipts.update')
            && $this->withinScope($user, $goodsReceipt)
            && $goodsReceipt->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, GoodsReceipt $goodsReceipt): bool
    {
        // Selalu false: tidak ada permukaan delete untuk penerimaan
        // (permission delete tidak di-seed) — ability ini
        // dipertahankan eksplisit-false agar penolakan deterministik
        // (pola PurchaseOrderPolicy).
        return false;
    }
}
