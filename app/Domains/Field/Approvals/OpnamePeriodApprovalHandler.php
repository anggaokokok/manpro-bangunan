<?php

namespace App\Domains\Field\Approvals;

use App\Domains\Field\Services\OpnamePeriodApprovalService;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalSubjectHandler;

/**
 * Handler finalisasi approval subjek OpnamePeriod (Task 5).
 *
 * Service finalisasi diselesaikan lewat app(...) di dalam setiap
 * method saat finalisasi dipanggil — bukan lewat constructor —
 * agar registrasi instance handler di PlatformServiceProvider::
 * boot tidak menciptakan siklus konstruksi provider -> handler
 * -> service finalisasi (pola RabRevisionApprovalHandler).
 * ApprovalService memanggil handler ini di dalam transaksi
 * keputusan dan runWith scope request dengan aktor yang sudah
 * diotorisasi (self-approval, scope strict, peran/delegasi).
 */
class OpnamePeriodApprovalHandler implements ApprovalSubjectHandler
{
    public function onApproved(ApprovalRequest $request, int $actorId): void
    {
        app(OpnamePeriodApprovalService::class)->markApprovedByApproval($request, $actorId);
    }

    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void
    {
        app(OpnamePeriodApprovalService::class)->markRejectedByApproval($request, $actorId, $reason);
    }
}
