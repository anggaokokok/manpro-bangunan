<?php

namespace App\Domains\FieldHR\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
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
 * Satu-satunya pencatat/pengubah attendance per orang per
 * hari (Task 7 Tahap 6): entitas TERPISAH PENUH dari
 * ManpowerEntry (ruling C-6) — service ini tidak membaca
 * atau menulis `manpower_entries` dan tidak menurunkan apa
 * pun dari laporan harian; `daily_report_id` opsional murni
 * penelusuran (status laporan tidak diperiksa). Manpower
 * tetap menghitung yang hadir; attendance mencatat status
 * per orang termasuk Absent yang tidak terwakili manpower.
 *
 * Titik periode: attendance adalah record TERPOSTING (tidak
 * ada lifecycle Draft untuk absensi — pola posting C-7 Tahap
 * 4 hanya untuk entitas bertanggal yang diposting ini), jadi
 * `ensureOpen(work_date)` berjalan pada create DAN pada
 * tanggal hasil validasi di update, sebelum tulis apa pun,
 * sesudah validasi bentuk/penugasan. Leader: proyek Closed
 * menolak create/update baru (PROJECT_CLOSED).
 *
 * Anti-duplikat ditegakkan DI SINI sebagai otoritas (ruling
 * C-5): record lain tanpa trashed pada (proyek, tanggal) sama
 * dengan worker/subkon sama ditolak ATTENDANCE_DUPLICATE;
 * update mengecualikan diri sendiri. Unique DB komposit pada
 * migrasi hanya backstop. Edge sadar: baris ter-soft-delete
 * tetap menempati unique DB — tidak ada jalur soft-delete
 * attendance di plan.
 *
 * Pembuatan/perubahan menghasilkan satu audit generik
 * observer (`created`/`updated`) di dalam CompanyContext
 * proyek; `recorded_by` adalah aktor create dan tidak
 * berubah saat update.
 */
class AttendanceService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly PeriodLockService $periodLockService,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Catat satu attendance terposting untuk satu proyek.
     *
     * @param  array<string, mixed>  $data  project_id, work_date, status, worker_id?|subcontractor_id?, headcount?, trade?, daily_report_id?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException ATTENDANCE_WORKER_NOT_USABLE | ATTENDANCE_SUBCONTRACTOR_NOT_USABLE | ATTENDANCE_DAILY_REPORT_MISMATCH | ATTENDANCE_DUPLICATE | PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila work_date/status/source/headcount tidak valid
     */
    public function create(array $data, User $actor): Attendance
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $resolved = $this->resolveAttendance($data, $project, null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // ensureOpen(work_date) sebelum tulis: attendance
        // adalah record terposting (tidak ada Draft).
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            new DateTimeImmutable($resolved['work_date']),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'daily_report_id' => $resolved['daily_report_id'],
            'worker_id' => $resolved['worker_id'],
            'subcontractor_id' => $resolved['subcontractor_id'],
            'headcount' => $resolved['headcount'],
            'trade' => $resolved['trade'],
            'work_date' => $resolved['work_date'],
            'status' => $resolved['status'],
            'notes' => $resolved['notes'],
            'recorded_by' => $actorId,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): Attendance => DB::transaction(
                fn (): Attendance => Attendance::create($attributes),
            ),
        );
    }

    /**
     * Ubah satu attendance dengan validasi yang sama dengan
     * create (anti-duplikat mengecualikan diri sendiri);
     * `recorded_by` tidak berubah. `project_id` absen/kosong
     * berarti proyek existing dipertahankan; bila terisi,
     * proyek tujuan divalidasi ulang (scope strict + tidak
     * Closed). ensureOpen berjalan pada work_date hasil
     * validasi sebelum tulis.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict attendance/proyek tujuan
     * @throws DomainException ATTENDANCE_WORKER_NOT_USABLE | ATTENDANCE_SUBCONTRACTOR_NOT_USABLE | ATTENDANCE_DAILY_REPORT_MISMATCH | ATTENDANCE_DUPLICATE | PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila attendance/proyek tidak ada/terarsip
     * @throws ValidationException Bila work_date/status/source/headcount tidak valid
     */
    public function update(int $attendanceId, array $data, User $actor): Attendance
    {
        $record = $this->findAttendance($attendanceId);
        $this->assertWithinStrictScope($actor, $record);

        $projectIdValue = $data['project_id'] ?? null;
        $project = $projectIdValue !== null && $projectIdValue !== ''
            ? $this->findProjectForWrite($projectIdValue)
            : $this->findProject((int) $record->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $resolved = $this->resolveAttendance($data, $project, (int) $record->id);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // ensureOpen(tanggal hasil validasi) sebelum tulis.
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            new DateTimeImmutable($resolved['work_date']),
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($attendanceId, $actor, $resolved, $companyId, $branchId): Attendance {
                return DB::transaction(function () use ($attendanceId, $actor, $resolved, $companyId, $branchId): Attendance {
                    $locked = $this->lockAttendance($attendanceId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $resolved['project_id']));

                    $locked->company_id = $companyId;
                    $locked->branch_id = $branchId;
                    $locked->project_id = (int) $resolved['project_id'];
                    $locked->daily_report_id = $resolved['daily_report_id'];
                    $locked->worker_id = $resolved['worker_id'];
                    $locked->subcontractor_id = $resolved['subcontractor_id'];
                    $locked->headcount = $resolved['headcount'];
                    $locked->trade = $resolved['trade'];
                    $locked->work_date = $resolved['work_date'];
                    $locked->status = $resolved['status'];
                    $locked->notes = $resolved['notes'];
                    $locked->save();

                    return $locked;
                });
            },
        );
    }

    /**
     * Validasi penuh tanpa menulis apa pun (dipakai create
     * dan update): parse tanggal ketat -> status empat nilai
     * -> sumber tepat satu -> usability + headcount -> tautan
     * laporan -> anti-duplikat service.
     *
     * @param  array<string, mixed>  $data
     * @return array{project_id: int, daily_report_id: ?int, worker_id: ?int, subcontractor_id: ?int, headcount: int, trade: ?string, work_date: string, status: string, notes: ?string}
     *
     * @throws DomainException ATTENDANCE_WORKER_NOT_USABLE | ATTENDANCE_SUBCONTRACTOR_NOT_USABLE | ATTENDANCE_DAILY_REPORT_MISMATCH | ATTENDANCE_DUPLICATE
     * @throws ValidationException Bila work_date/status/source/headcount tidak valid
     */
    private function resolveAttendance(array $data, Project $project, ?int $excludeAttendanceId): array
    {
        $workDate = $this->parseDate($data['work_date'] ?? null, 'work_date');
        $status = $this->resolveStatus($data['status'] ?? null);

        $workerValue = $data['worker_id'] ?? null;
        $subcontractorValue = $data['subcontractor_id'] ?? null;
        $hasWorker = $workerValue !== null && $workerValue !== '';
        $hasSubcontractor = $subcontractorValue !== null && $subcontractorValue !== '';

        if ($hasWorker === $hasSubcontractor) {
            throw ValidationException::withMessages([
                'source' => ['Attendance wajib terisi tepat satu sumber: worker atau subkontraktor.'],
            ]);
        }

        if ($hasWorker) {
            $worker = $this->resolveUsableWorker($workerValue, $project);
            $headcount = $this->resolveWorkerHeadcount($data['headcount'] ?? null);
            $workerId = (int) $worker->id;
            $subcontractorId = null;
        } else {
            $subcontractor = $this->resolveUsableSubcontractor($subcontractorValue, $project);
            $headcount = $this->resolveSubcontractorHeadcount($data['headcount'] ?? null);
            $workerId = null;
            $subcontractorId = (int) $subcontractor->id;
        }

        $dailyReportId = $this->resolveDailyReportId($data['daily_report_id'] ?? null, $project, $workDate);

        $this->assertNotDuplicate($project, $workDate, $workerId, $subcontractorId, $excludeAttendanceId);

        return [
            'project_id' => (int) $project->id,
            'daily_report_id' => $dailyReportId,
            'worker_id' => $workerId,
            'subcontractor_id' => $subcontractorId,
            'headcount' => $headcount,
            'trade' => $this->normalizeNullableText($data['trade'] ?? null),
            'work_date' => $workDate,
            'status' => $status,
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
        ];
    }

    /**
     * @throws ValidationException field status
     */
    private function resolveStatus(mixed $value): string
    {
        $status = is_string($value) ? trim($value) : $value;

        if (in_array($status, [
            Attendance::STATUS_PRESENT,
            Attendance::STATUS_ABSENT,
            Attendance::STATUS_SICK,
            Attendance::STATUS_LEAVE,
        ], true)) {
            return $status;
        }

        throw ValidationException::withMessages([
            'status' => ['Status kehadiran wajib salah satu dari Present, Absent, Sick, Leave.'],
        ]);
    }

    /**
     * Worker usable untuk attendance baru: ditemukan tanpa
     * trashed, aktif, se-company dengan proyek, dan branch_id
     * null atau sama dengan branch proyek (pola
     * DailyReportService::resolveUsableWorker).
     *
     * @throws DomainException ATTENDANCE_WORKER_NOT_USABLE
     */
    private function resolveUsableWorker(mixed $value, Project $project): Worker
    {
        $workerId = $this->positiveId($value);

        if ($workerId === null) {
            throw new DomainException('ATTENDANCE_WORKER_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope,
        // jadi whereNull('deleted_at') eksplisit menolak
        // worker terarsip.
        $worker = Worker::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($workerId);

        if ($worker === null
            || ! $worker->is_active
            || (int) $worker->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($worker->branch_id, $project)) {
            throw new DomainException('ATTENDANCE_WORKER_NOT_USABLE');
        }

        return $worker;
    }

    /**
     * Subkon usable untuk attendance baru: pemeriksaan sama
     * dengan worker.
     *
     * @throws DomainException ATTENDANCE_SUBCONTRACTOR_NOT_USABLE
     */
    private function resolveUsableSubcontractor(mixed $value, Project $project): Subcontractor
    {
        $subcontractorId = $this->positiveId($value);

        if ($subcontractorId === null) {
            throw new DomainException('ATTENDANCE_SUBCONTRACTOR_NOT_USABLE');
        }

        $subcontractor = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($subcontractorId);

        if ($subcontractor === null
            || ! $subcontractor->is_active
            || (int) $subcontractor->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($subcontractor->branch_id, $project)) {
            throw new DomainException('ATTENDANCE_SUBCONTRACTOR_NOT_USABLE');
        }

        return $subcontractor;
    }

    /**
     * Kompatibilitas cabang brief: branch_id entitas master
     * null atau sama dengan branch proyek.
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
     * @throws ValidationException field headcount
     */
    private function resolveWorkerHeadcount(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 1;
        }

        if ($this->parseStrictCount($value) !== 1) {
            throw ValidationException::withMessages([
                'headcount' => ['Headcount pekerja individual wajib 1.'],
            ]);
        }

        return 1;
    }

    /**
     * Headcount subkon wajib integer >= 1 (kru — berlaku
     * untuk status apa pun termasuk Absent sebagai ukuran
     * kru yang dijadwalkan; eksponen ditolak).
     *
     * @throws ValidationException field headcount
     */
    private function resolveSubcontractorHeadcount(mixed $value): int
    {
        $parsed = $this->parseStrictCount($value);

        if ($parsed === null || $parsed < 1) {
            throw ValidationException::withMessages([
                'headcount' => ['Headcount subkontraktor wajib bilangan bulat minimal 1.'],
            ]);
        }

        return $parsed;
    }

    /**
     * Parse hitungan bulat ketat: int diterima apa adanya,
     * string hanya digit (eksponen seperti '1e1' ditolak),
     * float integral diterima; selain itu null (invalid).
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
     * Tautan laporan opsional murni penelusuran: bila terisi
     * wajib laporan tanpa trashed dengan project_id sama DAN
     * report_date = work_date. Status laporan (Draft/
     * Submitted/Locked) tidak diperiksa.
     *
     * @throws DomainException ATTENDANCE_DAILY_REPORT_MISMATCH
     */
    private function resolveDailyReportId(mixed $value, Project $project, string $workDate): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $reportId = $this->positiveId($value);
        $report = $reportId !== null
            ? DailyReport::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($reportId)
            : null;

        if ($report === null
            || (int) $report->project_id !== (int) $project->id
            || $report->report_date->format('Y-m-d') !== $workDate) {
            throw new DomainException('ATTENDANCE_DAILY_REPORT_MISMATCH');
        }

        return (int) $report->id;
    }

    /**
     * Anti-duplikat di service (otoritas, ruling C-5): record
     * lain tanpa trashed pada (proyek, tanggal) sama dengan
     * worker yang sama, atau dengan subkon yang sama, ditolak.
     * Update mengecualikan diri sendiri.
     *
     * @throws DomainException ATTENDANCE_DUPLICATE
     */
    private function assertNotDuplicate(Project $project, string $workDate, ?int $workerId, ?int $subcontractorId, ?int $excludeAttendanceId): void
    {
        $duplicate = Attendance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $project->id)
            ->whereDate('work_date', $workDate)
            ->when($workerId !== null, static fn ($query) => $query->where('worker_id', $workerId))
            ->when($subcontractorId !== null, static fn ($query) => $query->where('subcontractor_id', $subcontractorId))
            ->when($excludeAttendanceId !== null, static fn ($query) => $query->whereKeyNot($excludeAttendanceId))
            ->exists();

        if ($duplicate) {
            throw new DomainException('ATTENDANCE_DUPLICATE');
        }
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

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function findProjectForWrite(mixed $value): Project
    {
        $projectId = $this->positiveId($value);

        if ($projectId === null) {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib dipilih.'],
            ]);
        }

        return $this->findProject($projectId);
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

    private function findAttendance(int $attendanceId): Attendance
    {
        return Attendance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($attendanceId);
    }

    /**
     * Ambil satu attendance terkunci untuk mutator
     * konkuren-aman. Wajib dipanggil di dalam DB::transaction.
     */
    private function lockAttendance(int $attendanceId): Attendance
    {
        /** @var Attendance */
        return Attendance::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($attendanceId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch attendance.');
        }
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau
     * string numerik polos); selain itu null. String eksponen
     * (mis. '2.026e3') ditolak regex pola existing.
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
