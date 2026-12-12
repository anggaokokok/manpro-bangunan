<?php

namespace App\Domains\Platform\Approvals\Services;

use App\Domains\Platform\Approvals\Models\ApprovalRequest;

/**
 * Handler finalisasi subjek approval non-attachment (Task 1 Tahap 2).
 *
 * Didaftarkan pemilik subjek ke ApprovalSubjectHandlerRegistry;
 * ApprovalService memanggil handler ini — bukan service domain
 * pemilik subjek secara langsung — saat request mencapai keputusan
 * final. Dipanggil di dalam runWith scope request dengan aktor
 * yang sudah diotorisasi di approve/reject.
 */
interface ApprovalSubjectHandler
{
    public function onApproved(ApprovalRequest $request, int $actorId): void;

    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void;
}
