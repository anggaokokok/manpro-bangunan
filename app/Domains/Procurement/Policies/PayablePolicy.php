<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\Payable;

/**
 * Policy hutang: viewAny/view oleh procurement.payables.view
 * dengan scope lenient (withinReadScope). Tidak ada method
 * tulis untuk UI: resource hanya list/view sebagai proyeksi
 * baca atas hutang yang lahir dari transaksi penerimaan/
 * sertifikasi (PayableService), tanpa aksi edit/delete/approve;
 * ability create/update/delete dipertahankan eksplisit-false
 * agar penolakan deterministik (pola StockMovementPolicy).
 * Pelunasan adalah domain keuangan Tahap 7 lewat service-nya
 * sendiri, bukan permukaan resource ini.
 */
class PayablePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.payables.view');
    }

    public function view(User $user, Payable $payable): bool
    {
        return $user->can('procurement.payables.view')
            && $this->withinReadScope($user, $payable);
    }

    public function create(User $user): bool
    {
        // Selalu false: tidak ada permukaan tulis hutang di UI —
        // Payable hanya lahir dari confirm penerimaan dan
        // sertifikasi subkon lewat PayableService.
        return false;
    }

    public function update(User $user, Payable $payable): bool
    {
        // Selalu false: tidak ada jalur ubah hutang di UI pada
        // tahap ini (transisi pembayaran adalah Tahap 7).
        return false;
    }

    public function delete(User $user, Payable $payable): bool
    {
        // Selalu false: tidak ada permukaan hapus hutang
        // (permission delete tidak di-seed).
        return false;
    }
}
