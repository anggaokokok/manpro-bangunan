<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\GoodsReceiptLine;

/**
 * Policy baris penerimaan mengikuti header induknya (pola
 * PurchaseOrderLinePolicy terhadap PO): tidak ada permission
 * katalog terpisah untuk baris. Baca memakai
 * procurement.goods-receipts.view dengan scope lenient terhadap
 * header; create memakai .create header; update memakai
 * permission header dengan scope strict terhadap header plus
 * proyek header bukan Closed, mengikuti gerbang header. Mutasi
 * baris sesungguhnya hanya lewat
 * GoodsReceiptService::createDraft/replaceLines. Delete selalu
 * false: tidak ada permukaan hapus baris terpisah (penggantian
 * baris Draft lewat replaceLines header).
 */
class GoodsReceiptLinePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.goods-receipts.view');
    }

    public function view(User $user, GoodsReceiptLine $line): bool
    {
        $goodsReceipt = $line->goodsReceipt;

        return $goodsReceipt !== null
            && $user->can('procurement.goods-receipts.view')
            && $this->withinReadScope($user, $goodsReceipt);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.goods-receipts.create');
    }

    public function update(User $user, GoodsReceiptLine $line): bool
    {
        $goodsReceipt = $line->goodsReceipt;

        return $goodsReceipt !== null
            && $user->can('procurement.goods-receipts.update')
            && $this->withinScope($user, $goodsReceipt)
            && $goodsReceipt->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, GoodsReceiptLine $line): bool
    {
        // Selalu false: baris tidak punya permukaan hapus terpisah
        // (pola GoodsReceiptPolicy).
        return false;
    }
}
