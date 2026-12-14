<?php

namespace App\Domains\Quality\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Quality\Models\QualityInspection;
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
 * Satu-satunya pembuat/pengubah pemeriksaan mutu QC dan pencatat
 * hasilnya (Task 1 Tahap 6): Draft -> Recorded. Hasil inspeksi
 * (Accepted/Rejected/Conditional) adalah nilai yang DICATAT
 * pemeriksa QC di recordResult() — tidak ada approval chain baru
 * (bukan gate §5.3, tidak ada ApprovalService::submit untuk
 * inspeksi) dan tidak ada pembacaan flag RabItem di service ini
 * (inspeksi sukarela untuk item tak berflag sah dibuat; gate
 * Task 4 yang membaca flag).
 *
 * Berita acara pemeriksaan BUKAN entitas/tabel baru: ia adalah
 * DocumentAttachment bertipe `signed_minutes` (bukti lain
 * bertipe `other`) yang menempel pada inspeksi lewat jalur
 * attachment kanonis tunggal DocumentAttachmentService
 * (storeFile -> attach -> submit lampiran, pola
 * MaterialApprovalService::attachCertificate /
 * ProgressEvidenceService::attachEvidence): seluruh pemeriksaan
 * bisnis (scope strict, proyek tidak Closed, status Draft, tipe
 * bukti) selesai SEBELUM file disimpan, dan kegagalan attach()
 * sesudah kunci kanonis lahir membersihkan kunci itu sebelum
 * exception diteruskan.
 *
 * Semantik dikunci Interfaces Task 1: semua method mutasi memuat
 * record proyek/item/entry tanpa global scope (anti-trashed —
 * RabItem/ProgressEntry terarsip tidak untuk inspeksi baru), lalu
 * memeriksa aktor withinScope strict terhadap proyek dan proyek
 * tidak Closed sebelum tulis/storeFile apa pun. Proyek record
 * selalu diturunkan dari RabItem.project_id. Status revisi
 * RabItem TIDAK diperiksa. PeriodLockService::ensureOpen hanya
 * pada recordResult (posting hasil), sebelum transaksi penulis;
 * create/updateDraft/attachEvidence adalah Draft kasar bebas
 * periode.
 *
 * Satu audit per transisi: create/updateDraft menghasilkan tepat
 * satu audit generik observer; recordResult menekan baris
 * generik itu (suppressNextAuditLog) dan menulis tepat satu
 * audit manual `result_recorded` lewat AuditLogger.
 */
class QualityInspectionService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * Tipe bukti yang boleh dilampirkan ke QualityInspection
     * (subset DocumentAttachment::TYPES existing): berita acara
     * pemeriksaan dan checklist/bukti lain.
     *
     * @var list<string>
     */
    private const EVIDENCE_TYPES = ['signed_minutes', 'other'];

    /**
     * @var list<string>
     */
    private const INSPECTION_TYPES = [
        QualityInspection::TYPE_RFI,
        QualityInspection::TYPE_CHECKLIST,
    ];

    /**
     * @var list<string>
     */
    private const RESULTS = [
        QualityInspection::RESULT_ACCEPTED,
        QualityInspection::RESULT_REJECTED,
        QualityInspection::RESULT_CONDITIONAL,
    ];

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly PeriodLockService $periodLockService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat inspeksi Draft untuk satu RabItem (ProgressEntry
     * spesifik opsional): proyek diturunkan dari RabItem,
     * `requested_by` kosong berarti aktor.
     *
     * @param  array<string, mixed>  $data  rab_item_id, inspection_type, inspection_date, progress_entry_id?, requested_by?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek RabItem
     * @throws DomainException PROJECT_CLOSED | QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE | QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH
     * @throws ModelNotFoundException Bila proyek RabItem tidak ada/terarsip
     * @throws ValidationException Bila inspection_type/inspection_date/requested_by tidak valid
     */
    public function create(array $data, User $actor): QualityInspection
    {
        $resolved = $this->resolveInspectionData($data, $actor, null);
        $project = $resolved['project'];

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            fn (): QualityInspection => QualityInspection::create([
                'company_id' => (int) $project->company_id,
                'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
                'project_id' => (int) $project->id,
                'rab_item_id' => (int) $resolved['item']->id,
                'progress_entry_id' => $resolved['entry'] !== null ? (int) $resolved['entry']->id : null,
                'inspection_type' => $resolved['inspection_type'],
                'inspection_date' => $resolved['inspection_date'],
                'status' => QualityInspection::STATUS_DRAFT,
                'result' => null,
                'requested_by' => $resolved['requested_by'],
                'inspected_by' => null,
                'inspected_at' => null,
                'notes' => $resolved['notes'],
            ]),
        );
    }

    /**
     * Ubah inspeksi Draft (field sama dengan create; kunci absen
     * mempertahankan nilai tersimpan, null eksplisit pada
     * progress_entry_id/requested_by mengikuti semantik create).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek (lama atau baru)
     * @throws DomainException PROJECT_CLOSED | QUALITY_INSPECTION_NOT_DRAFT | QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE | QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH
     * @throws ModelNotFoundException Bila inspeksi/proyek tidak ada/terarsip
     * @throws ValidationException Bila inspection_type/inspection_date/requested_by tidak valid
     */
    public function updateDraft(int $qualityInspectionId, array $data, User $actor): QualityInspection
    {
        $inspection = $this->findQualityInspection($qualityInspectionId);
        $this->assertWithinStrictScope($actor, $this->projectOfInspection($inspection));
        $this->assertInspectionDraft($inspection);

        $resolved = $this->resolveInspectionData($data, $actor, $inspection);
        $project = $resolved['project'];

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($qualityInspectionId, $resolved, $project): QualityInspection {
                return DB::transaction(function () use ($qualityInspectionId, $resolved, $project): QualityInspection {
                    $locked = $this->lockQualityInspection($qualityInspectionId);
                    $this->assertInspectionDraft($locked);

                    $locked->company_id = (int) $project->company_id;
                    $locked->branch_id = $project->branch_id !== null ? (int) $project->branch_id : null;
                    $locked->project_id = (int) $project->id;
                    $locked->rab_item_id = (int) $resolved['item']->id;
                    $locked->progress_entry_id = $resolved['entry'] !== null ? (int) $resolved['entry']->id : null;
                    $locked->inspection_type = $resolved['inspection_type'];
                    $locked->inspection_date = $resolved['inspection_date'];
                    $locked->requested_by = $resolved['requested_by'];
                    $locked->notes = $resolved['notes'];
                    $locked->save();

                    return $locked;
                });
            },
        );
    }

    /**
     * Lampirkan satu berkas bukti Submitted (berita acara
     * `signed_minutes` atau bukti lain `other`) ke inspeksi
     * Draft: storeFile kanonis -> attach (nomor register memakai
     * kode proyek) -> submit lampiran, seluruhnya dalam
     * runWith(scope inspeksi, aktor). Mengembalikan lampiran
     * berstatus Submitted. Seluruh pemeriksaan bisnis selesai
     * sebelum storeFile(), sehingga penolakan tidak meninggalkan
     * file maupun membakar nomor register.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek inspeksi
     * @throws DomainException PROJECT_CLOSED | QUALITY_INSPECTION_NOT_ATTACHABLE
     * @throws ModelNotFoundException Bila inspeksi/proyek tidak ada/terarsip
     * @throws ValidationException Bila $type bukan signed_minutes|other (field type)
     */
    public function attachEvidence(int $qualityInspectionId, string $type, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $inspection = $this->findQualityInspection($qualityInspectionId);
        $project = $this->projectOfInspection($inspection);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if ($inspection->status !== QualityInspection::STATUS_DRAFT) {
            throw new DomainException('QUALITY_INSPECTION_NOT_ATTACHABLE');
        }

        $this->assertEvidenceType($type);

        $companyId = (int) $inspection->company_id;
        $branchId = $inspection->branch_id !== null ? (int) $inspection->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedIssuer = $issuer !== null && trim($issuer) !== '' ? trim($issuer) : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($inspection, $file, $type, $companyId, $branchId, $actorId, $normalizedIssuer, $project): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, $companyId);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan
                // (pola ProgressEvidenceService). Kegagalan sesudah
                // attach() sukses (submit lampiran) mempertahankan
                // pasangan baris Draft + kunci kanonis yang konsisten.
                try {
                    $attachment = $this->attachmentService->attach(
                        QualityInspection::class,
                        (int) $inspection->id,
                        $type,
                        $filePath,
                        $actorId,
                        $normalizedIssuer,
                        (string) $project->code,
                        $branchId,
                        (int) $project->id,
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
     * Catat hasil inspeksi Draft: result wajib salah satu dari
     * Accepted/Rejected/Conditional; `inspected_by` kosong
     * berarti aktor, bila diisi wajib user se-company proyek;
     * `notes` bila terisi mengganti notes tersimpan.
     * PeriodLockService::ensureOpen(inspection_date) berjalan
     * SEBELUM transaksi penulis. Efek: status Recorded,
     * result/inspected_by/inspected_at terisi, tepat satu audit
     * manual `result_recorded` (observer generik ditekan).
     * Sesudah Recorded inspeksi beku.
     *
     * @param  array<string, mixed>  $data  result, inspected_by?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek inspeksi
     * @throws DomainException PROJECT_CLOSED | QUALITY_INSPECTION_NOT_DRAFT | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila inspeksi/proyek tidak ada/terarsip
     * @throws ValidationException Bila result/inspected_by tidak valid
     */
    public function recordResult(int $qualityInspectionId, array $data, User $actor): QualityInspection
    {
        $inspection = $this->findQualityInspection($qualityInspectionId);
        $project = $this->projectOfInspection($inspection);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertInspectionDraft($inspection);

        $result = $data['result'] ?? null;

        if (! is_string($result) || ! in_array($result, self::RESULTS, true)) {
            throw ValidationException::withMessages([
                'result' => ['Hasil inspeksi wajib salah satu dari: '.implode(', ', self::RESULTS).'.'],
            ]);
        }

        $inspectedBy = $this->resolveAssignedUserId(
            array_key_exists('inspected_by', $data) ? $data['inspected_by'] : null,
            $project,
            $actor,
            'inspected_by',
            'Pemeriksa inspeksi wajib pengguna se-company dengan proyek.',
        );

        $notes = array_key_exists('notes', $data)
            ? $this->normalizeNullableText($data['notes'])
            : null;

        $inspectionDate = $inspection->inspection_date instanceof DateTimeInterface
            ? $inspection->inspection_date->format('Y-m-d')
            : (string) $inspection->inspection_date;

        $this->periodLockService->ensureOpen(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $project->id,
            new DateTimeImmutable($inspectionDate),
        );

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            $actorId,
            function () use ($qualityInspectionId, $result, $inspectedBy, $notes, $actor, $actorId): QualityInspection {
                return DB::transaction(function () use ($qualityInspectionId, $result, $inspectedBy, $notes, $actor, $actorId): QualityInspection {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockQualityInspection($qualityInspectionId);
                    $lockedProject = $this->projectOfInspection($locked);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertInspectionDraft($locked);

                    $before = [
                        'status' => (string) $locked->status,
                        'result' => $locked->result !== null ? (string) $locked->result : null,
                    ];

                    $locked->status = QualityInspection::STATUS_RECORDED;
                    $locked->result = $result;
                    $locked->inspected_by = $inspectedBy;
                    $locked->inspected_at = now();

                    if ($notes !== null) {
                        $locked->notes = $notes;
                    }

                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'result_recorded', $before, [
                        'status' => QualityInspection::STATUS_RECORDED,
                        'result' => $result,
                        'inspected_by' => $inspectedBy,
                        'inspected_at' => $locked->inspected_at->format('Y-m-d H:i:s'),
                    ], $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * Bacaan gate Task 4 — definisi covering Plan Tahap 6 persis
     * (implementasi pertama di task ini; Task 2/4 mengonsumsinya
     * tanpa penurunan ulang — ruling C-2):
     *
     * - Covering: inspeksi tanpa trashed dengan `rab_item_id` sama
     *   dengan entry DAN (`progress_entry_id IS NULL` atau sama
     *   dengan entry itu). Tanpa perbandingan tanggal apa pun.
     * - Precedence fail-closed: bila ada covering ber-result
     *   `Rejected` hasilnya `'Rejected'` — satu Rejected covering
     *   memblokir walau ada Accepted covering lain (bukan
     *   last-wins).
     * - Selain itu bila ada covering ber-result `Accepted` yang
     *   memiliki attachment gate-usable bertipe `signed_minutes`
     *   atau `other` pada inspeksi itu (usableForGate pola
     *   existing: Submitted/Approved) hasilnya `'Accepted'`.
     *   Accepted tanpa bukti gate-usable tidak memenuhi.
     * - Selain itu `null` — termasuk hanya `Conditional` (tidak
     *   memenuhi, tidak memblokir spesifik) dan inspeksi Draft
     *   mana pun (result masih null).
     *
     * Bacaan murni tanpa parameter aktor (pengecualian pola
     * gateAllowsWork): kueri tanpa global scope, anti-trashed.
     * Rejected memblokir dengan/tanpa attachment apa pun.
     *
     * @return 'Accepted'|'Rejected'|null
     */
    public function gateResultForEntry(ProgressEntry $entry): ?string
    {
        $covering = QualityInspection::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $entry->rab_item_id)
            ->where(static function ($query) use ($entry): void {
                $query->whereNull('progress_entry_id')
                    ->orWhere('progress_entry_id', (int) $entry->id);
            });

        $hasRejected = (clone $covering)
            ->where('result', QualityInspection::RESULT_REJECTED)
            ->exists();

        if ($hasRejected) {
            return QualityInspection::RESULT_REJECTED;
        }

        $acceptedIds = (clone $covering)
            ->where('result', QualityInspection::RESULT_ACCEPTED)
            ->pluck('id');

        foreach ($acceptedIds as $acceptedId) {
            foreach (self::EVIDENCE_TYPES as $type) {
                if ($this->attachmentService->usableForGate(QualityInspection::class, (int) $acceptedId, $type)) {
                    return QualityInspection::RESULT_ACCEPTED;
                }
            }
        }

        return null;
    }

    /**
     * Validasi penuh tanpa menulis apa pun (dipakai create dan
     * updateDraft): item efektif -> proyek -> scope strict ->
     * proyek tidak Closed -> entry spesifik -> field skalar.
     * Kunci absen pada update berarti nilai tersimpan.
     *
     * @param  array<string, mixed>  $data
     * @return array{item: RabItem, project: Project, entry: ?ProgressEntry, inspection_type: string, inspection_date: string, requested_by: int, notes: ?string}
     */
    private function resolveInspectionData(array $data, User $actor, ?QualityInspection $existing): array
    {
        $itemId = array_key_exists('rab_item_id', $data)
            ? $data['rab_item_id']
            : $existing?->rab_item_id;

        $item = $this->findRabItemForInspection($itemId);
        $project = $this->findProject((int) $item->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $entryId = array_key_exists('progress_entry_id', $data)
            ? $data['progress_entry_id']
            : $existing?->progress_entry_id;
        $entry = $this->resolveProgressEntry($entryId, $item, $project);

        $type = array_key_exists('inspection_type', $data)
            ? $data['inspection_type']
            : $existing?->inspection_type;

        if (! is_string($type) || ! in_array($type, self::INSPECTION_TYPES, true)) {
            throw ValidationException::withMessages([
                'inspection_type' => ['Jenis inspeksi wajib salah satu dari: '.implode(', ', self::INSPECTION_TYPES).'.'],
            ]);
        }

        $requestedByValue = array_key_exists('requested_by', $data)
            ? $data['requested_by']
            : $existing?->requested_by;

        return [
            'item' => $item,
            'project' => $project,
            'entry' => $entry,
            'inspection_type' => $type,
            'inspection_date' => $this->parseDate(
                array_key_exists('inspection_date', $data) ? $data['inspection_date'] : $existing?->inspection_date,
                'inspection_date',
            ),
            'requested_by' => $this->resolveAssignedUserId(
                $requestedByValue,
                $project,
                $actor,
                'requested_by',
                'Peminta inspeksi wajib pengguna se-company dengan proyek.',
            ),
            'notes' => array_key_exists('notes', $data)
                ? $this->normalizeNullableText($data['notes'])
                : $existing?->notes,
        ];
    }

    /**
     * RabItem untuk inspeksi baru/berubah: ditemukan tanpa
     * trashed, selain itu
     * QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE (termasuk id
     * kosong/tidak valid).
     *
     * @throws DomainException QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE
     */
    private function findRabItemForInspection(mixed $value): RabItem
    {
        $itemId = $this->positiveId($value);

        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null) {
            throw new DomainException('QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE');
        }

        return $item;
    }

    /**
     * Entry progres spesifik opsional: kosong menjadi null; bila
     * terisi wajib entry tanpa trashed dengan rab_item_id dan
     * project_id yang sama dengan item.
     *
     * @throws DomainException QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH
     */
    private function resolveProgressEntry(mixed $value, RabItem $item, Project $project): ?ProgressEntry
    {
        if ($value === null || $value === '') {
            return null;
        }

        $entryId = $this->positiveId($value);

        $entry = $entryId !== null
            ? ProgressEntry::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($entryId)
            : null;

        if ($entry === null
            || (int) $entry->rab_item_id !== (int) $item->id
            || (int) $entry->project_id !== (int) $project->id) {
            throw new DomainException('QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH');
        }

        return $entry;
    }

    /**
     * User tertugaskan (requested_by/inspected_by): kosong
     * berarti aktor; bila terisi wajib menunjuk user se-company
     * dengan proyek (model User tidak memakai SoftDeletes —
     * lookup tetap tanpa global scope BranchScope konteks
     * ambient).
     *
     * @throws ValidationException field yang diberikan
     */
    private function resolveAssignedUserId(mixed $value, Project $project, User $actor, string $field, string $message): int
    {
        if ($value === null || $value === '') {
            return (int) $actor->getAuthIdentifier();
        }

        $userId = $this->positiveId($value);
        $user = $userId !== null
            ? User::query()->withoutGlobalScopes()->find($userId)
            : null;

        if ($user === null || (int) $user->company_id !== (int) $project->company_id) {
            throw ValidationException::withMessages([
                $field => [$message],
            ]);
        }

        return (int) $user->id;
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate:
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata (2026-02-30) ditolak, bukan rollover.
     *
     * @throws ValidationException field yang diberikan
     */
    private function parseDate(mixed $value, string $field): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

            if ($parsed !== false && $parsed->format('Y-m-d') === $trimmed) {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => ['Tanggal harus berformat Y-m-d.'],
        ]);
    }

    /**
     * @throws ValidationException field type memuat daftar pilihan
     */
    private function assertEvidenceType(string $type): void
    {
        if (! in_array($type, self::EVIDENCE_TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => ['Jenis bukti inspeksi tidak valid. Pilihan: '.implode(', ', self::EVIDENCE_TYPES).'.'],
            ]);
        }
    }

    /**
     * @throws DomainException QUALITY_INSPECTION_NOT_DRAFT
     */
    private function assertInspectionDraft(QualityInspection $inspection): void
    {
        if ($inspection->status !== QualityInspection::STATUS_DRAFT) {
            throw new DomainException('QUALITY_INSPECTION_NOT_DRAFT');
        }
    }

    /**
     * Proyek pemilik inspeksi, selalu diturunkan dari
     * RabItem.project_id (lookup item termasuk terarsip hanya
     * untuk membaca project_id itu; proyeknya sendiri wajib ada
     * tanpa trashed).
     */
    private function projectOfInspection(QualityInspection $inspection): Project
    {
        $item = RabItem::query()
            ->withoutGlobalScopes()
            ->find($inspection->rab_item_id);

        $projectId = $item !== null ? (int) $item->project_id : (int) $inspection->project_id;

        return $this->findProject($projectId);
    }

    private function findQualityInspection(int $qualityInspectionId): QualityInspection
    {
        return QualityInspection::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($qualityInspectionId);
    }

    /**
     * Ambil satu inspeksi terkunci untuk mutasi. Wajib dipanggil
     * di dalam DB::transaction.
     */
    private function lockQualityInspection(int $qualityInspectionId): QualityInspection
    {
        /** @var QualityInspection */
        return QualityInspection::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($qualityInspectionId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak proyek terarsip (ModelNotFound).
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada inspeksi mutu.');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * inspeksi dengan aktor eksplisit, dalam runWith scope
     * inspeksi (pola MaterialApprovalService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(QualityInspection $inspection, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $inspection->company_id,
            $inspection->branch_id !== null ? (int) $inspection->branch_id : null,
            $actorId,
            function () use ($inspection, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    QualityInspection::class,
                    (int) $inspection->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau
     * string numerik polos); selain itu null.
     */
    private function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value
            && $value > 0 && $value <= (float) PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $id = (int) trim($value);

            return $id > 0 ? $id : null;
        }

        return null;
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
