<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Satu-satunya pintu penempelan spesifikasi teknis per RabItem
 * lewat attachment berversi existing.
 *
 * Spesifikasi adalah baris bukti baru pada pasangan
 * (RabItem, `technical_specification`) dengan revision_number
 * berikutnya otomatis dari DocumentAttachmentService::attach():
 * menempel TIDAK mengubah isi item (field teks
 * RabItem.specification tidak pernah ditulis di sini), sehingga
 * spesifikasi boleh menempel pada revisi Draft maupun Approved —
 * isi item revisi Approved memang beku bagi mutasi field item
 * (guard RabRevisionService tidak berubah), tetapi menambah
 * attachment bukan mutasi item. Status revisi lain (Submitted
 * sedang dinilai, Rejected/Superseded sudah digantikan) ditolak
 * agar bukti tidak menempel pada revisi yang hash isinya belum
 * final / sudah digantikan.
 *
 * Urutan pemeriksaan jalur tempel baru (semua SEBELUM storeFile,
 * sehingga penolakan tidak meninggalkan file yatim): lookup item
 * anti-arsip -> scope aktor strict -> proyek Closed -> status
 * revisi. Closed sengaja diperiksa SEBELUM status revisi
 * (ruling C-21): proyek Closed selalu ditolak sebagai
 * PROJECT_CLOSED apa pun status revisinya.
 *
 * Scope aktor tempel memakai withinScope strict CheckCompanyBranch
 * apa adanya (platform dengan company_id null lolos) — disengaja
 * berbeda dari ShopDrawingService::assertActorMaySubmit yang
 * menolak platform (ruling C-10); jangan disamakan keduanya.
 * Baca histori lewat specificationsForItem() lenient
 * (withinReadScope): baca lenient, tulis strict, mengikuti pola
 * attachment existing.
 *
 * Service ini TIDAK memanggil submit() maupun ApprovalService
 * dan TIDAK ada approval gate/subject_key baru untuk spesifikasi
 * (§5.3 hanya mengunci RAB/shop/opname/termin/material-kritis):
 * attachment lahir Draft, dan transisi Submitted/Approved/
 * Rejected/Superseded mengikuti lifecycle attachment existing
 * lewat DocumentAttachmentService/ApprovalService subject
 * `document_attachment` (P-17). Seluruh attach() dibungkus
 * CompanyContext::runWith(scope item, aktor) pola
 * ShopDrawingService; bila attach() gagal sesudah storeFile(),
 * kunci kanonis dihapus lalu exception diteruskan (pola Task 2).
 * Service ini tidak menulis audit tambahan: satu baris audit per
 * transisi ditulis service pemilik attachment.
 */
class TechnicalSpecificationService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Tempel spesifikasi teknis baru pada satu RabItem: simpan file
     * kanonis lewat storeFile(), buat attachment Draft revisi
     * berikutnya bertipe `technical_specification`.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict item
     * @throws DomainException PROJECT_CLOSED | RAB_REVISION_NOT_DRAFT_OR_APPROVED
     * @throws ModelNotFoundException Bila item (atau proyeknya) tidak ada atau terarsip
     */
    public function attachSpecification(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $item = $this->findItemForNewSpecification($rabItemId);

        if (! $this->withinScope($actor, $item)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch item RAB.');
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($item->project_id);

        // Closed sebelum status revisi (C-21): proyek Closed selalu
        // ditolak sebagai PROJECT_CLOSED apa pun status revisinya.
        $this->assertProjectNotClosed($project);

        // Relasi BelongsTo mengecualikan revisi terarsip: revisi
        // induk yang hilang/terarsip diperlakukan sama dengan
        // status tak terizinkan (fail-closed).
        $revision = $item->rabRevision;

        if ($revision === null
            || ! in_array($revision->status, [RabRevision::STATUS_DRAFT, RabRevision::STATUS_APPROVED], true)) {
            throw new DomainException('RAB_REVISION_NOT_DRAFT_OR_APPROVED');
        }

        $companyId = (int) $item->company_id;
        $branchId = $item->branch_id !== null ? (int) $item->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedIssuer = $issuer !== null && trim($issuer) !== '' ? trim($issuer) : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($item, $file, $companyId, $branchId, $actorId, $normalizedIssuer, $project): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, $companyId);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan,
                // agar tidak ada objek yatim (pola Task 2).
                try {
                    return $this->attachmentService->attach(
                        RabItem::class,
                        (int) $item->id,
                        'technical_specification',
                        $filePath,
                        $actorId,
                        $normalizedIssuer,
                        (string) $project->code,
                        $branchId,
                        (int) $item->project_id,
                    );
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }
            },
        );
    }

    /**
     * Ganti spesifikasi yang sudah Submitted/Approved dengan
     * attachment baru: buat attachment baru lewat jalur
     * attachSpecification() yang sama, lalu supersede() existing —
     * lama menjadi Superseded, baru terhubung via supersedes_id.
     *
     * Type/attachable dan status lama diperiksa SEBELUM file baru
     * disimpan (kode exception mengikuti supersede() existing),
     * sehingga replace atas lampiran tak layak tidak meninggalkan
     * attachment/file baru yatim.
     *
     * @throws DomainException ATTACHMENT_MISMATCH | ATTACHMENT_NOT_SUPERSEDABLE | PROJECT_CLOSED | RAB_REVISION_NOT_DRAFT_OR_APPROVED
     * @throws AuthorizationException Bila aktor di luar scope strict item/lampiran
     * @throws ModelNotFoundException Bila attachment lama atau itemnya tidak ada/terarsip
     */
    public function replaceSpecification(int $oldAttachmentId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        /** @var DocumentAttachment $old */
        $old = DocumentAttachment::query()->withoutGlobalScopes()->findOrFail($oldAttachmentId);

        if ($old->type !== 'technical_specification' || $old->attachable_type !== RabItem::class) {
            throw new DomainException('ATTACHMENT_MISMATCH');
        }

        if (! in_array($old->status, [DocumentAttachment::STATUS_SUBMITTED, DocumentAttachment::STATUS_APPROVED], true)) {
            throw new DomainException('ATTACHMENT_NOT_SUPERSEDABLE');
        }

        $new = $this->attachSpecification((int) $old->attachable_id, $file, $actor, $issuer);

        $actorId = (int) $actor->getAuthIdentifier();
        $oldBranchId = $old->branch_id !== null ? (int) $old->branch_id : null;

        // supersede() memeriksa ulang scope aktor konteks terhadap
        // lampiran lama/baru: bungkus dengan scope lampiran lama
        // dan aktor yang sama seperti jalur attach() di atas.
        return $this->companyContext->runWith(
            (int) $old->company_id,
            $oldBranchId,
            $actorId,
            fn (): DocumentAttachment => $this->attachmentService->supersede($oldAttachmentId, (int) $new->id, $actorId),
        );
    }

    /**
     * Histori spesifikasi satu item terurut revision_number
     * menurun, termasuk yang Superseded. Baca lenient: aktor wajib
     * withinReadScope terhadap item. Lookup baca menyertakan item
     * terarsip (arsip tidak menghapus histori bukti yang sudah ada);
     * pengecualian trashed hanya untuk jalur tempel baru.
     *
     * @return Collection<int, DocumentAttachment>
     *
     * @throws AuthorizationException Bila aktor di luar scope baca item
     * @throws ModelNotFoundException Bila item tidak ada
     */
    public function specificationsForItem(int $rabItemId, User $actor): Collection
    {
        $item = RabItem::query()->withoutGlobalScopes()->findOrFail($rabItemId);

        if (! $this->withinReadScope($actor, $item)) {
            throw new AuthorizationException('Aktor berada di luar scope baca item RAB.');
        }

        return $item->technicalSpecifications()->get();
    }

    /**
     * Lookup jalur tempel BARU: tanpa global scope konteks ambient
     * tetapi mengecualikan trashed — item terarsip tidak dapat
     * menerima spesifikasi baru (penugasan anti-arsip, pola
     * ShopDrawingService::findItemForNewSubmission).
     */
    private function findItemForNewSpecification(int $rabItemId): RabItem
    {
        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($rabItemId);
    }
}
