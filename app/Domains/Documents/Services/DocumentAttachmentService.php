<?php

namespace App\Domains\Documents\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Exceptions\InvalidDocumentAttachmentStatusException;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Platform\Support\MissingCompanyContextException;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pintu pembuatan dan transisi status lampiran bukti.
 *
 * Prinsip satu baris audit per perubahan bisnis: setiap transisi domain
 * menekan baris generik observer dengan suppressNextAuditLog() pada
 * instance yang sama lalu menulis tepat satu baris audit ber-event
 * domain (submitted/approved/rejected/superseded) lewat writeAudit().
 *
 * Baris audit manual mengikuti pointer Task 4: kolom company_id/
 * branch_id audit diambil dari subjek attachment (bukan dari konteks
 * pemanggil yang bisa kosong atau milik company lain) dengan membungkus
 * log di CompanyContext::runWith(company/branch subjek, aktor) — pola
 * yang sama dengan audit number_allocated Task 5 dan period_locked
 * Task 6. Visibilitas baris itu kemudian dinilai AuditLogPolicy terhadap
 * kolom scope tersebut, sama seperti visibilitas attachment-nya dinilai
 * DocumentAttachmentPolicy.
 *
 * Batas P-17 (Task 8): markApproved()/reject() sebagai transisi
 * final hanya boleh dipanggil lewat ApprovalService (mesin
 * persetujuan terkonfigurasi, termasuk cek maker!=checker dan
 * scope di service itu). Resource Filament lampiran hanya dapat
 * mengajukan (ApprovalService::submit), tidak lagi memutuskan
 * langsung.
 *
 * Scope aktor di titik service (Paket E, konsisten dengan
 * ApprovalService/MaterialService): setiap metode transisi publik
 * memeriksa ulang aktor CompanyContext terhadap lampiran dengan
 * formula attachment yang berlaku (lihat assertActorWithinScope),
 * sehingga pemanggilan service langsung oleh aktor company lain
 * ditolak. ApprovalService membungkus panggilan finalnya dengan
 * runWith(scope request, aktor yang sudah diotorisasi secara
 * strict di sana), sehingga jalur sahnya tidak patah.
 */
class DocumentAttachmentService
{
    use AssertsProjectNotClosed;

    public function __construct(
        private readonly DocumentNumberService $documentNumberService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Tulis file asli apa adanya ke disk s3 pada kunci
     * documents/{companyId}/{YYYY}/{MM}/{uuid}.{ext}; tanpa kompresi
     * pada Tahap 1.
     *
     * @throws DomainException ATTACHMENT_FILE_STORE_FAILED bila disk menolak penulisan
     */
    public function storeFile(UploadedFile $file, int $companyId): string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $fileName = (string) Str::uuid().($extension !== '' ? '.'.$extension : '');
        $directory = 'documents/'.$companyId.'/'.now()->format('Y/m');

        $path = Storage::disk('s3')->putFileAs($directory, $file, $fileName);

        if ($path === false) {
            throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
        }

        return $path;
    }

    /**
     * Buat lampiran Draft revisi berikutnya untuk pasangan
     * (attachable, type) dengan nomor register dari DocumentNumberService.
     *
     * Validasi berjalan berurutan type -> konteks company -> pola path
     * kanonis hasil storeFile() untuk company konteks -> guard proyek
     * target (bila $projectId terisi) -> alokasi nomor, sehingga
     * penolakan path/proyek tidak membakar nomor dan nomor hanya
     * terbakar bila kegagalan terjadi sesudah alokasi (protokol
     * Task 5/P-12). Tidak ada transaksi luar yang dibuka di sini:
     * alokasi next() commit mandiri, lalu baris dibuat; pemanggil yang
     * membuka transaksi dokumen sendiri bertanggung jawab menempatkan
     * attach() di luar/sebelum transaksi itu.
     *
     * @throws ValidationException Bila $type di luar DocumentAttachment::TYPES, atau $projectId terisi tetapi proyeknya tidak ditemukan/terarsip atau berbeda company dengan company hasil resolusi (field `project_id`)
     * @throws MissingCompanyContextException Bila CompanyContext tidak memiliki company
     * @throws DomainException ATTACHMENT_FILE_PATH_INVALID Bila $filePath bukan kunci kanonis storeFile() untuk company konteks; PROJECT_CLOSED Bila proyek target berstatus Closed
     * @throws \InvalidArgumentException Bila branch tidak ditemukan pada company konteks (dari penomoran)
     */
    public function attach(string $attachableType, int $attachableId, string $type, string $filePath,
        int $uploadedBy, ?string $issuer = null, ?string $projectCode = null,
        ?int $branchId = null, ?int $projectId = null): DocumentAttachment
    {
        if (! in_array($type, DocumentAttachment::TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => ['Jenis lampiran tidak valid. Pilihan: '.implode(', ', DocumentAttachment::TYPES).'.'],
            ]);
        }

        $companyId = $this->companyContext->companyId();

        if ($companyId === null) {
            throw new MissingCompanyContextException;
        }

        if (preg_match('#^documents/'.$companyId.'/\d{4}/\d{2}/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(\.[a-z0-9_-]+)?\z#', $filePath) !== 1) {
            throw new DomainException('ATTACHMENT_FILE_PATH_INVALID');
        }

        // Backstop proyek target (final review Tahap 3): $projectId
        // bebas dari form generik tidak boleh menempelkan bukti baru
        // pada proyek Closed/tak valid/lintas-company. Pemeriksaan
        // ini berjalan sebelum alokasi nomor, mengikuti urutan
        // type -> konteks -> path di atas, sehingga penolakannya
        // tidak membakar nomor. $projectId null persis perilaku lama
        // (attachment tanpa proyek).
        $this->assertProjectTargetUsable($projectId, $companyId);

        $resolvedBranchId = $branchId ?? $this->companyContext->branchId();

        $registerNumber = $this->documentNumberService->next($companyId, $resolvedBranchId, $projectCode, 'attachment');

        $revisionNumber = (int) (DocumentAttachment::query()
            ->where('attachable_type', $attachableType)
            ->where('attachable_id', $attachableId)
            ->where('type', $type)
            ->max('revision_number') ?? 0) + 1;

        // Baris audit `created` generik mengikuti scope subjek: konteks
        // dibungkus runWith(company/branch hasil resolusi, pengunggah)
        // sesaat agar kolom audit tidak tertukar dengan konteks pemanggil
        // bila branchId eksplisit berbeda dari branch konteks.
        return $this->companyContext->runWith(
            $companyId,
            $resolvedBranchId,
            $uploadedBy,
            fn (): DocumentAttachment => DocumentAttachment::query()->create([
                'company_id' => $companyId,
                'branch_id' => $resolvedBranchId,
                'project_id' => $projectId,
                'attachable_type' => $attachableType,
                'attachable_id' => $attachableId,
                'type' => $type,
                'file_path' => $filePath,
                'issuer' => $issuer,
                'uploaded_by' => $uploadedBy,
                'revision_number' => $revisionNumber,
                'status' => DocumentAttachment::STATUS_DRAFT,
                'register_number' => $registerNumber,
            ]),
        );
    }

    /**
     * Guard proyek target attach(): proyek yang dituju attachment
     * baru wajib ada (tidak terarsip) dan se-company dengan company
     * hasil resolusi konteks/subjek, serta tidak berstatus Closed.
     *
     * Publik agar halaman create generik dapat menjalankan guard yang
     * sama persis SEBELUM storeFile() (fail-closed tanpa objek yatim
     * atau nomor terbakar), sementara attach() tetap menjaganya
     * sebagai backstop untuk semua pemanggil lain. $projectId null
     * berarti attachment tanpa proyek dan selalu lolos (perilaku lama
     * persis). Lookup tanpa global scope konteks ambient tetapi
     * mengecualikan terarsip (pola findProjectForWrite service lain);
     * pemeriksaan Closed memakai trait AssertsProjectNotClosed
     * existing, bukan salinan logika status.
     *
     * @throws ValidationException Bila proyek tidak ditemukan/terarsip atau company proyek berbeda dari $companyId (pola field type pada attach(): referensi tak valid menjadi error field `project_id`)
     * @throws DomainException PROJECT_CLOSED Bila proyek berstatus Closed
     */
    public function assertProjectTargetUsable(?int $projectId, int $companyId): void
    {
        if ($projectId === null) {
            return;
        }

        /** @var ?Project $project */
        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($projectId);

        if ($project === null || (int) $project->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek target tidak valid untuk company ini.'],
            ]);
        }

        $this->assertProjectNotClosed($project);
    }

    /**
     * Draft -> Submitted (+submitted_at), audit `submitted`.
     *
     * @throws DomainException ATTACHMENT_NOT_DRAFT bila status bukan Draft
     * @throws AuthorizationException Bila aktor konteks tidak ada atau di luar scope lampiran
     */
    public function submit(int $attachmentId, int $actorId): DocumentAttachment
    {
        return DB::transaction(function () use ($attachmentId, $actorId): DocumentAttachment {
            $attachment = $this->lockAttachment($attachmentId);
            $this->assertActorWithinScope($attachment, $actorId);

            if ($attachment->status !== DocumentAttachment::STATUS_DRAFT) {
                throw new DomainException('ATTACHMENT_NOT_DRAFT');
            }

            $beforeStatus = (string) $attachment->status;
            $attachment->status = DocumentAttachment::STATUS_SUBMITTED;
            $attachment->submitted_at = now();
            $attachment->suppressNextAuditLog();
            $attachment->save();

            $this->writeAudit($attachment, 'submitted', ['status' => $beforeStatus], [
                'status' => DocumentAttachment::STATUS_SUBMITTED,
                'submitted_at' => $attachment->submitted_at->format('Y-m-d H:i:s'),
            ], $actorId);

            return $attachment;
        });
    }

    /**
     * Submitted -> Approved (+approved_by, +approved_at), audit `approved`.
     * Hanya dipanggil ApprovalService saat approval selesai (P-17);
     * lihat batas pada docblock class.
     *
     * @throws InvalidDocumentAttachmentStatusException ATTACHMENT_NOT_APPROVABLE bila status bukan Submitted
     * @throws AuthorizationException Bila aktor konteks tidak ada atau di luar scope lampiran
     */
    public function markApproved(int $attachmentId, int $actorId): DocumentAttachment
    {
        return DB::transaction(function () use ($attachmentId, $actorId): DocumentAttachment {
            $attachment = $this->lockAttachment($attachmentId);
            $this->assertActorWithinScope($attachment, $actorId);

            if ($attachment->status !== DocumentAttachment::STATUS_SUBMITTED) {
                throw InvalidDocumentAttachmentStatusException::notApprovable();
            }

            $beforeStatus = (string) $attachment->status;
            $attachment->status = DocumentAttachment::STATUS_APPROVED;
            $attachment->approved_by = $actorId;
            $attachment->approved_at = now();
            $attachment->suppressNextAuditLog();
            $attachment->save();

            $this->writeAudit($attachment, 'approved', ['status' => $beforeStatus], [
                'status' => DocumentAttachment::STATUS_APPROVED,
                'approved_by' => $actorId,
                'approved_at' => $attachment->approved_at->format('Y-m-d H:i:s'),
            ], $actorId);

            return $attachment;
        });
    }

    /**
     * Submitted -> Rejected (+rejection_reason wajib), audit `rejected`.
     *
     * @throws ValidationException Bila alasan kosong/whitespace
     * @throws InvalidDocumentAttachmentStatusException ATTACHMENT_NOT_REJECTABLE bila status bukan Submitted
     * @throws AuthorizationException Bila aktor konteks tidak ada atau di luar scope lampiran
     */
    public function reject(int $attachmentId, int $actorId, string $reason): DocumentAttachment
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        return DB::transaction(function () use ($attachmentId, $actorId, $reason): DocumentAttachment {
            $attachment = $this->lockAttachment($attachmentId);
            $this->assertActorWithinScope($attachment, $actorId);

            if ($attachment->status !== DocumentAttachment::STATUS_SUBMITTED) {
                throw InvalidDocumentAttachmentStatusException::notRejectable();
            }

            $beforeStatus = (string) $attachment->status;
            $attachment->status = DocumentAttachment::STATUS_REJECTED;
            $attachment->rejection_reason = trim($reason);
            $attachment->suppressNextAuditLog();
            $attachment->save();

            $this->writeAudit($attachment, 'rejected', ['status' => $beforeStatus], [
                'status' => DocumentAttachment::STATUS_REJECTED,
                'rejection_reason' => $attachment->rejection_reason,
            ], $actorId);

            return $attachment;
        });
    }

    /**
     * Tautkan lampiran baru sebagai pengganti lampiran lama: lama harus
     * Submitted/Approved, baru harus attachable + type yang sama. Efek:
     * lama -> Superseded, baru.supersedes_id = id lama, tepat satu baris
     * audit `superseded` pada lampiran lama (konteks membawa id lampiran
     * baru); perubahan penautan pada lampiran baru tidak ditulis sebagai
     * baris generik kedua. Mengembalikan lampiran baru.
     *
     * @throws DomainException ATTACHMENT_NOT_SUPERSEDABLE bila status lama tidak dapat digantikan; ATTACHMENT_MISMATCH bila pasangan/type berbeda atau id sama
     * @throws AuthorizationException Bila aktor konteks tidak ada atau di luar scope lampiran lama/baru
     */
    public function supersede(int $oldAttachmentId, int $newAttachmentId, int $actorId): DocumentAttachment
    {
        return DB::transaction(function () use ($oldAttachmentId, $newAttachmentId, $actorId): DocumentAttachment {
            if ($oldAttachmentId === $newAttachmentId) {
                throw new DomainException('ATTACHMENT_MISMATCH');
            }

            $old = $this->lockAttachment($oldAttachmentId);
            $new = $this->lockAttachment($newAttachmentId);
            $this->assertActorWithinScope($old, $actorId);
            $this->assertActorWithinScope($new, $actorId);

            if (! in_array($old->status, [DocumentAttachment::STATUS_SUBMITTED, DocumentAttachment::STATUS_APPROVED], true)) {
                throw new DomainException('ATTACHMENT_NOT_SUPERSEDABLE');
            }

            if ($new->attachable_type !== $old->attachable_type
                || (int) $new->attachable_id !== (int) $old->attachable_id
                || $new->type !== $old->type) {
                throw new DomainException('ATTACHMENT_MISMATCH');
            }

            $beforeStatus = (string) $old->status;
            $old->status = DocumentAttachment::STATUS_SUPERSEDED;
            $old->suppressNextAuditLog();
            $old->save();

            $new->supersedes_id = $old->id;
            $new->suppressNextAuditLog();
            $new->save();

            $this->writeAudit($old, 'superseded', ['status' => $beforeStatus], [
                'status' => DocumentAttachment::STATUS_SUPERSEDED,
            ], $actorId, ['superseded_by_attachment_id' => (int) $new->id]);

            return $new;
        });
    }

    /**
     * Benar hanya untuk status Submitted/Approved; Draft/Rejected/
     * Superseded selalu false (spec §5.5, §7.2).
     */
    public function satisfiesGate(DocumentAttachment $attachment): bool
    {
        return in_array($attachment->status, DocumentAttachment::GATE_STATUSES, true);
    }

    /**
     * Benar bila ada lampiran Submitted/Approved untuk pasangan
     * (attachable, type) persis. Signature ini yang akan dikonsumsi gate
     * progres/opname Tahap 5 tanpa perubahan.
     */
    public function usableForGate(string $attachableType, int $attachableId, string $type): bool
    {
        return DocumentAttachment::query()
            ->where('attachable_type', $attachableType)
            ->where('attachable_id', $attachableId)
            ->where('type', $type)
            ->whereIn('status', DocumentAttachment::GATE_STATUSES)
            ->exists();
    }

    /**
     * Periksa ulang scope aktor CompanyContext terhadap lampiran
     * (Paket E): tanpa aktor konteks untuk aksi user-facing ditolak;
     * platform (company_id null) selalu lolos; selain itu company
     * wajib sama dan (branch_id lampiran null ATAU branch_id aktor
     * null ATAU keduanya sama) — formula yang sama dengan
     * DocumentAttachmentPolicy::withinScope. Jalur ApprovalService
     * sudah memeriksa scope aktor secara strict (ChecksCompanyBranch)
     * sebelum memanggil transisi final dan membungkus panggilan itu
     * dengan runWith(scope request, aktor terotorisasi), sehingga
     * aktor branch-null/platform untuk attachment branch-null dan
     * aktor branch-bound untuk attachment cabangnya tetap lolos
     * pemeriksaan di sini.
     *
     * Selain aktor konteks, $actorId eksplisit (yang dicatat sebagai
     * actor_id audit dan approved_by) juga wajib ditemukan dan berada
     * dalam scope yang sama — konteks se-company tidak boleh dipakai
     * untuk mencatat aktor company lain. Lookup aktor eksplisit
     * melewati BranchScope (pola findActor ApprovalService): BranchScope
     * konteks pemanggil tidak boleh menyembunyikan aktor yang sah.
     *
     * @throws AuthorizationException Bila aktor konteks tidak ada, aktor eksplisit tidak ditemukan, atau salah satu di luar scope lampiran
     */
    private function assertActorWithinScope(DocumentAttachment $attachment, int $actorId): void
    {
        $contextActor = $this->companyContext->user();

        if ($contextActor === null) {
            throw new AuthorizationException('Aksi lampiran memerlukan aktor pada CompanyContext.');
        }

        if (! $this->isActorWithinScope($contextActor, $attachment)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch lampiran.');
        }

        /** @var ?User $explicitActor */
        $explicitActor = User::query()->withoutGlobalScopes()->find($actorId);

        if ($explicitActor === null || ! $this->isActorWithinScope($explicitActor, $attachment)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch lampiran.');
        }
    }

    /**
     * Formula scope attachment: platform (company_id null) selalu lolos;
     * selain itu company wajib sama dan (branch_id lampiran null ATAU
     * branch_id aktor null ATAU keduanya sama).
     */
    private function isActorWithinScope(User $actor, DocumentAttachment $attachment): bool
    {
        if ($actor->company_id === null) {
            return true;
        }

        if ((int) $actor->company_id !== (int) $attachment->company_id) {
            return false;
        }

        if ($actor->branch_id === null || $attachment->branch_id === null) {
            return true;
        }

        return (int) $actor->branch_id === (int) $attachment->branch_id;
    }

    /**
     * Ambil satu lampiran terkunci untuk transisi konkuren-aman.
     */
    private function lockAttachment(int $attachmentId): DocumentAttachment
    {
        /** @var DocumentAttachment */
        return DocumentAttachment::query()->lockForUpdate()->findOrFail($attachmentId);
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch subjek
     * dan beraktor $actorId, apa pun CompanyContext pemanggil saat ini.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $context
     */
    private function writeAudit(DocumentAttachment $attachment, string $event, array $before, array $after, int $actorId, array $context = []): void
    {
        $this->companyContext->runWith(
            (int) $attachment->company_id,
            $attachment->branch_id !== null ? (int) $attachment->branch_id : null,
            $actorId,
            function () use ($attachment, $event, $before, $after, $actorId, $context): void {
                $this->auditLogger->log(
                    $event,
                    DocumentAttachment::class,
                    (int) $attachment->id,
                    $before,
                    $after,
                    $actorId,
                    $context !== [] ? $context : null,
                );
            },
        );
    }
}
