<?php

namespace App\Domains\Engineering\Approvals;

use App\Domains\Contract\Services\ContractAmendmentService;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalSubjectHandler;

/**
 * Handler finalisasi approval subjek RabRevision (Task 6).
 *
 * Service domain diselesaikan lewat app(...) di dalam setiap method
 * saat finalisasi dipanggil — bukan lewat constructor — agar
 * registrasi instance handler di PlatformServiceProvider::boot
 * tidak menciptakan siklus konstruksi provider -> handler ->
 * RabRevisionService -> ApprovalService -> registry handler.
 * ApprovalService memanggil handler ini di dalam runWith scope
 * request dengan aktor yang sudah diotorisasi (self-approval,
 * scope strict, peran/delegasi).
 *
 * Task 12: sesudah finalisasi revisi sukses, hasil approval
 * dimirror ke amendment VO yang tertaut pada revisi ini (bila ada)
 * lewat ContractAmendmentService::mirrorRevisionOutcome — juga
 * diselesaikan lazy via app(...) di dalam method (ruling C-04).
 * Revisi RAB biasa tanpa amendment terkait: mirror no-op.
 */
class RabRevisionApprovalHandler implements ApprovalSubjectHandler
{
    public function onApproved(ApprovalRequest $request, int $actorId): void
    {
        app(RabRevisionService::class)->markApprovedByApproval($request, $actorId);
        app(ContractAmendmentService::class)->mirrorRevisionOutcome((int) $request->subject_id, true, $actorId);
    }

    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void
    {
        app(RabRevisionService::class)->markRejectedByApproval($request, $actorId, $reason);
        app(ContractAmendmentService::class)->mirrorRevisionOutcome((int) $request->subject_id, false, $actorId);
    }
}
