<?php

namespace App\Domains\HSE\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\Incident;
use App\Domains\Master\Models\User;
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
 * Satu-satunya pencatat insiden K3 dan penyelesai tindak
 * lanjutnya (Task 5 Tahap 6): record keselamatan kerja atas
 * satu proyek, terpisah dari gate mutu Task 1–4 (tidak
 * menggerbang opname, tidak membaca record lain).
 * `incident_type`/`severity` TEKS BEBAS wajib — spec tidak
 * mengunci enum, validasi hanya non-kosong sesudah trim tanpa
 * enum karangan.
 *
 * `create` adalah POSTING: memanggil
 * PeriodLockService::ensureOpen(incident_date) sebelum tulis
 * di dalam satu transaksi (tidak ada Draft K3).
 * `completeFollowUp` adalah tindak lanjut administratif atas
 * tanggal yang sudah terposting — TANPA ensureOpen (keputusan
 * plan) — dan menghasilkan tepat satu audit manual
 * `follow_up_completed` (observer generik ditekan).
 *
 * Semua method aktor strict terhadap proyek + proyek tidak
 * Closed sebelum tulis apa pun. Pembuatan menghasilkan satu
 * audit generik observer `created` di dalam
 * CompanyContext proyek.
 */
class IncidentService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly PeriodLockService $periodLockService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Catat satu insiden keselamatan untuk satu proyek.
     * `reported_by` kosong berarti aktor; bila diisi wajib user
     * se-company proyek (ValidationException field
     * `reported_by`). `incident_type`/`severity`/`description`
     * wajib non-kosong sesudah trim (ValidationException field
     * bersangkutan, tanpa enum). ensureOpen(incident_date)
     * berjalan sebelum tulis.
     *
     * @param  array<string, mixed>  $data  project_id, incident_date, incident_type, severity, description, reported_by?, follow_up_notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila field wajib/tanggal/reported_by tidak valid
     */
    public function create(array $data, User $actor): Incident
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $incidentDate = $this->parseDate($data['incident_date'] ?? null, 'incident_date');
        $reportedBy = $this->resolveAssignedUserId(
            $data['reported_by'] ?? null,
            $project,
            $actor,
            'reported_by',
            'Pelapor insiden wajib pengguna se-company dengan proyek.',
        );

        $incidentType = $this->normalizeRequiredText(
            $data['incident_type'] ?? null,
            'incident_type',
            'Jenis insiden wajib diisi.',
        );
        $severity = $this->normalizeRequiredText(
            $data['severity'] ?? null,
            'severity',
            'Tingkat keparahan wajib diisi.',
        );
        $description = $this->normalizeRequiredText(
            $data['description'] ?? null,
            'description',
            'Deskripsi insiden wajib diisi.',
        );

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // ensureOpen sebelum tulis: insiden adalah record fakta
        // terposting pada incident_date (tidak ada Draft K3).
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            new DateTimeImmutable($incidentDate),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'incident_date' => $incidentDate,
            'reported_by' => $reportedBy,
            'incident_type' => $incidentType,
            'severity' => $severity,
            'description' => $description,
            'follow_up_notes' => $this->normalizeNullableText($data['follow_up_notes'] ?? null),
            'follow_up_completed_at' => null,
            'follow_up_completed_by' => null,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): Incident => DB::transaction(
                fn (): Incident => Incident::create($attributes),
            ),
        );
    }

    /**
     * Selesaikan tindak lanjut satu insiden. Record wajib belum
     * selesai; `follow_up_notes` bila terisi (non-kosong sesudah
     * trim) mengganti notes existing, bila kosong/absen notes
     * dipertahankan. Efek: `follow_up_completed_at = now()` +
     * `follow_up_completed_by` = aktor dan tepat satu audit
     * manual `follow_up_completed`. TANPA ensureOpen — tindak
     * lanjut administratif, bukan posting tanggal baru.
     *
     * @param  array<string, mixed>  $data  follow_up_notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek insiden
     * @throws DomainException PROJECT_CLOSED | INCIDENT_FOLLOW_UP_ALREADY_COMPLETED
     * @throws ModelNotFoundException Bila insiden/proyek tidak ada/terarsip
     */
    public function completeFollowUp(int $incidentId, array $data, User $actor): Incident
    {
        $incident = $this->findIncident($incidentId);
        $project = $this->findProject((int) $incident->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertFollowUpNotCompleted($incident);

        $newNotes = $this->normalizeNullableText($data['follow_up_notes'] ?? null);
        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($incidentId, $newNotes, $actor, $actorId): Incident {
                return DB::transaction(function () use ($incidentId, $newNotes, $actor, $actorId): Incident {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockIncident($incidentId);
                    $lockedProject = $this->findProject((int) $locked->project_id);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertFollowUpNotCompleted($locked);

                    $before = [
                        'follow_up_notes' => $locked->follow_up_notes,
                        'follow_up_completed_at' => null,
                        'follow_up_completed_by' => null,
                    ];

                    $locked->follow_up_completed_at = now();
                    $locked->follow_up_completed_by = $actorId;
                    if ($newNotes !== null) {
                        $locked->follow_up_notes = $newNotes;
                    }

                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'follow_up_completed', $before, [
                        'follow_up_notes' => $locked->follow_up_notes,
                        'follow_up_completed_at' => $locked->follow_up_completed_at->format('Y-m-d H:i:s'),
                        'follow_up_completed_by' => $actorId,
                    ], $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * User tertugaskan (reported_by): kosong berarti aktor;
     * bila terisi wajib menunjuk user se-company dengan proyek
     * (pola QualityInspectionService::resolveAssignedUserId).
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
     * Teks wajib non-kosong sesudah trim (teks bebas tanpa enum).
     *
     * @throws ValidationException field yang diberikan
     */
    private function normalizeRequiredText(mixed $value, string $field, string $message): string
    {
        if (is_string($value) || is_numeric($value)) {
            $trimmed = trim((string) $value);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => [$message],
        ]);
    }

    /**
     * @throws DomainException INCIDENT_FOLLOW_UP_ALREADY_COMPLETED
     */
    private function assertFollowUpNotCompleted(Incident $incident): void
    {
        if ($incident->follow_up_completed_at !== null) {
            throw new DomainException('INCIDENT_FOLLOW_UP_ALREADY_COMPLETED');
        }
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate:
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata (2026-02-30) ditolak, bukan rollover; eksponen
     * numerik ditolak oleh kegagalan parse.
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

    private function findIncident(int $incidentId): Incident
    {
        return Incident::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($incidentId);
    }

    /**
     * Ambil satu insiden terkunci untuk mutasi. Wajib dipanggil
     * di dalam DB::transaction.
     */
    private function lockIncident(int $incidentId): Incident
    {
        /** @var Incident */
        return Incident::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($incidentId);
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

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada insiden.');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope
     * company/branch insiden dengan aktor eksplisit, dalam
     * runWith scope insiden (pola
     * NonConformanceService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(Incident $incident, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $incident->company_id,
            $incident->branch_id !== null ? (int) $incident->branch_id : null,
            $actorId,
            function () use ($incident, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    Incident::class,
                    (int) $incident->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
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
