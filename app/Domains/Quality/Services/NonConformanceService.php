<?php

namespace App\Domains\Quality\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use DateTimeImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penerbit, pelaku tindak lanjut koreksi, dan penutup
 * NCR (Task 3 Tahap 6): Open -> Closed. NCR DICATAT MANUAL oleh QC —
 * TIDAK ADA pembuatan otomatis dari hasil Rejected/Fail inspeksi
 * maupun Fail lab (spec §6f/§9.5 "dicatat"). Hasil gagal tetap
 * memblokir langsung lewat gate QualityInspection/LabTest, jadi NCR
 * yang lupa dibuat tidak membuka gate. Sebaliknya NCR Open memblokir
 * entry tertaut TANPA syarat flag (ruling C-1, bacaan Task 4 lewat
 * hasOpenForEntry). Status HANYA Open/Closed.
 *
 * Nomor `ncr` dialokasikan DocumentNumberService::next P-12:
 * seluruh validasi (termasuk ensureOpen reported_date) selesai
 * SEBELUM alokasi, dan alokasi terjadi di dalam runWith(scope proyek,
 * aktor) SEBELUM transaksi penulis — kegagalan validasi tidak
 * membakar nomor. Tutup juga mewajibkan ensureOpen(closed_date)
 * sebelum tulis dan menghasilkan tepat satu audit manual `closed`.
 *
 * Semua method mutasi memuat record proyek/item/entry/sumber tanpa
 * global scope (anti-trashed — arsip tidak untuk NCR baru), lalu
 * memeriksa aktor withinScope strict dan proyek tidak Closed sebelum
 * tulis apa pun. Proyek record selalu diturunkan dari
 * RabItem.project_id. Baca (hasOpenForEntry) murni tanpa aktor,
 * kueri tanpa global scope dan anti-trashed.
 */
class NonConformanceService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly DocumentNumberService $documentNumberService,
        private readonly PeriodLockService $periodLockService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Terbitkan NCR Open untuk satu RabItem. Sumber inspeksi/lab dan
     * entry spesifik OPSIONAL; bila diisi tervalidasi (tanpa trashed
     * dan rab_item_id sama). Nomor `ncr` dialokasikan P-12 sesudah
     * validasi penuh termasuk ensureOpen(reported_date).
     *
     * @param  array<string, mixed>  $data  rab_item_id, reported_date, description, progress_entry_id?, quality_inspection_id?, lab_test_id?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek RabItem
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | NONCONFORMANCE_RAB_ITEM_NOT_USABLE | NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH | NONCONFORMANCE_SOURCE_MISMATCH
     * @throws ModelNotFoundException Bila proyek RabItem tidak ada/terarsip
     * @throws ValidationException Bila reported_date/description tidak valid
     */
    public function create(array $data, User $actor): NonConformance
    {
        $resolved = $this->resolveCreateData($data, $actor);
        $project = $resolved['project'];
        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $reportedAt = new DateTimeImmutable($resolved['reported_date']);

        // ensureOpen adalah bagian validasi: periode Closed menolak
        // sebelum nomor dialokasikan.
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            $reportedAt,
        );

        // P-12: alokasi dalam runWith(scope proyek, aktor) dan SEBELUM
        // transaksi penulis. Kegagalan validasi di atas tidak membakar
        // nomor; nomor yang teralokasi tidak pernah dipakai ulang.
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'ncr',
                at: $reportedAt,
            ),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'number' => $number,
            'rab_item_id' => (int) $resolved['item']->id,
            'progress_entry_id' => $resolved['entry'] !== null ? (int) $resolved['entry']->id : null,
            'quality_inspection_id' => $resolved['inspection'] !== null ? (int) $resolved['inspection']->id : null,
            'lab_test_id' => $resolved['labTest'] !== null ? (int) $resolved['labTest']->id : null,
            'reported_date' => $resolved['reported_date'],
            'description' => $resolved['description'],
            'corrective_action' => null,
            'status' => NonConformance::STATUS_OPEN,
            'opened_by' => $actorId,
            'closed_by' => null,
            'closed_at' => null,
            'closed_date' => null,
            'closure_notes' => null,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): NonConformance => DB::transaction(
                fn (): NonConformance => NonConformance::create($attributes),
            ),
        );
    }

    /**
     * Tutup NCR Open dengan tindak lanjut koreksi. Wajib
     * `corrective_action` non-kosong sesudah trim dan `closed_date`
     * ketat Y-m-d; ensureOpen(closed_date) berjalan sebelum tulis.
     * Aktor strict + proyek tidak Closed (penutupan pada proyek
     * Closed ditolak — record tetap terbaca sebagai histori).
     * Efek terminal: status Closed + closed_by/closed_at/closed_date
     * dan tepat satu audit manual `closed` (observer generik ditekan).
     *
     * @param  array<string, mixed>  $data  corrective_action, closed_date, closure_notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek NCR
     * @throws DomainException NONCONFORMANCE_NOT_OPEN | PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila NCR/proyek tidak ada/terarsip
     * @throws ValidationException Bila corrective_action/closed_date tidak valid
     */
    public function close(int $nonConformanceId, array $data, User $actor): NonConformance
    {
        $nonConformance = $this->findNonConformance($nonConformanceId);
        $project = $this->projectOfNonConformance($nonConformance);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertNonConformanceOpen($nonConformance);

        $correctiveAction = $this->normalizeRequiredText(
            $data['corrective_action'] ?? null,
            'corrective_action',
            'Tindak lanjut koreksi wajib diisi.',
        );
        $closedDate = $this->parseDate($data['closed_date'] ?? null, 'closed_date');
        $closureNotes = array_key_exists('closure_notes', $data)
            ? $this->normalizeNullableText($data['closure_notes'])
            : $nonConformance->closure_notes;

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            new DateTimeImmutable($closedDate),
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($nonConformanceId, $correctiveAction, $closedDate, $closureNotes, $actor, $actorId): NonConformance {
                return DB::transaction(function () use ($nonConformanceId, $correctiveAction, $closedDate, $closureNotes, $actor, $actorId): NonConformance {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockNonConformance($nonConformanceId);
                    $lockedProject = $this->projectOfNonConformance($locked);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertNonConformanceOpen($locked);

                    $before = ['status' => (string) $locked->status];

                    $locked->status = NonConformance::STATUS_CLOSED;
                    $locked->corrective_action = $correctiveAction;
                    $locked->closed_date = $closedDate;
                    $locked->closed_by = $actorId;
                    $locked->closed_at = now();
                    $locked->closure_notes = $closureNotes;

                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'closed', $before, [
                        'status' => NonConformance::STATUS_CLOSED,
                        'corrective_action' => $correctiveAction,
                        'closed_date' => $closedDate,
                        'closed_by' => $actorId,
                        'closed_at' => $locked->closed_at->format('Y-m-d H:i:s'),
                        'closure_notes' => $closureNotes,
                    ], $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * Bacaan gate Task 4 — definisi covering Plan Tahap 6 persis
     * (sama dengan definisi
     * QualityInspectionService::gateResultForEntry dari Task 1 dan
     * LabTestService::gateResultForEntry dari Task 2 yang dikonsumsi
     * Task 4 tanpa penurunan ulang — ruling C-2):
     *
     * - Covering: NCR tanpa trashed dengan `rab_item_id` sama dengan
     *   entry DAN (`progress_entry_id IS NULL` atau sama dengan entry
     *   itu). Tanpa perbandingan tanggal apa pun.
     * - Status `Open` (konstanta NonConformance::STATUS_OPEN);
     *   record `Closed` atau terarsip tidak menjangkau.
     * - Blokir berlaku TANPA syarat flag RabItem (ruling C-1):
     *   item tak berflag tetap terblokir oleh NCR Open yang covering.
     *
     * Bacaan murni tanpa parameter aktor (pengecualian pola
     * gateAllowsWork): kueri tanpa global scope, anti-trashed.
     * Mengembalikan true bila ada SATU NCR Open yang covering.
     */
    public function hasOpenForEntry(ProgressEntry $entry): bool
    {
        return NonConformance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $entry->rab_item_id)
            ->where(static function ($query) use ($entry): void {
                $query->whereNull('progress_entry_id')
                    ->orWhere('progress_entry_id', (int) $entry->id);
            })
            ->where('status', NonConformance::STATUS_OPEN)
            ->exists();
    }

    /**
     * Bacaan gerbang penutupan proyek (Task 7 Tahap 8): benar bila ada
     * SATU NCR berstatus `Open` milik proyek itu dan tidak terarsip.
     * Bacaan murni tanpa parameter aktor (pola hasOpenForEntry):
     * kueri tanpa global scope, anti-trashed; otorisasi pemanggil
     * (scope strict terhadap proyek) ada di service penutupan.
     */
    public function hasOpenForProject(int $projectId): bool
    {
        return NonConformance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->where('status', NonConformance::STATUS_OPEN)
            ->exists();
    }

    /**
     * Validasi penuh tanpa menulis apa pun: item efektif -> proyek ->
     * scope strict -> proyek tidak Closed -> entry spesifik -> sumber
     * inspeksi/lab -> field skalar. TIDAK membaca flag RabItem dan
     * TIDAK memeriksa hasil sumber (sumber boleh Pass/Fail/Draft;
     * hanya usability + item yang sama yang diperiksa).
     *
     * @param  array<string, mixed>  $data
     * @return array{item: RabItem, project: Project, entry: ?ProgressEntry, inspection: ?QualityInspection, labTest: ?LabTest, reported_date: string, description: string}
     */
    private function resolveCreateData(array $data, User $actor): array
    {
        $item = $this->findRabItem($data['rab_item_id'] ?? null);
        $project = $this->findProject((int) $item->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        return [
            'item' => $item,
            'project' => $project,
            'entry' => $this->resolveProgressEntry($data['progress_entry_id'] ?? null, $item, $project),
            'inspection' => $this->resolveQualityInspection($data['quality_inspection_id'] ?? null, $item),
            'labTest' => $this->resolveLabTest($data['lab_test_id'] ?? null, $item),
            'reported_date' => $this->parseDate($data['reported_date'] ?? null, 'reported_date'),
            'description' => $this->normalizeRequiredText(
                $data['description'] ?? null,
                'description',
                'Deskripsi ketidaksesuaian wajib diisi.',
            ),
        ];
    }

    /**
     * @throws DomainException NONCONFORMANCE_RAB_ITEM_NOT_USABLE
     */
    private function findRabItem(mixed $value): RabItem
    {
        $itemId = $this->positiveId($value);
        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null) {
            throw new DomainException('NONCONFORMANCE_RAB_ITEM_NOT_USABLE');
        }

        return $item;
    }

    /**
     * @throws DomainException NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH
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
            throw new DomainException('NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH');
        }

        return $entry;
    }

    /**
     * Sumber inspeksi opsional: kosong menjadi null; bila terisi wajib
     * inspeksi tanpa trashed dengan rab_item_id sama dengan item.
     *
     * @throws DomainException NONCONFORMANCE_SOURCE_MISMATCH
     */
    private function resolveQualityInspection(mixed $value, RabItem $item): ?QualityInspection
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = $this->positiveId($value);
        $inspection = $id !== null
            ? QualityInspection::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($id)
            : null;

        if ($inspection === null || (int) $inspection->rab_item_id !== (int) $item->id) {
            throw new DomainException('NONCONFORMANCE_SOURCE_MISMATCH');
        }

        return $inspection;
    }

    /**
     * Sumber lab opsional: kosong menjadi null; bila terisi wajib uji
     * lab tanpa trashed dengan rab_item_id sama dengan item.
     *
     * @throws DomainException NONCONFORMANCE_SOURCE_MISMATCH
     */
    private function resolveLabTest(mixed $value, RabItem $item): ?LabTest
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = $this->positiveId($value);
        $labTest = $id !== null
            ? LabTest::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($id)
            : null;

        if ($labTest === null || (int) $labTest->rab_item_id !== (int) $item->id) {
            throw new DomainException('NONCONFORMANCE_SOURCE_MISMATCH');
        }

        return $labTest;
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
        if ($value instanceof \DateTimeInterface) {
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
     * Teks wajib non-kosong sesudah trim.
     *
     * @throws ValidationException field yang diberikan
     */
    private function normalizeRequiredText(mixed $value, string $field, string $message): string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => [$message],
        ]);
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
     * @throws DomainException NONCONFORMANCE_NOT_OPEN
     */
    private function assertNonConformanceOpen(NonConformance $nonConformance): void
    {
        if ($nonConformance->status !== NonConformance::STATUS_OPEN) {
            throw new DomainException('NONCONFORMANCE_NOT_OPEN');
        }
    }

    /**
     * Proyek pemilik NCR, selalu diturunkan dari
     * RabItem.project_id (lookup item termasuk terarsip hanya untuk
     * membaca project_id itu; proyeknya sendiri wajib ada tanpa
     * trashed).
     */
    private function projectOfNonConformance(NonConformance $nonConformance): Project
    {
        $item = RabItem::query()
            ->withoutGlobalScopes()
            ->find($nonConformance->rab_item_id);

        $projectId = $item !== null ? (int) $item->project_id : (int) $nonConformance->project_id;

        return $this->findProject($projectId);
    }

    private function findNonConformance(int $nonConformanceId): NonConformance
    {
        return NonConformance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($nonConformanceId);
    }

    /**
     * Ambil satu NCR terkunci untuk mutasi. Wajib dipanggil di dalam
     * DB::transaction.
     */
    private function lockNonConformance(int $nonConformanceId): NonConformance
    {
        /** @var NonConformance */
        return NonConformance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($nonConformanceId);
    }

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada NCR.');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch NCR
     * dengan aktor eksplisit, dalam runWith scope NCR (pola
     * LabTestService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(NonConformance $nonConformance, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $nonConformance->company_id,
            $nonConformance->branch_id !== null ? (int) $nonConformance->branch_id : null,
            $actorId,
            function () use ($nonConformance, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    NonConformance::class,
                    (int) $nonConformance->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau string
     * numerik polos); selain itu null.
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
}
