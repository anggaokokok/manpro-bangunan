<?php

namespace App\Domains\Documents\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\User;

/**
 * Gerbang lampiran: viewAny/view/create/update oleh
 * documents.attachments.manage, approve oleh
 * documents.attachments.approve — selalu plus scope company/branch
 * aktor terhadap subjek. Aksi Submit lampiran dan pengajuan
 * persetujuan pada resource memakai gerbang update; keputusan
 * approve/reject tidak lagi lewat gerbang ini dari resource
 * (P-17: hanya ApprovalService dari inbox ApprovalRequestResource,
 * digerbang ApprovalRequestPolicy).
 *
 * Scope mengikuti semantik baris company-wide pada pola T5/T4:
 * aktor platform (company_id null) melihat semua; aktor terikat hanya
 * company-nya; branch_id null pada subjek berarti level company
 * (terlihat seluruh company), selain itu branch harus sama atau aktor
 * tanpa ikatan cabang.
 */
class DocumentAttachmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('documents.attachments.manage');
    }

    public function view(User $user, DocumentAttachment $attachment): bool
    {
        return $user->can('documents.attachments.manage') && $this->withinScope($user, $attachment);
    }

    public function create(User $user): bool
    {
        return $user->can('documents.attachments.manage');
    }

    public function update(User $user, DocumentAttachment $attachment): bool
    {
        // Lampiran milik proyek Closed tidak dapat diubah dari UI
        // generik; lampiran tanpa proyek (project_id null) bukan
        // objek proyek sehingga gerbang ini tidak berlaku.
        return $user->can('documents.attachments.manage')
            && $this->withinScope($user, $attachment)
            && $attachment->project?->status !== Project::STATUS_CLOSED;
    }

    public function approve(User $user, DocumentAttachment $attachment): bool
    {
        return $user->can('documents.attachments.approve') && $this->withinScope($user, $attachment);
    }

    private function withinScope(User $user, DocumentAttachment $attachment): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        if ((int) $attachment->company_id !== (int) $user->company_id) {
            return false;
        }

        if ($user->branch_id === null || $attachment->branch_id === null) {
            return true;
        }

        return (int) $user->branch_id === (int) $attachment->branch_id;
    }
}
