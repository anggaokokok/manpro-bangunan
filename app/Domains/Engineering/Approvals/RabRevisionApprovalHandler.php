<?php

namespace App\Domains\Engineering\Approvals;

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
 */
class RabRevisionApprovalHandler implements ApprovalSubjectHandler
{
    public function onApproved(ApprovalRequest $request, int $actorId): void
    {
        app(RabRevisionService::class)->markApprovedByApproval($request, $actorId);
    }

    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void
    {
        app(RabRevisionService::class)->markRejectedByApproval($request, $actorId, $reason);
    }
}
