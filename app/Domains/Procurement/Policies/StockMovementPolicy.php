<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\StockMovement;

/**
 * Policy ledger stok: viewAny/view oleh
 * procurement.stock-movements.view dengan scope lenient
 * (withinReadScope), create oleh .create (gerbang halaman
 * create keluar manual; penegakan sesungguhnya ada di
 * StockService). Ledger append-only: tidak ada permukaan
 * update/delete sama sekali, sehingga ability update dan
 * delete selalu false (ditentukan eksplisit agar penolakan
 * deterministik, pola PurchaseOrderPolicy::delete).
 */
class StockMovementPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.stock-movements.view');
    }

    public function view(User $user, StockMovement $stockMovement): bool
    {
        return $user->can('procurement.stock-movements.view')
            && $this->withinReadScope($user, $stockMovement);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.stock-movements.create');
    }

    public function update(User $user, StockMovement $stockMovement): bool
    {
        // Selalu false: ledger append-only tidak punya jalur ubah.
        return false;
    }

    public function delete(User $user, StockMovement $stockMovement): bool
    {
        // Selalu false: ledger append-only tidak punya jalur hapus.
        return false;
    }
}
