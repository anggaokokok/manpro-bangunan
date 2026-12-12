<?php

namespace App\Domains\Procurement\Approvals;

use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalSubjectHandler;
use App\Domains\Procurement\Services\MaterialApprovalService;

/**
 * Handler finalisasi approval subjek MaterialApproval dengan
 * subject_key `material_approval`.
 *
 * Service domain diselesaikan lewat app(...) di dalam setiap method
 * saat finalisasi dipanggil — bukan lewat constructor — agar
 * registrasi instance handler di PlatformServiceProvider::boot
 * tidak menciptakan siklus konstruksi provider -> handler ->
 * MaterialApprovalService -> ApprovalService -> registry handler
 * (pola RabRevisionApprovalHandler).
 * ApprovalService memanggil handler ini di dalam runWith scope
 * request dengan aktor yang sudah diotorisasi (self-approval,
 * scope strict, peran/delegasi) — otorisasi keputusan TIDAK
 * dipanggil langsung dari service ini.
 */
class MaterialApprovalApprovalHandler implements ApprovalSubjectHandler
{
    public function onApproved(ApprovalRequest $request, int $actorId): void
    {
        app(MaterialApprovalService::class)->markApprovedByApproval($request, $actorId);
    }

    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void
    {
        app(MaterialApprovalService::class)->markRejectedByApproval($request, $actorId, $reason);
    }
}
