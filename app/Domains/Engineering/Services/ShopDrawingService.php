<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Satu-satunya pintu pengajuan shop drawing per RabItem beserta
 * gate pekerjaan level Tahap 2.
 *
 * Pengajuan HANYA lewat service ini: file disimpan kanonis lewat
 * DocumentAttachmentService::storeFile(), baris dibuat sebagai
 * DocumentAttachment bertipe kanonis `shop_drawing` menempel pada
 * (RabItem::class, item) lewat ::attach() (nomor register memakai
 * kode proyek entitas Project), diajukan lewat ::submit() pemilik
 * lampiran, lalu diajukan ke ApprovalService dengan subject_key
 * `shop_drawing`. Keputusan akhir (approve/reject) tidak pernah
 * dilakukan di sini maupun di resource: hanya ApprovalService yang
 * boleh memanggil transisi final lampiran (P-17), termasuk cek
 * maker != checker di sana — aktor submit karenanya tidak dapat
 * menjadi approver shop drawing-nya sendiri.
 *
 * Seluruh rantai submit dibungkus CompanyContext::runWith(scope
 * item, aktor) — company/branch adalah denormalisasi RabItem dari
 * RabRevision/Project induknya (ruling C-08, pola T7/T8) — sehingga
 * attach() yang membaca company dari konteks, pemeriksaan scope di
 * DocumentAttachmentService::submit(), resolusi rantai, dan baris
 * audit approval selalu ter-scope benar apa pun konteks ambient
 * pemanggil (request panel maupun pemanggilan service langsung).
 *
 * Sesudah storeFile(), langkah attach → submit lampiran →
 * ApprovalService::submit berjalan dalam SATU DB::transaction
 * (Task 8 Tahap 8) yang paling pertama mengunci baris RabItem lalu
 * memeriksa ulang pending shop drawing item di dalam transaksi
 * yang sama — kunci per-subjek ApprovalService per attachment
 * tidak menutup race dua lampiran berbeda untuk item yang sama.
 * Kegagalan apa pun dari blok transaksi itu membersihkan kunci
 * kanonis hasil storeFile() sebelum exception diteruskan, dan
 * rollback transaksi menghapus baris attachment-nya (semantik
 * rollback-row Task 8, ruling P-3: pengajuan ulang sesudah kegagalan
 * membuat file dan attachment baru, bukan melanjutkan baris
 * Submitted yang tertinggal). Konsekuensi yang menyertainya:
 * nomor register yang dialokasikan attach() lewat
 * DocumentNumberService::next() ikut dalam savepoint transaksi
 * luar ini, sehingga rollback mengembalikan nomor itu untuk
 * dipakai ulang percobaan berikutnya — berbeda dari protokol P-12
 * untuk nomor yang dialokasikan mandiri sebelum transaksi pemanggil.
 *
 * Penugasan BARU anti-arsip (ruling Task 4): lookup RabItem pada
 * jalur submit mengecualikan trashed — item terarsip tidak dapat
 * menerima pengajuan shop drawing baru. Gate sebaliknya membaca
 * item apa adanya (termasuk yang kemudian terarsip): arsip tidak
 * mencabut shop drawing Approved yang sudah ada.
 *
 * Shop drawing baru TIDAK otomatis men-supersede yang lama pada
 * tahap ini (keputusan plan): supersede hanya lewat jalur
 * DocumentAttachmentService::supersede() existing yang eksplisit.
 * Pengajuan baru untuk item yang sama memang ditolak selama ada
 * approval Pending berjalan (SHOP_DRAWING_ALREADY_PENDING;
 * fast-fail sebelum file disimpan dan recheck otoritatif di dalam
 * transaksi terkunci — Task 8), tetapi sesudah keputusan
 * (Approved/Rejected) pengajuan berikutnya adalah baris revisi
 * baru yang berdiri sendiri.
 *
 * Satu baris audit per transisi mengikuti service existing:
 * `created` generik saat attach, `submitted` dari
 * DocumentAttachmentService::submit(), dan baris approval dari
 * ApprovalService — service ini tidak menulis audit tambahan dan
 * tidak ada transisi status langsung di luar service pemiliknya.
 *
 * Batas penegakan Tahap 2 (eksplisit): belum ada ProgressEntry,
 * sehingga gateAllowsWork()/assertWorkAllowed() adalah titik
 * penegakan yang tersedia. Penegakan penuh Tahap 5 (periksa saat
 * ProgressEntry diajukan dan diperiksa ulang saat approval
 * opname) dibangun dengan memanggil assertWorkAllowed() yang sama
 * tanpa perubahan signature.
 */
class ShopDrawingService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly ApprovalService $approvalService,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Ajukan shop drawing baru untuk satu item berflag dari revisi
     * Approved: simpan file kanonis, buat lampiran `shop_drawing`,
     * submit lampiran, lalu ajukan approval subject_key
     * `shop_drawing`. Mengembalikan lampiran berstatus Submitted.
     *
     * Urutan pemeriksaan (flag/revisi/scope/pending) selesai
     * SEBELUM file disimpan, sehingga penolakan bisnis tidak
     * pernah meninggalkan file yatim di disk. Sesudah file
     * disimpan, attach → submit → approval berjalan dalam satu
     * transaksi yang mengunci baris RabItem paling pertama lalu
     * memeriksa ulang pending di dalamnya (Task 8); penolakan di
     * titik itu membersihkan file hasil storeFile.
     *
     * @throws AuthorizationException Bila aktor bukan se-company dengan item atau di luar scope cabang strict item
     * @throws DomainException SHOP_DRAWING_NOT_REQUIRED | RAB_REVISION_NOT_APPROVED | SHOP_DRAWING_ALREADY_PENDING
     * @throws ModelNotFoundException Bila item (atau proyeknya) tidak ada atau terarsip
     */
    public function submitForApproval(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $item = $this->findItemForNewSubmission($rabItemId);
        $this->assertActorMaySubmit($actor, $item);

        if (! (bool) $item->requires_shop_drawing) {
            throw new DomainException('SHOP_DRAWING_NOT_REQUIRED');
        }

        // Relasi BelongsTo mengecualikan revisi terarsip: revisi
        // induk yang hilang/terarsip diperlakukan sama dengan
        // revisi belum Approved (fail-closed).
        $revision = $item->rabRevision;

        if ($revision === null || $revision->status !== RabRevision::STATUS_APPROVED) {
            throw new DomainException('RAB_REVISION_NOT_APPROVED');
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($item->project_id);

        // Proyek Closed read-only (Paket D): ditolak sebelum
        // pemeriksaan pending maupun sebelum file disimpan.
        $this->assertProjectNotClosed($project);

        if ($this->hasPendingShopDrawingApproval((int) $item->id)) {
            throw new DomainException('SHOP_DRAWING_ALREADY_PENDING');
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

                // Satu transaksi untuk attach → submit lampiran →
                // approval (Task 8): baris RabItem dikunci paling
                // pertama sehingga submit konkuren kedua untuk item
                // yang sama terserialisasi sampai submit pertama
                // commit, lalu recheck pending di dalam transaksi
                // yang sama melihat request Pending pemenang.
                // Kegagalan apa pun dari blok ini membersihkan kunci
                // kanonis file (rollback menghapus baris attachment
                // yang sempat lahir), sebelum exception diteruskan.
                try {
                    return DB::transaction(function () use ($item, $filePath, $branchId, $actorId, $normalizedIssuer, $project): DocumentAttachment {
                        $lockedItem = $this->lockRabItemForSubmission((int) $item->id);

                        if ($this->hasPendingShopDrawingApproval((int) $lockedItem->id)) {
                            throw new DomainException('SHOP_DRAWING_ALREADY_PENDING');
                        }

                        $attachment = $this->attachmentService->attach(
                            RabItem::class,
                            (int) $lockedItem->id,
                            'shop_drawing',
                            $filePath,
                            $actorId,
                            $normalizedIssuer,
                            (string) $project->code,
                            $branchId,
                            (int) $lockedItem->project_id,
                        );

                        $submitted = $this->attachmentService->submit((int) $attachment->id, $actorId);

                        $this->approvalService->submit(
                            DocumentAttachment::class,
                            (int) $attachment->id,
                            'shop_drawing',
                            $actorId,
                        );

                        return $submitted->fresh() ?? $submitted;
                    });
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }
            },
        );
    }

    /**
     * Gate pekerjaan Tahap 2: item tidak berflag selalu boleh;
     * item berflag hanya bila ada shop drawing berstatus Approved.
     *
     * Sengaja lebih ketat daripada gate foto §5.5: status Submitted
     * TIDAK cukup, karena itu helper ini tidak memakai
     * DocumentAttachmentService::usableForGate() (yang menerima
     * Submitted/Approved). Read-only murni tanpa aktor (pengecualian
     * C-06): otorisasi penegakan ada di pemanggil (Tahap 5).
     */
    public function gateAllowsWork(int $rabItemId): bool
    {
        $item = RabItem::query()->withoutGlobalScopes()->find($rabItemId);

        if ($item === null) {
            return false;
        }

        if (! (bool) $item->requires_shop_drawing) {
            return true;
        }

        return DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', (int) $item->id)
            ->where('type', 'shop_drawing')
            ->where('status', DocumentAttachment::STATUS_APPROVED)
            ->exists();
    }

    /**
     * @throws DomainException SHOP_DRAWING_NOT_APPROVED Bila gateAllowsWork() false
     */
    public function assertWorkAllowed(int $rabItemId): void
    {
        if (! $this->gateAllowsWork($rabItemId)) {
            throw new DomainException('SHOP_DRAWING_NOT_APPROVED');
        }
    }

    /**
     * Aktor submit wajib se-company dengan item (kesamaan
     * company_id persis seperti brief — aktor platform dengan
     * company_id null karenanya bukan pengaju yang sah) DAN di
     * dalam scope strict terhadap item (withinScope: aktor tanpa
     * ikatan cabang lolos, selain itu cabang wajib sama). Pemeriksaan
     * ini berjalan sebelum storeFile(), sehingga penolakan scope
     * tidak pernah membakar file/nomor.
     */
    private function assertActorMaySubmit(User $actor, RabItem $item): void
    {
        if ($actor->company_id === null
            || (int) $actor->company_id !== (int) $item->company_id
            || ! $this->withinScope($actor, $item)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch item RAB.');
        }
    }

    /**
     * Ada ApprovalRequest Pending untuk attachment shop_drawing
     * mana pun milik item ini. Query persis brief: subject_type
     * DocumentAttachment, status Pending, subject_id ∈ id seluruh
     * attachment bertipe shop_drawing pada (RabItem::class, item) —
     * tanpa filter subject_key, karena guard ApprovalService Task 1
     * per attachment juga tidak mempedulikan key.
     */
    private function hasPendingShopDrawingApproval(int $rabItemId): bool
    {
        $attachmentIds = DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $rabItemId)
            ->where('type', 'shop_drawing')
            ->pluck('id');

        if ($attachmentIds->isEmpty()) {
            return false;
        }

        return ApprovalRequest::query()
            ->where('subject_type', DocumentAttachment::class)
            ->whereIn('subject_id', $attachmentIds->all())
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->exists();
    }

    /**
     * Lookup jalur submit BARU: tanpa global scope konteks ambient
     * tetapi mengecualikan trashed — item terarsip tidak dapat
     * menerima pengajuan shop drawing baru (penugasan anti-arsip).
     */
    private function findItemForNewSubmission(int $rabItemId): RabItem
    {
        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($rabItemId);
    }

    /**
     * Kunci baris RabItem untuk transaksi pengajuan shop drawing
     * (Task 8 Tahap 8, pola lockRabItem Tahap 5). Wajib dipanggil di
     * dalam DB::transaction sebagai kunci pertama, sebelum recheck
     * pending per-item. Lookup mengecualikan trashed seperti jalur
     * submit baru.
     */
    private function lockRabItemForSubmission(int $rabItemId): RabItem
    {
        /** @var RabItem */
        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($rabItemId);
    }
}
