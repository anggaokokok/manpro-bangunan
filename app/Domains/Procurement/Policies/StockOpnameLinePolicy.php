<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\StockOpnameLine;

/**
 * Policy baris opname mengikuti header induknya (pola
 * GoodsReceiptLinePolicy terhadap penerimaan): tidak ada
 * permission katalog terpisah untuk baris. Baca memakai
 * procurement.stock-opnames.view dengan scope lenient terhadap
 * header; create memakai .create header; update memakai
 * permission header dengan scope strict terhadap header plus
 * proyek header bukan Closed, mengikuti gerbang header. Mutasi
 * baris sesungguhnya hanya lewat
 * StockOpnameService::createDraft/replaceLines. Delete selalu
 * false: tidak ada permukaan hapus baris terpisah (penggantian
 * baris Draft lewat replaceLines header).
 */
class StockOpnameLinePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.stock-opnames.view');
    }

    public function view(User $user, StockOpnameLine $line): bool
    {
        $stockOpname = $line->stockOpname;

        return $stockOpname !== null
            && $user->can('procurement.stock-opnames.view')
            && $this->withinReadScope($user, $stockOpname);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.stock-opnames.create');
    }

    public function update(User $user, StockOpnameLine $line): bool
    {
        $stockOpname = $line->stockOpname;

        return $stockOpname !== null
            && $user->can('procurement.stock-opnames.update')
            && $this->withinScope($user, $stockOpname)
            && $stockOpname->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, StockOpnameLine $line): bool
    {
        // Selalu false: baris tidak punya permukaan hapus terpisah
        // (pola StockOpnamePolicy).
        return false;
    }
}
