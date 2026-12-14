<?php

namespace App\Domains\HSE\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\Master\Models\User;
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
 * Satu-satunya pencatat toolbox meeting (Task 6 Tahap 6):
 * safety talk berkala atas satu proyek dengan catatan cek APD
 * sebagai field `ppe_check_notes` pada pertemuan ini —
 * terpisah dari gate mutu Task 1–4 (tidak menggerbang opname,
 * tidak membaca record lain, tanpa entitas APD/daftar hadir
 * terpisah).
 *
 * `create` adalah POSTING: memanggil
 * PeriodLockService::ensureOpen(meeting_date) sebelum tulis
 * di dalam satu transaksi (tidak ada Draft, tidak ada update/
 * follow-up pada entitas ini — record fakta selesai saat
 * dibuat). Pembuatan menghasilkan satu audit generik observer
 * `created` di dalam CompanyContext proyek.
 */
class ToolboxMeetingService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly PeriodLockService $periodLockService,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Catat satu toolbox meeting untuk satu proyek.
     * `led_by` kosong berarti aktor; bila diisi wajib user
     * se-company proyek (ValidationException field `led_by`).
     * `meeting_date` parse ketat Y-m-d; `topic` wajib
     * non-kosong sesudah trim (ValidationException field
     * `topic`). ensureOpen(meeting_date) berjalan sebelum
     * tulis.
     *
     * @param  array<string, mixed>  $data  project_id, meeting_date, topic, led_by?, notes?, ppe_check_notes?, attendees_notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila project_id/meeting_date/topic/led_by tidak valid
     */
    public function create(array $data, User $actor): ToolboxMeeting
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $meetingDate = $this->parseDate($data['meeting_date'] ?? null, 'meeting_date');
        $ledBy = $this->resolveAssignedUserId(
            $data['led_by'] ?? null,
            $project,
            $actor,
            'led_by',
            'Pemimpin toolbox meeting wajib pengguna se-company dengan proyek.',
        );
        $topic = $this->normalizeRequiredText(
            $data['topic'] ?? null,
            'topic',
            'Topik toolbox meeting wajib diisi.',
        );

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // ensureOpen sebelum tulis: toolbox meeting adalah
        // record fakta terposting pada meeting_date (tidak ada
        // Draft).
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            new DateTimeImmutable($meetingDate),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'meeting_date' => $meetingDate,
            'led_by' => $ledBy,
            'topic' => $topic,
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
            'ppe_check_notes' => $this->normalizeNullableText($data['ppe_check_notes'] ?? null),
            'attendees_notes' => $this->normalizeNullableText($data['attendees_notes'] ?? null),
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): ToolboxMeeting => DB::transaction(
                fn (): ToolboxMeeting => ToolboxMeeting::create($attributes),
            ),
        );
    }

    /**
     * Pemimpin toolbox (led_by): kosong berarti aktor; bila
     * terisi wajib menunjuk user se-company dengan proyek
     * (pola SafetyInspectionService::resolveAssignedUserId).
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

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada toolbox meeting.');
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
