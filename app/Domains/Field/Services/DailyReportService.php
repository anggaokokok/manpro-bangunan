<?php

namespace App\Domains\Field\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\EquipmentEntry;
use App\Domains\Field\Models\ManpowerEntry;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah laporan harian dan transisi
 * lifecycle-nya: Draft -> Submitted -> Locked.
 *
 * Laporan harian tidak memiliki approval chain di task ini
 * (approval menempel pada OpnamePeriod Task 4/5): service ini
 * tidak memanggil ApprovalService, tidak memakai nomor dokumen,
 * dan tidak memanggil PeriodLockService::ensureOpen kecuali
 * pada submit() — pembuatan Draft tidak memeriksa periode sama
 * sekali (titik periode plan: ensureOpen hanya pada posting,
 * yaitu submit laporan ini, submit opname, final approval).
 *
 * Urutan validasi create/updateDraft mengikuti Step 3 brief
 * secara harfiah (ruling K19): validasi hari (tanggal parse
 * ketat Y-m-d pola ScheduleService::parseDate, unique
 * `(project_id, report_date)` di antara record tidak terarsip,
 * format & keunikan `client_uuid`) -> validasi anak (manpower
 * XOR satu sumber usable, equipment usable + jam ketat) ->
 * guard proyek tidak Closed (`PROJECT_CLOSED`, sebelum tulis
 * apa pun) -> satu DB::transaction. Pemeriksaan scope strict
 * aktor terhadap proyek/header mendahului ketiganya (fail-closed
 * terhadap aktor luar scope).
 *
 * `client_uuid` hanya jalur sinkron Task 6 (form UI tidak
 * mengirimnya): bila terisi wajib berformat UUID dan belum
 * dipakai laporan lain se-company — pemeriksaan mencakup baris
 * terarsip (fail-closed), dan unique DB komposit
 * `(company_id, client_uuid)` (ruling K4) menjadi backstop.
 * Bukan unique global brief secara harfiah; penyesuaian K4
 * dinyatakan di laporan Task 1.
 *
 * submit hanya dari Draft (`DAILY_REPORT_NOT_DRAFT` selain itu):
 * ensureOpen(company, branch proyek, proyek, report_date)
 * dipanggil sebelum tulis, efek Submitted + submitted_at dan
 * tepat satu audit manual `submitted`. lockByApprovedProgress
 * hanya handler approval Task 5: dari Draft/Submitted -> Locked
 * + locked_at dengan satu audit manual `locked`; bila sudah
 * Locked operasi ini no-op tanpa audit kedua. Syarat
 * kondisional K2 (tidak ada lagi ProgressEntry Draft/Submitted
 * pada laporan) adalah keputusan handler Task 5 sebelum
 * memanggil method ini — ProgressEntry belum ada di task ini.
 *
 * Mutator updateDraft/submit konkuren-aman (pola
 * PurchaseRequestService): header dimuat ulang lockForUpdate di
 * dalam transaksi dan cek otoritatif (scope/Closed/status)
 * dijalankan ulang pada instance terkunci. Pembuatan/
 * penggantian baris anak adalah bagian dari pembuatan/
 * pengubahan draft header: audit generik baris ditekan sehingga
 * satu pembuatan/perubahan laporan tetap satu baris audit
 * header.
 */
class DailyReportService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly PeriodLockService $periodLockService,
    ) {}

    /**
     * Buat laporan harian Draft untuk proyek, termasuk seluruh
     * baris manpower/equipment awal.
     *
     * @param  array<string, mixed>  $data  Kunci: project_id,
     *                                      report_date, weather?, work_summary?, obstacles?,
     *                                      instructions?, manpower_entries?[], equipment_entries?[],
     *                                      client_uuid? (hanya sinkron Task 6)
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | DAILY_REPORT_DUPLICATE_DATE | MANPOWER_WORKER_NOT_USABLE | MANPOWER_SUBCONTRACTOR_NOT_USABLE | MANPOWER_DUPLICATE_WORKER | EQUIPMENT_NOT_USABLE
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila report_date/client_uuid/baris tidak valid
     */
    public function create(array $data, User $actor): DailyReport
    {
        $project = $this->resolveProjectForCreate($data, $actor);

        $reportDate = $this->resolveReportDate($data['report_date'] ?? null, $project, null);
        $clientUuid = $this->normalizeClientUuid($data['client_uuid'] ?? null, $project, null);
        $manpower = $this->resolveManpowerEntries($data['manpower_entries'] ?? null, $project);
        $equipment = $this->resolveEquipmentEntries($data['equipment_entries'] ?? null, $project);

        $this->assertProjectNotClosed($project);

        $attributes = [
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'report_date' => $reportDate,
            'status' => DailyReport::STATUS_DRAFT,
            'reported_by' => (int) $actor->getAuthIdentifier(),
            'weather' => $this->normalizeNullableText($data['weather'] ?? null),
            'work_summary' => $this->normalizeNullableText($data['work_summary'] ?? null),
            'obstacles' => $this->normalizeNullableText($data['obstacles'] ?? null),
            'instructions' => $this->normalizeNullableText($data['instructions'] ?? null),
            'submitted_at' => null,
            'locked_at' => null,
            'client_uuid' => $clientUuid,
        ];

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($attributes, $manpower, $equipment): DailyReport {
                return DB::transaction(static function () use ($attributes, $manpower, $equipment): DailyReport {
                    $report = DailyReport::create($attributes);

                    foreach ($manpower as $row) {
                        static::createManpowerEntry($report, $row);
                    }

                    foreach ($equipment as $row) {
                        static::createEquipmentEntry($report, $row);
                    }

                    return $report;
                });
            },
        );
    }

    /**
     * Ganti field hari (termasuk report_date bila kuncinya ada)
     * dan seluruh baris manpower/equipment laporan Draft dalam
     * satu transaksi. Proyek header tidak dapat diubah.
     * `client_uuid` yang sudah terisi tidak pernah dikirim form;
     * bila kuncinya ada dan terisi, nilai itu divalidasi ulang
     * terhadap laporan lain.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | DAILY_REPORT_NOT_DRAFT | DAILY_REPORT_DUPLICATE_DATE | MANPOWER_WORKER_NOT_USABLE | MANPOWER_SUBCONTRACTOR_NOT_USABLE | MANPOWER_DUPLICATE_WORKER | EQUIPMENT_NOT_USABLE
     * @throws ModelNotFoundException Bila header/proyek tidak ada/terarsip
     * @throws ValidationException Bila report_date/client_uuid/baris tidak valid
     */
    public function updateDraft(int $dailyReportId, array $data, User $actor): DailyReport
    {
        $report = $this->findDailyReport($dailyReportId);
        $this->assertWithinStrictScope($actor, $report);
        $project = $this->findProject((int) $report->project_id);
        $this->assertDraft($report);

        $reportDate = $this->resolveReportDate($data['report_date'] ?? null, $project, (int) $report->id);
        $clientUuidPresent = array_key_exists('client_uuid', $data)
            && $data['client_uuid'] !== null && $data['client_uuid'] !== '';
        $clientUuid = $clientUuidPresent
            ? $this->normalizeClientUuid($data['client_uuid'], $project, (int) $report->id)
            : $report->client_uuid;
        $manpower = $this->resolveManpowerEntries($data['manpower_entries'] ?? null, $project);
        $equipment = $this->resolveEquipmentEntries($data['equipment_entries'] ?? null, $project);

        $this->assertProjectNotClosed($project);

        $dayFields = ['weather', 'work_summary', 'obstacles', 'instructions'];

        return $this->companyContext->runWith(
            (int) $report->company_id,
            $report->branch_id !== null ? (int) $report->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($dailyReportId, $actor, $reportDate, $clientUuid, $manpower, $equipment, $data, $dayFields): DailyReport {
                return DB::transaction(function () use ($dailyReportId, $actor, $reportDate, $clientUuid, $manpower, $equipment, $data, $dayFields): DailyReport {
                    $locked = $this->lockDailyReport($dailyReportId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    $locked->report_date = $reportDate;
                    $locked->client_uuid = $clientUuid;

                    foreach ($dayFields as $field) {
                        if (array_key_exists($field, $data)) {
                            $locked->{$field} = $this->normalizeNullableText($data[$field]);
                        }
                    }

                    $locked->save();

                    foreach (['manpowerEntries', 'equipmentEntries'] as $relation) {
                        foreach ($locked->{$relation}()->get() as $oldRow) {
                            $oldRow->suppressNextAuditLog();
                            $oldRow->delete();
                        }
                    }

                    foreach ($manpower as $row) {
                        static::createManpowerEntry($locked, $row);
                    }

                    foreach ($equipment as $row) {
                        static::createEquipmentEntry($locked, $row);
                    }

                    return $locked;
                });
            },
        );
    }

    /**
     * Ajukan laporan: Draft -> Submitted (+submitted_at), tepat
     * satu baris audit manual event `submitted`. ensureOpen
     * untuk report_date dipanggil sebelum tulis apa pun; isi
     * laporan beku sesudah ini.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | DAILY_REPORT_NOT_DRAFT | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila header/proyek tidak ada/terarsip
     */
    public function submit(int $dailyReportId, User $actor): DailyReport
    {
        $report = $this->findDailyReport($dailyReportId);
        $this->assertWithinStrictScope($actor, $report);
        $project = $this->findProject((int) $report->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($report);

        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($dailyReportId, $actor, $actorId): DailyReport {
            $locked = $this->lockDailyReport($dailyReportId);
            $this->assertWithinStrictScope($actor, $locked);
            $lockedProject = $this->findProject((int) $locked->project_id);
            $this->assertProjectNotClosed($lockedProject);
            $this->assertDraft($locked);

            // ensureOpen(report_date) sebelum tulis: titik periode
            // hanya pada posting submit (bukan pada pembuatan Draft).
            $this->periodLockService->ensureOpen(
                (int) $lockedProject->company_id,
                $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                (int) $lockedProject->id,
                new DateTimeImmutable($locked->report_date->format('Y-m-d')),
            );

            $beforeStatus = (string) $locked->status;

            $locked->status = DailyReport::STATUS_SUBMITTED;
            $locked->submitted_at = now();
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'submitted', ['status' => $beforeStatus], [
                'status' => DailyReport::STATUS_SUBMITTED,
                'submitted_at' => $locked->submitted_at->format('Y-m-d H:i:s'),
            ], $actorId);

            return $locked;
        });
    }

    /**
     * Kunci laporan sesudah finalisasi approval progres (hanya
     * handler approval Task 5): muat terkunci, dari Draft atau
     * Submitted -> Locked + locked_at, tepat satu audit manual
     * `locked`. Jalur handler selalu dari Submitted, tetapi
     * method tidak meledak pada Draft. Bila sudah Locked,
     * operasi ini no-op untuk laporan ini (ruling K2; syarat
     * kondisional penuhnya keputusan handler Task 5).
     */
    public function lockByApprovedProgress(int $dailyReportId, int $actorId): void
    {
        DB::transaction(function () use ($dailyReportId, $actorId): void {
            $locked = $this->lockDailyReport($dailyReportId);

            if ($locked->status === DailyReport::STATUS_LOCKED) {
                return;
            }

            if ($locked->status !== DailyReport::STATUS_DRAFT
                && $locked->status !== DailyReport::STATUS_SUBMITTED) {
                return;
            }

            $beforeStatus = (string) $locked->status;

            $locked->status = DailyReport::STATUS_LOCKED;
            $locked->locked_at = now();
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'locked', ['status' => $beforeStatus], [
                'status' => DailyReport::STATUS_LOCKED,
                'locked_at' => $locked->locked_at->format('Y-m-d H:i:s'),
            ], $actorId);
        });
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

        $project = $this->findProject((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Validasi hari tanpa menulis apa pun: parse ketat Y-m-d,
     * lalu unique `(project_id, report_date)` di antara record
     * tidak terarsip (excludeId untuk updateDraft).
     *
     * @throws DomainException DAILY_REPORT_DUPLICATE_DATE
     * @throws ValidationException Bila report_date tidak berformat Y-m-d ketat
     */
    private function resolveReportDate(mixed $value, Project $project, ?int $excludeReportId): string
    {
        $reportDate = $this->parseDate($value, 'report_date');

        $duplicate = DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $project->id)
            ->whereDate('report_date', $reportDate)
            ->when($excludeReportId !== null, static fn ($query) => $query->whereKeyNot($excludeReportId))
            ->exists();

        if ($duplicate) {
            throw new DomainException('DAILY_REPORT_DUPLICATE_DATE');
        }

        return $reportDate;
    }

    /**
     * client_uuid sinkron: bila terisi wajib berformat UUID
     * kanonis dan belum dipakai laporan lain se-company
     * (termasuk baris terarsip — fail-closed; unique komposit DB
     * `(company_id, client_uuid)` per ruling K4 sebagai backstop).
     *
     * @throws ValidationException field client_uuid
     */
    private function normalizeClientUuid(mixed $value, Project $project, ?int $excludeReportId): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'client_uuid' => ['client_uuid harus berformat UUID.'],
            ]);
        }

        $trimmed = trim($value);

        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'client_uuid' => ['client_uuid harus berformat UUID.'],
            ]);
        }

        $normalized = strtolower($trimmed);

        $used = DailyReport::query()
            ->withoutGlobalScopes()
            ->where('company_id', (int) $project->company_id)
            ->where('client_uuid', $normalized)
            ->when($excludeReportId !== null, static fn ($query) => $query->whereKeyNot($excludeReportId))
            ->exists();

        if ($used) {
            throw ValidationException::withMessages([
                'client_uuid' => ['client_uuid sudah dipakai laporan lain.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Validasi penuh baris manpower tanpa menulis apa pun
     * (dipakai create dan updateDraft). Tepat satu sumber
     * terisi per baris; worker/subkon wajib usable terhadap
     * proyek; headcount worker dipaksa 1, subkon wajib integer
     * >= 1 (eksponen ditolak sebelum nilai dipakai); worker yang
     * sama dua kali dalam satu laporan ditolak.
     *
     * @return list<array{worker_id: ?int, subcontractor_id: ?int, headcount: int, trade: ?string, notes: ?string}>
     *
     * @throws DomainException MANPOWER_WORKER_NOT_USABLE | MANPOWER_SUBCONTRACTOR_NOT_USABLE | MANPOWER_DUPLICATE_WORKER
     * @throws ValidationException Bila sumber/headcount baris tidak valid
     */
    private function resolveManpowerEntries(mixed $rawEntries, Project $project): array
    {
        if ($rawEntries === null || $rawEntries === []) {
            return [];
        }

        if (! is_array($rawEntries)) {
            throw ValidationException::withMessages([
                'manpower_entries' => ['Baris manpower tidak valid.'],
            ]);
        }

        $entries = [];
        $seenWorkerIds = [];

        foreach (array_values($rawEntries) as $index => $rawEntry) {
            if (! is_array($rawEntry)) {
                throw ValidationException::withMessages([
                    "manpower_entries.{$index}" => ['Baris manpower tidak valid.'],
                ]);
            }

            $workerId = $rawEntry['worker_id'] ?? null;
            $subcontractorId = $rawEntry['subcontractor_id'] ?? null;
            $hasWorker = $workerId !== null && $workerId !== '';
            $hasSubcontractor = $subcontractorId !== null && $subcontractorId !== '';

            if ($hasWorker === $hasSubcontractor) {
                throw ValidationException::withMessages([
                    "manpower_entries.{$index}" => ['Baris manpower wajib terisi tepat satu sumber: worker atau subkontraktor.'],
                ]);
            }

            if ($hasWorker) {
                $worker = $this->resolveUsableWorker($workerId, $project);
                $headcount = $this->resolveWorkerHeadcount($rawEntry['headcount'] ?? null, "manpower_entries.{$index}.headcount");

                if (isset($seenWorkerIds[(int) $worker->id])) {
                    throw new DomainException('MANPOWER_DUPLICATE_WORKER');
                }

                $seenWorkerIds[(int) $worker->id] = true;

                $entries[] = [
                    'worker_id' => (int) $worker->id,
                    'subcontractor_id' => null,
                    'headcount' => $headcount,
                    'trade' => $this->normalizeNullableText($rawEntry['trade'] ?? null),
                    'notes' => $this->normalizeNullableText($rawEntry['notes'] ?? null),
                ];
            } else {
                $subcontractor = $this->resolveUsableSubcontractor($subcontractorId, $project);
                $headcount = $this->resolveSubcontractorHeadcount($rawEntry['headcount'] ?? null, "manpower_entries.{$index}.headcount");

                $entries[] = [
                    'worker_id' => null,
                    'subcontractor_id' => (int) $subcontractor->id,
                    'headcount' => $headcount,
                    'trade' => $this->normalizeNullableText($rawEntry['trade'] ?? null),
                    'notes' => $this->normalizeNullableText($rawEntry['notes'] ?? null),
                ];
            }
        }

        return $entries;
    }

    /**
     * Worker usable untuk baris baru: ditemukan tanpa trashed,
     * aktif, se-company dengan proyek, dan branch_id-nya null
     * atau sama dengan branch proyek.
     *
     * @throws DomainException MANPOWER_WORKER_NOT_USABLE
     */
    private function resolveUsableWorker(mixed $value, Project $project): Worker
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MANPOWER_WORKER_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak worker terarsip.
        $worker = Worker::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($worker === null
            || ! $worker->is_active
            || (int) $worker->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($worker->branch_id, $project)) {
            throw new DomainException('MANPOWER_WORKER_NOT_USABLE');
        }

        return $worker;
    }

    /**
     * Subkon usable untuk baris baru: pemeriksaan sama dengan
     * worker.
     *
     * @throws DomainException MANPOWER_SUBCONTRACTOR_NOT_USABLE
     */
    private function resolveUsableSubcontractor(mixed $value, Project $project): Subcontractor
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MANPOWER_SUBCONTRACTOR_NOT_USABLE');
        }

        $subcontractor = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($subcontractor === null
            || ! $subcontractor->is_active
            || (int) $subcontractor->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($subcontractor->branch_id, $project)) {
            throw new DomainException('MANPOWER_SUBCONTRACTOR_NOT_USABLE');
        }

        return $subcontractor;
    }

    /**
     * Kompatibilitas cabang brief: branch_id entitas master null
     * atau sama dengan branch proyek.
     */
    private function branchCompatible(mixed $entityBranchId, Project $project): bool
    {
        if ($entityBranchId === null) {
            return true;
        }

        $projectBranchId = $project->branch_id !== null ? (int) $project->branch_id : null;

        return (int) $entityBranchId === $projectBranchId;
    }

    /**
     * Headcount worker dipaksa 1: nilai absen/null berarti 1;
     * nilai terisi selain integer 1 ditolak (termasuk string
     * eksponen).
     *
     * @throws ValidationException field headcount baris
     */
    private function resolveWorkerHeadcount(mixed $value, string $field): int
    {
        if ($value === null || $value === '') {
            return 1;
        }

        $parsed = $this->parseStrictCount($value);

        if ($parsed !== 1) {
            throw ValidationException::withMessages([
                $field => ['Headcount pekerja individual wajib 1.'],
            ]);
        }

        return 1;
    }

    /**
     * Headcount subkon wajib integer >= 1 (eksponen ditolak).
     *
     * @throws ValidationException field headcount baris
     */
    private function resolveSubcontractorHeadcount(mixed $value, string $field): int
    {
        $parsed = $this->parseStrictCount($value);

        if ($parsed === null || $parsed < 1) {
            throw ValidationException::withMessages([
                $field => ['Headcount subkontraktor wajib bilangan bulat minimal 1.'],
            ]);
        }

        return $parsed;
    }

    /**
     * Parse hitungan bulat ketat: int diterima apa adanya,
     * string hanya digit (eksponen seperti '1e1' ditolak sebelum
     * bcmath/nilai apa pun dipakai), float integral diterima;
     * selain itu null (invalid).
     */
    private function parseStrictCount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value
            && $value <= (float) PHP_INT_MAX && $value >= (float) PHP_INT_MIN) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * Validasi penuh baris equipment tanpa menulis apa pun:
     * equipment usable dengan pemeriksaan yang sama dengan
     * manpower; operating_hours lolos regex desimal paling
     * banyak 2 digit desimal (eksponen ditolak sebelum bcmath),
     * dinormalisasi bcmath skala 2, > 0 dan <= 24.
     *
     * @return list<array{equipment_id: int, operating_hours: string, notes: ?string}>
     *
     * @throws DomainException EQUIPMENT_NOT_USABLE
     * @throws ValidationException Bila operating_hours tidak valid
     */
    private function resolveEquipmentEntries(mixed $rawEntries, Project $project): array
    {
        if ($rawEntries === null || $rawEntries === []) {
            return [];
        }

        if (! is_array($rawEntries)) {
            throw ValidationException::withMessages([
                'equipment_entries' => ['Baris equipment tidak valid.'],
            ]);
        }

        $entries = [];

        foreach (array_values($rawEntries) as $index => $rawEntry) {
            if (! is_array($rawEntry)) {
                throw ValidationException::withMessages([
                    "equipment_entries.{$index}" => ['Baris equipment tidak valid.'],
                ]);
            }

            $equipment = $this->resolveUsableEquipment($rawEntry['equipment_id'] ?? null, $project);

            $entries[] = [
                'equipment_id' => (int) $equipment->id,
                'operating_hours' => $this->requireOperatingHours(
                    $rawEntry['operating_hours'] ?? null,
                    "equipment_entries.{$index}.operating_hours",
                ),
                'notes' => $this->normalizeNullableText($rawEntry['notes'] ?? null),
            ];
        }

        return $entries;
    }

    /**
     * Equipment usable untuk baris baru: ditemukan tanpa
     * trashed, aktif, se-company dengan proyek, dan branch_id
     * null atau sama dengan branch proyek.
     *
     * @throws DomainException EQUIPMENT_NOT_USABLE
     */
    private function resolveUsableEquipment(mixed $value, Project $project): Equipment
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('EQUIPMENT_NOT_USABLE');
        }

        $equipment = Equipment::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($equipment === null
            || ! $equipment->is_active
            || (int) $equipment->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($equipment->branch_id, $project)) {
            throw new DomainException('EQUIPMENT_NOT_USABLE');
        }

        return $equipment;
    }

    /**
     * Jam operasi wajib desimal <= 2 digit desimal, > 0 dan
     * <= 24, dinormalisasi bcmath skala 2. String eksponen
     * ('1e1') ditolak regex sebelum bcadd dipanggil; nilai
     * dengan > 2 digit desimal ditolak, tidak dibulatkan diam.
     *
     * @throws ValidationException field operating_hours baris
     */
    private function requireOperatingHours(mixed $value, string $field): string
    {
        $invalid = static fn (): ValidationException => ValidationException::withMessages([
            $field => ['Jam operasi wajib lebih besar dari 0 dan paling banyak 24, dengan paling banyak 2 digit desimal.'],
        ]);

        if ($value === null || $value === '' || is_bool($value)) {
            throw $invalid();
        }

        if (is_int($value)) {
            $candidate = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                throw $invalid();
            }

            $candidate = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');

            if ($candidate === '' || $candidate === '-') {
                $candidate = '0';
            }
        } elseif (is_string($value)) {
            $candidate = trim($value);
        } else {
            throw $invalid();
        }

        if (preg_match('/^-?(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/', $candidate) !== 1) {
            throw $invalid();
        }

        $normalized = bcadd($candidate, '0', 2);

        if (bccomp($normalized, '0', 2) <= 0 || bccomp($normalized, '24.00', 2) > 0) {
            throw $invalid();
        }

        return $normalized;
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate:
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata (2026-02-30) ditolak, bukan rollover.
     *
     * @throws ValidationException field report_date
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
     * Tulis satu baris manpower milik header; audit generik
     * baris ditekan karena kelahiran baris adalah bagian
     * pembuatan/pengubahan draft header (pola transmittal/MRQ).
     *
     * @param  array{worker_id: ?int, subcontractor_id: ?int, headcount: int, trade: ?string, notes: ?string}  $row
     */
    private static function createManpowerEntry(DailyReport $report, array $row): void
    {
        $entry = new ManpowerEntry([
            'company_id' => (int) $report->company_id,
            'branch_id' => $report->branch_id !== null ? (int) $report->branch_id : null,
            'daily_report_id' => (int) $report->id,
            'worker_id' => $row['worker_id'],
            'subcontractor_id' => $row['subcontractor_id'],
            'headcount' => $row['headcount'],
            'trade' => $row['trade'],
            'notes' => $row['notes'],
        ]);
        $entry->suppressNextAuditLog();
        $entry->save();
    }

    /**
     * Tulis satu baris equipment milik header; audit generik
     * baris ditekan (pola createManpowerEntry).
     *
     * @param  array{equipment_id: int, operating_hours: string, notes: ?string}  $row
     */
    private static function createEquipmentEntry(DailyReport $report, array $row): void
    {
        $entry = new EquipmentEntry([
            'company_id' => (int) $report->company_id,
            'branch_id' => $report->branch_id !== null ? (int) $report->branch_id : null,
            'daily_report_id' => (int) $report->id,
            'equipment_id' => $row['equipment_id'],
            'operating_hours' => $row['operating_hours'],
            'notes' => $row['notes'],
        ]);
        $entry->suppressNextAuditLog();
        $entry->save();
    }

    /**
     * @throws DomainException DAILY_REPORT_NOT_DRAFT
     */
    private function assertDraft(DailyReport $report): void
    {
        if ($report->status !== DailyReport::STATUS_DRAFT) {
            throw new DomainException('DAILY_REPORT_NOT_DRAFT');
        }
    }

    private function findDailyReport(int $dailyReportId): DailyReport
    {
        return DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($dailyReportId);
    }

    /**
     * Ambil satu header terkunci untuk mutator konkuren-aman.
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockDailyReport(int $dailyReportId): DailyReport
    {
        /** @var DailyReport */
        return DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($dailyReportId);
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
            throw new AuthorizationException('Aktor berada di luar scope company/branch laporan harian.');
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
     * Tulis satu baris audit domain yang ter-scope
     * company/branch header dan beraktor $actorId, apa pun
     * CompanyContext pemanggil saat ini (pola transmittal/MRQ).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(DailyReport $report, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $report->company_id,
            $report->branch_id !== null ? (int) $report->branch_id : null,
            $actorId,
            function () use ($report, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    DailyReport::class,
                    (int) $report->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
