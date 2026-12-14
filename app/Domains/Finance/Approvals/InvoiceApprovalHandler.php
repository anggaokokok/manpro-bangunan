<?php

namespace App\Domains\Finance\Approvals;

use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalSubjectHandler;

/**
 * Handler finalisasi approval subjek Invoice (Task 3).
 *
 * Service finalisasi diselesaikan lewat app(...) di dalam setiap
 * method saat finalisasi dipanggil — bukan lewat constructor —
 * agar registrasi instance handler di PlatformServiceProvider::
 * boot tidak menciptakan siklus konstruksi provider -> handler
 * -> service finalisasi (pola RabRevisionApprovalHandler).
 * ApprovalService memanggil handler ini di dalam transaksi
 * keputusan dan runWith scope request dengan aktor yang sudah
 * diotorisasi (self-approval, scope strict, peran/delegasi).
 * onApproved hanya memindahkan invoice ke Approved — transisi
 * ke Paid adalah gerbang berkas §7.3 + alokasi kas terpisah
 * (Task 3/4); onRejected mengembalikan invoice ke Rejected
 * dengan nomor dipertahankan.
 */
class InvoiceApprovalHandler implements ApprovalSubjectHandler
{
    public function onApproved(ApprovalRequest $request, int $actorId): void
    {
        app(InvoiceService::class)->markApprovedByApproval($request, $actorId);
    }

    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void
    {
        app(InvoiceService::class)->markRejectedByApproval($request, $actorId, $reason);
    }
}
