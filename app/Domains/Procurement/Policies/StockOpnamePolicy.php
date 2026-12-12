<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\StockOpname;

/**
 * Policy header opname gudang: viewAny/view oleh
 * procurement.stock-opnames.view dengan scope lenient
 * (withinReadScope), create oleh .create, dan update oleh
 * .update dengan scope strict (withinScope) plus proyek bukan
 * Closed. Gerbang update juga menaungi aksi finalize dari
 * resource (finalize-visibility). Tidak ada permission delete:
 * arsip dokumen tidak punya permukaan hapus opname, sehingga
 * ability delete selalu false.
 */
class StockOpnamePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.stock-opnames.view');
    }

    public function view(User $user, StockOpname $stockOpname): bool
    {
        return $user->can('procurement.stock-opnames.view')
            && $this->withinReadScope($user, $stockOpname);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.stock-opnames.create');
    }

    public function update(User $user, StockOpname $stockOpname): bool
    {
        return $user->can('procurement.stock-opnames.update')
            && $this->withinScope($user, $stockOpname)
            && $stockOpname->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, StockOpname $stockOpname): bool
    {
        // Selalu false: tidak ada permukaan delete untuk opname
        // (permission delete tidak di-seed) — ability ini
        // dipertahankan eksplisit-false agar penolakan deterministik
        // (pola GoodsReceiptPolicy).
        return false;
    }
}
