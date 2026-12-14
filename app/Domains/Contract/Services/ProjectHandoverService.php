<?php

namespace App\Domains\Contract\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Quality\Services\NonConformanceService;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pencatat serah terima proyek PHO/FHO, unggah as-built,
 * dan penutup final proyek (Task 7 Tahap 8, spec §9.7).
 *
 * Status proyek TIDAK ditambah: tetap Draft|Active|Closed, dan tutup
 * final mendelegasikan `ProjectService::close` existing — tidak ada
 * pintu close kedua di service ini. Completed tetap status Contract.
 *
 * `recordPho`/`recordFho` mengunci urutan validasi bisnis SEBELUM
 * `storeFile` (proyek ada/tidak terarsip, scope strict aktor,
 * proyek tidak Closed, proyek Active, tanggal parse ketat Y-m-d,
 * belum tercatat bertipe sama, khusus FHO: PHO ada + tanggal >= PHO
 * + NCR Open proyek = 0), lalu dalam `runWith` scope proyek dan satu
 * `DB::transaction` (ruling P-2): baris proyek dikunci `lockForUpdate`
 * PALING PERTAMA, pemeriksaan diulangi pada instance terkunci, baris
 * handover ditulis dengan audit generik tertekan, BA di-attach
 * (`signed_minutes` menempel ProjectHandover) dan di-submit dalam
 * transaksi yang sama, diakhiri tepat satu audit manual
 * `pho_recorded`/`fho_recorded`. Kegagalan attach menghapus kunci
 * kanonis hasil storeFile sebelum exception diteruskan (pola
 * ShopDrawingService) dan rollback transaksi menghapus baris
 * handover — tidak ada catatan yatim yang memblokir retry lewat
 * unique `(project_id, type)`.
 *
 * Semua method mutasi memeriksa scope strict aktor terhadap proyek
 * (withinScope); permission adalah gerbang policy/resource (pola
 * service existing). Lookup proyek tanpa global scope konteks
 * ambient dan anti-trashed. `hasRecorded`/`hasUsableMinutes` adalah
 * bacaan murni tanpa pemeriksaan scope aktor (konsumennya service
 * keuangan yang sudah memeriksa scope aktornya sendiri).
 */
class ProjectHandoverService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly CompanyContext $companyContext,
        private readonly AuditLogger $auditLogger,
        private readonly NonConformanceService $nonConformanceService,
        private readonly ProjectService $projectService,
    ) {}

    /**
     * Catat serah terima sementara (PHO) beserta berita acaranya.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | HANDOVER_PROJECT_NOT_ACTIVE | HANDOVER_ALREADY_RECORDED
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila handover_date tidak ketat Y-m-d
     */
    public function recordPho(int $projectId, string $handoverDate, UploadedFile $signedMinutes, User $actor, ?string $notes = null): ProjectHandover
    {
        return $this->recordHandover(ProjectHandover::TYPE_PHO, $projectId, $handoverDate, $signedMinutes, $actor, $notes);
    }

    /**
     * Catat serah terima akhir (FHO) beserta berita acaranya. Wajib
     * PHO tercatat sebelumnya, tanggal >= tanggal PHO, dan NCR Open
     * proyek = 0.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | HANDOVER_PROJECT_NOT_ACTIVE | HANDOVER_ALREADY_RECORDED | HANDOVER_PHO_REQUIRED | HANDOVER_DATE_BEFORE_PHO | HANDOVER_OPEN_NCR
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila handover_date tidak ketat Y-m-d
     */
    public function recordFho(int $projectId, string $handoverDate, UploadedFile $signedMinutes, User $actor, ?string $notes = null): ProjectHandover
    {
        return $this->recordHandover(ProjectHandover::TYPE_FHO, $projectId, $handoverDate, $signedMinutes, $actor, $notes);
    }

    /**
     * Unggah berkas as-built: attachment `other` dengan
     * `meta.kind = 'as_built'` menempel pada Project (bukan gate
     * approval — status attachment apa pun terhitung sebagai bukti
     * terkumpul untuk `finalClose`). Judul disimpan sebagai
     * `'As-built — ' . trim($title)`; metadata diisi sesudah attach
     * dengan saveQuietly (pola trait existing, tanpa audit generik
     * baru). Proyek wajib Active (proyek ber-FHO tetap Active).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | HANDOVER_PROJECT_NOT_ACTIVE
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     */
    public function attachAsBuilt(int $projectId, UploadedFile $file, string $title, User $actor): DocumentAttachment
    {
        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertProjectActive($project);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedTitle = 'As-built — '.trim($title);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $file, $actor, $actorId, $branchId, $normalizedTitle): DocumentAttachment {
                return DB::transaction(function () use ($projectId, $file, $actor, $actorId, $branchId, $normalizedTitle): DocumentAttachment {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertProjectActive($lockedProject);

                    $filePath = $this->attachmentService->storeFile($file, (int) $lockedProject->company_id);

                    try {
                        $attachment = $this->attachmentService->attach(
                            Project::class,
                            $projectId,
                            'other',
                            $filePath,
                            $actorId,
                            null,
                            (string) $lockedProject->code,
                            $branchId,
                            $projectId,
                        );

                        $attachment->forceFill([
                            'title' => $normalizedTitle,
                            'meta' => ['kind' => 'as_built'],
                        ]);
                        $attachment->saveQuietly();
                    } catch (\Throwable $e) {
                        // Rollback transaksi menghapus baris attachment;
                        // kunci kanonis wajib ikut dibersihkan agar
                        // tidak ada objek yatim (pola Tahap 3).
                        Storage::disk('s3')->delete($filePath);

                        throw $e;
                    }

                    return $attachment;
                });
            },
        );
    }

    /**
     * Ada catatan serah terima bertipe itu (tidak terarsip) dan bila
     * `$onOrBefore` terisi tanggalnya <= tanggal tersebut. Bacaan
     * murni tanpa aktor (lihat docblock class).
     */
    public function hasRecorded(int $projectId, string $type, ?DateTimeImmutable $onOrBefore = null): bool
    {
        return $this->findHandover($projectId, $type, $onOrBefore) !== null;
    }

    /**
     * Catatan bertipe itu ada DAN berita acaranya gate-usable
     * (`DocumentAttachmentService::usableForGate` untuk
     * `signed_minutes`: Submitted/Approved). Bacaan murni tanpa
     * aktor (pengecualian baca pola C-06).
     */
    public function hasUsableMinutes(int $projectId, string $type): bool
    {
        $handover = $this->findHandover($projectId, $type);

        if ($handover === null) {
            return false;
        }

        return $this->attachmentService->usableForGate(
            ProjectHandover::class,
            (int) $handover->id,
            'signed_minutes',
        );
    }

    /**
     * Tutup final proyek: dalam satu `DB::transaction` dengan baris
     * proyek terkunci paling pertama, periksa ulang scope strict,
     * tidak Closed, berstatus Active, FHO tercatat, BA FHO
     * gate-usable, NCR Open = 0, as-built >= 1, dan sisa retensi
     * tertahan tepat `'0.00'` (definisi Tahap 7: held = Σ
     * `retention_amount` invoice Approved|Paid proyek, released = Σ
     * `amount_project_currency` transaksi `retention_release`
     * proyek, bcsub 2dp). Baru setelah semua lolos:
     * `ProjectService::close` existing bergabung ke transaksi yang
     * sama. Kegagalan apa pun me-rollback; proyek tetap Active.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | HANDOVER_PROJECT_NOT_ACTIVE | HANDOVER_FHO_REQUIRED | HANDOVER_MINUTES_REQUIRED | HANDOVER_OPEN_NCR | HANDOVER_AS_BUILT_REQUIRED | HANDOVER_RETENTION_OUTSTANDING
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     */
    public function finalClose(int $projectId, User $actor): Project
    {
        $project = $this->findProject($projectId);
        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $actor): Project {
                return DB::transaction(function () use ($projectId, $actor): Project {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertProjectActive($lockedProject);

                    if (! $this->hasRecorded($projectId, ProjectHandover::TYPE_FHO)) {
                        throw new DomainException('HANDOVER_FHO_REQUIRED');
                    }

                    if (! $this->hasUsableMinutes($projectId, ProjectHandover::TYPE_FHO)) {
                        throw new DomainException('HANDOVER_MINUTES_REQUIRED');
                    }

                    if ($this->nonConformanceService->hasOpenForProject($projectId)) {
                        throw new DomainException('HANDOVER_OPEN_NCR');
                    }

                    if (! $this->hasAsBuilt($projectId)) {
                        throw new DomainException('HANDOVER_AS_BUILT_REQUIRED');
                    }

                    if ($this->retentionOutstanding($projectId) !== '0.00') {
                        throw new DomainException('HANDOVER_RETENTION_OUTSTANDING');
                    }

                    return $this->projectService->close($projectId, $actor);
                });
            },
        );
    }

    /**
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | HANDOVER_PROJECT_NOT_ACTIVE | HANDOVER_ALREADY_RECORDED | HANDOVER_PHO_REQUIRED | HANDOVER_DATE_BEFORE_PHO | HANDOVER_OPEN_NCR
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila handover_date tidak ketat Y-m-d
     */
    private function recordHandover(string $type, int $projectId, string $handoverDate, UploadedFile $signedMinutes, User $actor, ?string $notes): ProjectHandover
    {
        // (1)-(7) validasi bisnis selesai SEBELUM storeFile, sehingga
        // penolakan tidak pernah meninggalkan file yatim.
        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertProjectActive($project);
        $date = $this->parseDate($handoverDate, 'handover_date');
        $this->assertNotAlreadyRecorded($projectId, $type);

        if ($type === ProjectHandover::TYPE_FHO) {
            $this->assertFhoPrerequisites($projectId, $date);
        }

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedNotes = $this->normalizeNullableText($notes);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($type, $projectId, $date, $signedMinutes, $actor, $actorId, $branchId, $normalizedNotes): ProjectHandover {
                return DB::transaction(function () use ($type, $projectId, $date, $signedMinutes, $actor, $actorId, $branchId, $normalizedNotes): ProjectHandover {
                    // Kunci baris proyek PALING PERTAMA (ruling P-2):
                    // serialisasi terhadap finalClose dan pencatatan
                    // lain; keputusan otoritatif pada instance terkunci.
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertProjectActive($lockedProject);
                    $this->assertNotAlreadyRecorded($projectId, $type);

                    if ($type === ProjectHandover::TYPE_FHO) {
                        $this->assertFhoPrerequisites($projectId, $date);
                    }

                    $filePath = $this->attachmentService->storeFile($signedMinutes, (int) $lockedProject->company_id);

                    try {
                        $handover = new ProjectHandover([
                            'company_id' => (int) $lockedProject->company_id,
                            'branch_id' => $branchId,
                            'project_id' => $projectId,
                            'type' => $type,
                            'handover_date' => $date,
                            'notes' => $normalizedNotes,
                            'recorded_by' => $actorId,
                        ]);
                        $handover->suppressNextAuditLog();
                        $handover->save();

                        $attachment = $this->attachmentService->attach(
                            ProjectHandover::class,
                            (int) $handover->id,
                            'signed_minutes',
                            $filePath,
                            $actorId,
                            null,
                            (string) $lockedProject->code,
                            $branchId,
                            $projectId,
                        );

                        $this->attachmentService->submit((int) $attachment->id, $actorId);

                        $this->writeAudit($handover, $type === ProjectHandover::TYPE_PHO ? 'pho_recorded' : 'fho_recorded', [
                            'project_id' => $projectId,
                            'type' => $type,
                            'handover_date' => $date,
                            'notes' => $normalizedNotes,
                            'recorded_by' => $actorId,
                        ], $actorId);
                    } catch (\Throwable $e) {
                        // Rollback transaksi menghapus baris handover
                        // dan attachment; kunci kanonis wajib ikut
                        // dibersihkan agar tidak ada objek yatim dan
                        // retry tidak terblokir unique (ruling P-2).
                        Storage::disk('s3')->delete($filePath);

                        throw $e;
                    }

                    return $handover;
                });
            },
        );
    }

    /**
     * @throws DomainException HANDOVER_PHO_REQUIRED | HANDOVER_DATE_BEFORE_PHO | HANDOVER_OPEN_NCR
     */
    private function assertFhoPrerequisites(int $projectId, string $handoverDate): void
    {
        $pho = $this->findHandover($projectId, ProjectHandover::TYPE_PHO);

        if ($pho === null) {
            throw new DomainException('HANDOVER_PHO_REQUIRED');
        }

        $phoDate = $pho->handover_date instanceof DateTimeInterface
            ? $pho->handover_date->format('Y-m-d')
            : (string) $pho->handover_date;

        if ($handoverDate < $phoDate) {
            throw new DomainException('HANDOVER_DATE_BEFORE_PHO');
        }

        if ($this->nonConformanceService->hasOpenForProject($projectId)) {
            throw new DomainException('HANDOVER_OPEN_NCR');
        }
    }

    /**
     * @throws DomainException HANDOVER_ALREADY_RECORDED
     */
    private function assertNotAlreadyRecorded(int $projectId, string $type): void
    {
        if ($this->findHandover($projectId, $type) !== null) {
            throw new DomainException('HANDOVER_ALREADY_RECORDED');
        }
    }

    /**
     * @throws DomainException HANDOVER_PROJECT_NOT_ACTIVE
     */
    private function assertProjectActive(Project $project): void
    {
        if ($project->status !== Project::STATUS_ACTIVE) {
            throw new DomainException('HANDOVER_PROJECT_NOT_ACTIVE');
        }
    }

    /**
     * Ada as-built terkumpul: attachment Project bertipe `other`
     * dengan `meta.kind = 'as_built'` (status apa pun terhitung).
     */
    private function hasAsBuilt(int $projectId): bool
    {
        return DocumentAttachment::query()
            ->where('attachable_type', Project::class)
            ->where('attachable_id', $projectId)
            ->where('type', 'other')
            ->where('meta->kind', 'as_built')
            ->exists();
    }

    /**
     * Sisa retensi tertahan proyek pada definisi Tahap 7 persis:
     * held = Σ `retention_amount` invoice Approved|Paid proyek;
     * released = Σ `amount_project_currency` transaksi
     * `retention_release` proyek; sisa = bcsub(held, released, 2)
     * (tidak pernah di-clamp).
     */
    private function retentionOutstanding(int $projectId): string
    {
        $held = '0.00';
        $heldAmounts = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->whereIn('status', [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID])
            ->pluck('retention_amount');

        foreach ($heldAmounts as $amount) {
            $held = bcadd($held, bcadd((string) $amount, '0', 2), 2);
        }

        $released = '0.00';
        $releasedAmounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->pluck('amount_project_currency');

        foreach ($releasedAmounts as $amount) {
            $released = bcadd($released, bcadd((string) $amount, '0', 2), 2);
        }

        return bcsub(bcadd($held, '0', 2), bcadd($released, '0', 2), 2);
    }

    private function findHandover(int $projectId, string $type, ?DateTimeImmutable $onOrBefore = null): ?ProjectHandover
    {
        $query = ProjectHandover::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->where('type', $type);

        if ($onOrBefore !== null) {
            // whereDate: cast `date` tersimpan sebagai datetime
            // tengah malam; perbandingan string mentah akan gagal
            // pada kesetaraan tanggal yang sama.
            $query->whereDate('handover_date', '<=', $onOrBefore->format('Y-m-d'));
        }

        /** @var ?ProjectHandover */
        return $query->first();
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak proyek terarsip (ModelNotFoundException).
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * Ambil proyek terkunci untuk mutasi serah terima. Wajib
     * dipanggil di dalam DB::transaction sebagai kunci pertama.
     */
    private function lockProject(int $projectId): Project
    {
        /** @var Project */
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek serah terima.');
        }
    }

    /**
     * Tulis satu audit manual domain pada handover, ter-scope
     * company/branch handover dengan aktor eksplisit (pola
     * writeAudit service existing).
     *
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(ProjectHandover $handover, string $event, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $handover->company_id,
            $handover->branch_id !== null ? (int) $handover->branch_id : null,
            $actorId,
            function () use ($handover, $event, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    ProjectHandover::class,
                    (int) $handover->id,
                    null,
                    $after,
                    $actorId,
                );
            },
        );
    }

    /**
     * Parse ketat Y-m-d (pola NonConformanceService::parseDate):
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata (2026-02-30) ditolak, bukan rollover.
     *
     * @throws ValidationException field handover_date
     */
    private function parseDate(string $value, string $field): string
    {
        $trimmed = trim($value);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

        if ($parsed !== false && $parsed->format('Y-m-d') === $trimmed) {
            return $trimmed;
        }

        throw ValidationException::withMessages([
            $field => ['Tanggal harus berformat Y-m-d.'],
        ]);
    }

    private function normalizeNullableText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim($value);

        return $text === '' ? null : $text;
    }
}
