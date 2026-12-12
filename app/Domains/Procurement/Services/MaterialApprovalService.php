<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat submittal material dan transisi lifecycle-nya:
 * Draft -> Submitted -> Approved|Rejected (Rejected dapat diajukan
 * ulang). Keputusan approve/reject TIDAK pernah dilakukan di sini:
 * hanya ApprovalService (maker != checker, scope strict keputusan,
 * peran/delegasi) yang memanggil markApprovedByApproval() /
 * markRejectedByApproval() lewat MaterialApprovalApprovalHandler.
 *
 * Sertifikat adalah DocumentAttachment bertipe existing
 * `material_certificate` yang menempel pada (MaterialApproval::class,
 * id) lewat jalur kanonis tunggal DocumentAttachmentService
 * (storeFile -> attach -> submit lampiran, pola
 * ShopDrawingService::submitForApproval): seluruh pemeriksaan bisnis
 * (scope strict, proyek tidak Closed, status attachable) selesai
 * SEBELUM file disimpan, dan kegagalan attach() sesudah kunci
 * kanonis lahir membersihkan kunci itu sebelum exception diteruskan
 * — tidak ada jalur upload kedua. Submittal wajib Draft atau
 * Rejected untuk menerima sertifikat baru
 * (`MATERIAL_APPROVAL_NOT_ATTACHABLE`).
 *
 * submitForApproval mengikuti pola RabRevisionService: hanya dari
 * Draft/Rejected, wajib ada sertifikat yang memenuhi gate
 * DocumentAttachmentService::usableForGate() (Submitted/Approved),
 * lalu dalam satu transaksi status ditulis Submitted (tepat satu
 * baris audit manual `submitted`, observer generik ditekan) dan
 * ApprovalService::submit(..., 'material_approval', ...) diajukan —
 * kegagalan guard APPROVAL_ALREADY_PENDING membatalkan status+audit.
 * ApprovalService menegakkan satu baris audit approval-nya sendiri;
 * service ini tidak menduplikasinya.
 *
 * Penugasan BARU anti-arsip (pola lookup PurchaseRequestService
 * Task 1): create hanya untuk material usable (ditemukan tanpa
 * trashed, aktif, se-scope proyek), RabItem tanpa trashed se-proyek,
 * dan baris MRQ dari MRQ berstatus Submitted se-proyek sematerial.
 * Proyek Closed menolak create/attach/submit
 * (AssertsProjectNotClosed) sebelum tulis/storeFile/pengajuan.
 * Flag `is_critical` material tidak diperiksa pada pembuatan
 * submittal: submittal untuk material non-kritis boleh dibuat;
 * gate PO-lah yang hanya menuntutnya untuk material kritis
 * (Task 4, assertApprovedFor di bawah).
 *
 * Scope: semua method mutasi memeriksa aktor withinScope strict
 * terhadap proyek/submittal (pelanggaran -> AuthorizationException);
 * existsApprovedFor/assertApprovedFor adalah pembacaan gate tanpa
 * aktor (otorisasi penegakan ada di pemanggil, gate PO Task 4).
 */
class MaterialApprovalService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly ApprovalService $approvalService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat submittal Draft: proyek tidak Closed, material usable
     * se-scope proyek, RabItem opsional se-proyek tanpa trashed,
     * baris MRQ opsional dari MRQ Submitted se-proyek sematerial.
     *
     * @param  array<string, mixed>  $data  project_id, material_id, rab_item_id?, purchase_request_line_id?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | MATERIAL_APPROVAL_MATERIAL_MISMATCH
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila project_id wajib tidak valid
     */
    public function create(array $data, User $actor): MaterialApproval
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);

        $material = $this->resolveUsableMaterial($data['material_id'] ?? null, $project);
        $rabItemId = $this->resolveRabItemId($data['rab_item_id'] ?? null, $project);
        $purchaseRequestLineId = $this->resolvePurchaseRequestLineId(
            $data['purchase_request_line_id'] ?? null,
            $project,
            (int) $material->id,
        );

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): MaterialApproval => MaterialApproval::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'project_id' => (int) $project->id,
                'material_id' => (int) $material->id,
                'rab_item_id' => $rabItemId,
                'purchase_request_line_id' => $purchaseRequestLineId,
                'status' => MaterialApproval::STATUS_DRAFT,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => null,
                'notes' => $this->normalizeNullableText($data['notes'] ?? null),
            ]),
        );
    }

    /**
     * Tempelkan sertifikat baru (`material_certificate`) pada
     * submittal Draft/Rejected: storeFile kanonis -> attach (nomor
     * register memakai kode proyek) -> submit lampiran, seluruhnya
     * dalam runWith(scope submittal, aktor). Mengembalikan lampiran
     * berstatus Submitted.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict submittal
     * @throws DomainException PROJECT_CLOSED | MATERIAL_APPROVAL_NOT_ATTACHABLE
     * @throws ModelNotFoundException Bila submittal tidak ada/terarsip
     */
    public function attachCertificate(int $materialApprovalId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $materialApproval = $this->findMaterialApproval($materialApprovalId);
        $this->assertWithinStrictScope($actor, $materialApproval);
        $project = $this->findProject((int) $materialApproval->project_id);
        $this->assertProjectNotClosed($project);

        if (! in_array($materialApproval->status, [MaterialApproval::STATUS_DRAFT, MaterialApproval::STATUS_REJECTED], true)) {
            throw new DomainException('MATERIAL_APPROVAL_NOT_ATTACHABLE');
        }

        $companyId = (int) $materialApproval->company_id;
        $branchId = $materialApproval->branch_id !== null ? (int) $materialApproval->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedIssuer = $issuer !== null && trim($issuer) !== '' ? trim($issuer) : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($materialApproval, $file, $actorId, $normalizedIssuer, $project, $branchId): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, (int) $materialApproval->company_id);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan,
                // agar tidak ada objek yatim (pola ShopDrawingService).
                // Kegagalan sesudah attach() sukses (submit lampiran)
                // tidak masuk cakupan ini: baris lampiran yang lahir
                // dari attach() masih Draft sampai submit sukses,
                // jadi ia dipertahankan sebagai Draft dan belum
                // memenuhi gate sertifikat sampai submit sukses.
                try {
                    $attachment = $this->attachmentService->attach(
                        MaterialApproval::class,
                        (int) $materialApproval->id,
                        'material_certificate',
                        $filePath,
                        $actorId,
                        $normalizedIssuer,
                        (string) $project->code,
                        $branchId,
                        (int) $materialApproval->project_id,
                    );
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }

                $submitted = $this->attachmentService->submit((int) $attachment->id, $actorId);

                return $submitted->fresh() ?? $submitted;
            },
        );
    }

    /**
     * Ajukan submittal Draft/Rejected ke ApprovalService: wajib ada
     * sertifikat memenuhi gate, lalu satu transaksi menulis status
     * Submitted (audit manual `submitted`) + ApprovalService::submit
     * subject_key `material_approval`.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict submittal
     * @throws DomainException PROJECT_CLOSED | MATERIAL_APPROVAL_NOT_SUBMITTABLE | MATERIAL_CERTIFICATE_REQUIRED | APPROVAL_ALREADY_PENDING | APPROVAL_CHAIN_NOT_CONFIGURED
     * @throws ModelNotFoundException Bila submittal tidak ada/terarsip
     */
    public function submitForApproval(int $materialApprovalId, User $actor): ApprovalRequest
    {
        $materialApproval = $this->findMaterialApproval($materialApprovalId);
        $this->assertWithinStrictScope($actor, $materialApproval);
        $this->assertProjectNotClosed($this->findProject((int) $materialApproval->project_id));

        if (! in_array($materialApproval->status, [MaterialApproval::STATUS_DRAFT, MaterialApproval::STATUS_REJECTED], true)) {
            throw new DomainException('MATERIAL_APPROVAL_NOT_SUBMITTABLE');
        }

        $this->assertCertificateSatisfiesGate($materialApprovalId);

        $companyId = (int) $materialApproval->company_id;
        $branchId = $materialApproval->branch_id !== null ? (int) $materialApproval->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($materialApprovalId, $actor, $actorId): ApprovalRequest {
                return DB::transaction(function () use ($materialApprovalId, $actor, $actorId): ApprovalRequest {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockMaterialApproval($materialApprovalId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));

                    if (! in_array($locked->status, [MaterialApproval::STATUS_DRAFT, MaterialApproval::STATUS_REJECTED], true)) {
                        throw new DomainException('MATERIAL_APPROVAL_NOT_SUBMITTABLE');
                    }

                    $this->assertCertificateSatisfiesGate($materialApprovalId);

                    $beforeStatus = (string) $locked->status;
                    $locked->status = MaterialApproval::STATUS_SUBMITTED;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'submitted', ['status' => $beforeStatus], [
                        'status' => MaterialApproval::STATUS_SUBMITTED,
                    ], $actorId);

                    return $this->approvalService->submit(MaterialApproval::class, $materialApprovalId, 'material_approval', $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi approval (hanya handler): submittal Submitted ->
     * Approved (+approved_by/+approved_at, rejection_reason
     * dikosongkan), tepat satu baris audit manual `approved`.
     * Dipanggil ApprovalService yang sudah mengotorisasi aktor di
     * applySubjectApproval; service ini tidak memeriksa ulang
     * maker/checker maupun peran.
     *
     * @throws DomainException MATERIAL_APPROVAL_NOT_SUBMITTED Bila status bukan Submitted
     */
    public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void
    {
        $materialApproval = $this->findMaterialApproval((int) $request->subject_id);

        $this->companyContext->runWith(
            (int) $materialApproval->company_id,
            $materialApproval->branch_id !== null ? (int) $materialApproval->branch_id : null,
            $actorId,
            function () use ($request, $actorId): void {
                DB::transaction(function () use ($request, $actorId): void {
                    $locked = $this->lockMaterialApproval((int) $request->subject_id);
                    $this->assertSubmitted($locked);

                    $approvedAt = now();
                    $locked->status = MaterialApproval::STATUS_APPROVED;
                    $locked->approved_by = $actorId;
                    $locked->approved_at = $approvedAt;
                    $locked->rejection_reason = null;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'approved', [
                        'status' => MaterialApproval::STATUS_SUBMITTED,
                    ], [
                        'status' => MaterialApproval::STATUS_APPROVED,
                        'approved_by' => $actorId,
                        'approved_at' => $approvedAt->format('Y-m-d H:i:s'),
                    ], $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi penolakan (hanya handler): submittal Submitted ->
     * Rejected (+rejection_reason), tepat satu baris audit manual
     * `rejected`. Submittal Rejected dapat menerima sertifikat baru
     * dan diajukan ulang lewat submitForApproval.
     *
     * @throws DomainException MATERIAL_APPROVAL_NOT_SUBMITTED Bila status bukan Submitted
     * @throws ValidationException Bila alasan kosong
     */
    public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void
    {
        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $materialApproval = $this->findMaterialApproval((int) $request->subject_id);

        $this->companyContext->runWith(
            (int) $materialApproval->company_id,
            $materialApproval->branch_id !== null ? (int) $materialApproval->branch_id : null,
            $actorId,
            function () use ($request, $actorId, $trimmedReason): void {
                DB::transaction(function () use ($request, $actorId, $trimmedReason): void {
                    $locked = $this->lockMaterialApproval((int) $request->subject_id);
                    $this->assertSubmitted($locked);

                    $locked->status = MaterialApproval::STATUS_REJECTED;
                    $locked->rejection_reason = $trimmedReason;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'rejected', [
                        'status' => MaterialApproval::STATUS_SUBMITTED,
                    ], [
                        'status' => MaterialApproval::STATUS_REJECTED,
                        'rejection_reason' => $trimmedReason,
                    ], $actorId);
                });
            },
        );
    }

    /**
     * Gate Task 4: benar hanya bila ada submittal Approved dengan
     * material_id dan project_id sama persis, dengan spesifisitas
     * asimetris per parameter — parameter rab/baris null menuntut
     * submittal berkolom null yang sama; parameter terisi menerima
     * submittal null (umum) atau sama persis. Submittal umum karenanya
     * menaungi panggilan spesifik; submittal spesifik tidak menaungi
     * panggilan lain. Read-only tanpa aktor: query melewati global
     * scope konteks ambient agar keputusan gate tidak bergantung
     * pada CompanyContext pemanggil.
     */
    public function existsApprovedFor(int $materialId, int $projectId, ?int $rabItemId, ?int $purchaseRequestLineId): bool
    {
        $query = MaterialApproval::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('material_id', $materialId)
            ->where('project_id', $projectId)
            ->where('status', MaterialApproval::STATUS_APPROVED);

        if ($rabItemId === null) {
            $query->whereNull('rab_item_id');
        } else {
            $query->where(static function ($query) use ($rabItemId): void {
                $query->whereNull('rab_item_id')
                    ->orWhere('rab_item_id', $rabItemId);
            });
        }

        if ($purchaseRequestLineId === null) {
            $query->whereNull('purchase_request_line_id');
        } else {
            $query->where(static function ($query) use ($purchaseRequestLineId): void {
                $query->whereNull('purchase_request_line_id')
                    ->orWhere('purchase_request_line_id', $purchaseRequestLineId);
            });
        }

        return $query->exists();
    }

    /**
     * @throws DomainException MATERIAL_APPROVAL_REQUIRED Bila existsApprovedFor() false
     */
    public function assertApprovedFor(int $materialId, int $projectId, ?int $rabItemId, ?int $purchaseRequestLineId): void
    {
        if (! $this->existsApprovedFor($materialId, $projectId, $rabItemId, $purchaseRequestLineId)) {
            throw new DomainException('MATERIAL_APPROVAL_REQUIRED');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveProjectForCreate(array $data, User $actor): Project
    {
        if (! array_key_exists('project_id', $data) || $data['project_id'] === null || $data['project_id'] === '') {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib diisi.'],
            ]);
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Material usable untuk submittal baru (pola lookup
     * PurchaseRequestService Task 1): ditemukan tanpa trashed,
     * aktif, se-company dengan proyek, dan cabangnya kompatibel
     * strict terhadap branch_id proyek (bila proyek terikat cabang,
     * material wajib cabang yang sama).
     *
     * @throws DomainException MATERIAL_NOT_USABLE
     */
    private function resolveUsableMaterial(mixed $value, Project $project): Material
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak material terarsip.
        $material = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($material === null
            || ! $material->is_active
            || (int) $material->company_id !== (int) $project->company_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        $materialBranchId = $material->branch_id !== null ? (int) $material->branch_id : null;

        if ($project->branch_id !== null && $materialBranchId !== (int) $project->branch_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        return $material;
    }

    /**
     * RabItem rujukan opsional: bila terisi wajib ditemukan tanpa
     * trashed, se-proyek dengan proyek submittal, dan se-company.
     * Status revisi induk tidak diperiksa.
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     */
    private function resolveRabItemId(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('RAB_ITEM_NOT_USABLE');
        }

        $rabItem = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($rabItem === null
            || (int) $rabItem->project_id !== (int) $project->id
            || (int) $rabItem->company_id !== (int) $project->company_id) {
            throw new DomainException('RAB_ITEM_NOT_USABLE');
        }

        return (int) $rabItem->id;
    }

    /**
     * Baris MRQ rujukan opsional: bila terisi wajib menunjuk baris
     * tanpa trashed dari MRQ berstatus Submitted (bukan
     * Draft/Cancelled), se-proyek dengan proyek submittal, dan
     * sematerial dengan material submittal; setiap penyimpangan
     * adalah MATERIAL_APPROVAL_MATERIAL_MISMATCH (fail-closed).
     *
     * @throws DomainException MATERIAL_APPROVAL_MATERIAL_MISMATCH
     */
    private function resolvePurchaseRequestLineId(mixed $value, Project $project, int $materialId): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MATERIAL_APPROVAL_MATERIAL_MISMATCH');
        }

        $line = PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($line === null || (int) $line->material_id !== $materialId) {
            throw new DomainException('MATERIAL_APPROVAL_MATERIAL_MISMATCH');
        }

        // Relasi BelongsTo mengecualikan header terarsip: header yang
        // hilang/terarsip diperlakukan sama dengan bukan Submitted.
        $purchaseRequest = $line->purchaseRequest;

        if ($purchaseRequest === null
            || ! $purchaseRequest instanceof PurchaseRequest
            || $purchaseRequest->status !== PurchaseRequest::STATUS_SUBMITTED
            || (int) $purchaseRequest->project_id !== (int) $project->id) {
            throw new DomainException('MATERIAL_APPROVAL_MATERIAL_MISMATCH');
        }

        return (int) $line->id;
    }

    /**
     * @throws DomainException MATERIAL_CERTIFICATE_REQUIRED
     */
    private function assertCertificateSatisfiesGate(int $materialApprovalId): void
    {
        if (! $this->attachmentService->usableForGate(MaterialApproval::class, $materialApprovalId, 'material_certificate')) {
            throw new DomainException('MATERIAL_CERTIFICATE_REQUIRED');
        }
    }

    /**
     * @throws DomainException MATERIAL_APPROVAL_NOT_SUBMITTED Bila status bukan Submitted
     */
    private function assertSubmitted(MaterialApproval $materialApproval): void
    {
        if ($materialApproval->status !== MaterialApproval::STATUS_SUBMITTED) {
            throw new DomainException('MATERIAL_APPROVAL_NOT_SUBMITTED');
        }
    }

    private function findMaterialApproval(int $materialApprovalId): MaterialApproval
    {
        return MaterialApproval::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($materialApprovalId);
    }

    /**
     * Ambil satu submittal terkunci untuk mutasi konkuren-aman.
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockMaterialApproval(int $materialApprovalId): MaterialApproval
    {
        /** @var MaterialApproval */
        return MaterialApproval::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($materialApprovalId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: hanya dibaca
        // statusnya oleh AssertsProjectNotClosed.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch submittal material.');
        }
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * submittal dengan aktor eksplisit, dalam runWith scope
     * submittal (pola RabRevisionService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(MaterialApproval $materialApproval, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $materialApproval->company_id,
            $materialApproval->branch_id !== null ? (int) $materialApproval->branch_id : null,
            $actorId,
            function () use ($materialApproval, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    MaterialApproval::class,
                    (int) $materialApproval->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
