<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah task jadwal, milestone, dan
 * dependensi antar-task Tahap 2.
 *
 * Semua method adalah mutasi sehingga wajib aktor eksplisit dan
 * memeriksa scope strict (withinScope) terhadap proyek/record
 * aktor sebelum tulis; permission adalah gerbang policy/
 * resource (pola RabRevisionService). Nilai company/branch/
 * project setiap baris selalu diturunkan dari proyek induknya,
 * bukan dari payload.
 *
 * Tanggal jadwal bergranularitas Y-m-d (bukan datetime) dan
 * diparse ketat; duration_days selalu diturunkan service
 * sebagai selisih hari inklusif end - start + 1 hari kalender.
 * Milestone adalah penanda tanggal biasa, bukan node CPM.
 *
 * Penugasan BARU (ruling arsip Task 4): revisi RAB, task
 * predecessor/successor, dan task milestone yang soft-deleted
 * tidak dapat dipakai untuk penugasan baru — lookup
 * mengecualikan trashed dan menolaknya sebelum tulis. Tautan
 * historis yang sudah ada tidak ikut dibatalkan: updateTask
 * tetap mengizinkan rab_revision_id yang sama persis dengan
 * tersimpan walau revisinya kini terarsip.
 *
 * Perubahan rab_revision_id yang efektif (termasuk ke null)
 * ditolak sebelum tulis bila task sudah punya dependensi yang
 * ujung lainnya ber-revisi terisi berbeda dari nilai baru
 * (SCHEDULE_DEPENDENCY_CROSS_REVISION) atau punya baris alokasi
 * bobot (SCHEDULE_ALLOCATION_CROSS_REVISION) — fix wave final
 * Paket C menutup loophole updateTask yang dicatat Task 7.
 * Task bersih tetap boleh ganti revisi.
 *
 * Proyek Closed read-only (fix wave final Paket D): semua titik
 * masuk mutasi service ini (createTask, updateTask,
 * createMilestone — service ini tidak punya updateMilestone,
 * addDependency, removeDependency) memanggil
 * AssertsProjectNotClosed terhadap proyek pemiliknya sebelum
 * tulis. Baca tidak berubah.
 *
 * Siklus dependensi sengaja TIDAK diperiksa di sini:
 * penolakan siklus adalah tanggung jawab CpmService (Task 8).
 * Mutasi dijalankan dalam runWith(scope proyek, aktor) agar
 * observer audit generik menulis actor_id/scope yang benar.
 */
class ScheduleService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat task Planned baru pada proyek, dengan duration_days
     * inklusif diturunkan dari pasangan tanggal rencana.
     * rab_revision_id bila terisi wajib revisi (tidak terarsip)
     * milik proyek yang sama; status revisi apa pun diterima —
     * brief Task 7 tidak membatasi status revisi untuk jadwal,
     * dan kurva-S Task 10 yang mensyaratkan revisi Approved.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException SCHEDULE_TASK_REVISION_CROSS_PROJECT Bila revisi bukan milik proyek yang sama (termasuk terarsip)
     * @throws ValidationException Bila field wajib kosong, tanggal tidak valid Y-m-d, end < start, status tak dikenal, atau code sudah dipakai pada proyek
     */
    public function createTask(int $projectId, array $data, User $actor): ScheduleTask
    {
        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $start = $this->parseDate($data['planned_start_date'] ?? null, 'planned_start_date');
        $end = $this->parseDate($data['planned_end_date'] ?? null, 'planned_end_date');
        $this->assertValidDateRange($start, $end);

        $attributes = [
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => $this->resolveRabRevisionIdForProject($data['rab_revision_id'] ?? null, $project),
            'code' => $this->requireText($data['code'] ?? null, 'code', 'Kode task wajib diisi.'),
            'name' => $this->requireText($data['name'] ?? null, 'name', 'Nama task wajib diisi.'),
            'description' => $this->nullableText($data['description'] ?? null),
            'planned_start_date' => $start,
            'planned_end_date' => $end,
            'duration_days' => $this->inclusiveDurationDays($start, $end),
            'status' => $this->resolveStatus($data['status'] ?? null, ScheduleTask::STATUS_PLANNED),
        ];

        return $this->companyContext->runWith(
            (int) $attributes['company_id'],
            $attributes['branch_id'],
            (int) $actor->getAuthIdentifier(),
            function () use ($attributes): ScheduleTask {
                return DB::transaction(function () use ($attributes): ScheduleTask {
                    $this->assertTaskCodeAvailable((int) $attributes['project_id'], (string) $attributes['code']);

                    return ScheduleTask::create($attributes);
                });
            },
        );
    }

    /**
     * Ubah sebagian task (hanya kunci yang ada di $data).
     * duration_days dihitung ulang dari tanggal efektif setiap
     * kali salah satu tanggal berubah dan menolak end < start.
     * rab_revision_id baru wajib revisi (tidak terarsip) milik
     * proyek task yang sama; nilai yang sama dengan tersimpan
     * adalah tautan historis dan tetap lolos.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict task
     * @throws DomainException SCHEDULE_TASK_REVISION_CROSS_PROJECT Bila revisi baru bukan milik proyek yang sama (termasuk terarsip)
     * @throws DomainException SCHEDULE_DEPENDENCY_CROSS_REVISION Bila perubahan revisi efektif bentrok dengan revisi ujung lain dependensi yang ada
     * @throws DomainException SCHEDULE_ALLOCATION_CROSS_REVISION Bila perubahan revisi efektif pada task yang sudah punya alokasi bobot
     * @throws ValidationException Bila field yang diubah kosong tidak valid, tanggal tidak valid Y-m-d, end < start, status tak dikenal, atau code sudah dipakai pada proyek
     */
    public function updateTask(int $taskId, array $data, User $actor): ScheduleTask
    {
        $task = $this->findTask($taskId);
        $this->assertWithinStrictScope($actor, $task);
        $project = $this->findProject((int) $task->project_id);
        $this->assertProjectNotClosed($project);

        $attributes = $this->resolveTaskUpdateAttributes($task, $project, $data);

        if (array_key_exists('rab_revision_id', $attributes)) {
            $this->assertRabRevisionChangeAllowed(
                $task,
                $attributes['rab_revision_id'] !== null ? (int) $attributes['rab_revision_id'] : null,
            );
        }

        return $this->companyContext->runWith(
            (int) $task->company_id,
            $task->branch_id !== null ? (int) $task->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($task, $attributes): ScheduleTask {
                return DB::transaction(function () use ($task, $attributes): ScheduleTask {
                    if (array_key_exists('code', $attributes)) {
                        $this->assertTaskCodeAvailable((int) $task->project_id, (string) $attributes['code'], (int) $task->id);
                    }

                    if ($attributes !== []) {
                        $task->update($attributes);
                    }

                    return $task->fresh() ?? $task;
                });
            },
        );
    }

    /**
     * Buat milestone penanda tanggal pada proyek, opsional
     * menempel pada satu task proyek yang sama. Task terarsip
     * tidak dapat menjadi penempelan baru (ruling arsip).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException SCHEDULE_MILESTONE_TASK_CROSS_PROJECT Bila task bukan milik proyek yang sama (termasuk terarsip)
     * @throws ValidationException Bila field wajib kosong, tanggal tidak valid Y-m-d, atau code sudah dipakai pada proyek
     */
    public function createMilestone(int $projectId, array $data, User $actor): ScheduleMilestone
    {
        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $taskId = null;

        if (array_key_exists('schedule_task_id', $data) && $data['schedule_task_id'] !== null && $data['schedule_task_id'] !== '') {
            $taskId = $this->resolveUsableTaskIdForProject((int) $data['schedule_task_id'], $project);
        }

        $attributes = [
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'schedule_task_id' => $taskId,
            'code' => $this->requireText($data['code'] ?? null, 'code', 'Kode milestone wajib diisi.'),
            'name' => $this->requireText($data['name'] ?? null, 'name', 'Nama milestone wajib diisi.'),
            'planned_date' => $this->parseDate($data['planned_date'] ?? null, 'planned_date'),
            'description' => $this->nullableText($data['description'] ?? null),
        ];

        return $this->companyContext->runWith(
            (int) $attributes['company_id'],
            $attributes['branch_id'],
            (int) $actor->getAuthIdentifier(),
            function () use ($attributes): ScheduleMilestone {
                return DB::transaction(function () use ($attributes): ScheduleMilestone {
                    $this->assertMilestoneCodeAvailable((int) $attributes['project_id'], (string) $attributes['code']);

                    return ScheduleMilestone::create($attributes);
                });
            },
        );
    }

    /**
     * Tambah dependensi successor terhadap predecessor. Kedua
     * task wajib tidak terarsip, satu proyek, dan se-scope
     * strict terhadap aktor; bila keduanya memiliki
     * rab_revision_id terisi, wajib sama. project/company/
     * branch baris dependensi diturunkan dari successor.
     * Siklus tidak diperiksa di sini (CPM Task 8).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict salah satu task
     * @throws DomainException SCHEDULE_DEPENDENCY_SELF | SCHEDULE_DEPENDENCY_CROSS_PROJECT | SCHEDULE_DEPENDENCY_CROSS_REVISION
     * @throws ValidationException Bila type di luar FS/SS/FF/SF, lag_days di luar -999..999, atau pasangan+type sudah ada
     */
    public function addDependency(int $successorTaskId, int $predecessorTaskId, string $type, int $lagDays, User $actor): ScheduleTaskDependency
    {
        $successor = $this->findTask($successorTaskId);
        $this->assertWithinStrictScope($actor, $successor);

        // Lookup predecessor tanpa tautan terarsip: task terarsip
        // tidak dapat menjadi predecessor baru (ruling arsip),
        // ditolak findTask sebelum tulis apa pun.
        $predecessor = $this->findTask($predecessorTaskId);

        if ($successorTaskId === $predecessorTaskId) {
            throw new DomainException('SCHEDULE_DEPENDENCY_SELF');
        }

        if ((int) $successor->project_id !== (int) $predecessor->project_id) {
            throw new DomainException('SCHEDULE_DEPENDENCY_CROSS_PROJECT');
        }

        if ($successor->rab_revision_id !== null
            && $predecessor->rab_revision_id !== null
            && (int) $successor->rab_revision_id !== (int) $predecessor->rab_revision_id) {
            throw new DomainException('SCHEDULE_DEPENDENCY_CROSS_REVISION');
        }

        $this->assertWithinStrictScope($actor, $predecessor);
        $this->assertProjectNotClosed($this->findProject((int) $successor->project_id));

        if (! in_array($type, ScheduleTaskDependency::TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => ['Tipe dependensi harus salah satu dari FS, SS, FF, SF.'],
            ]);
        }

        if ($lagDays < -999 || $lagDays > 999) {
            throw ValidationException::withMessages([
                'lag_days' => ['Lag dependensi harus antara -999 dan 999 hari.'],
            ]);
        }

        $attributes = [
            'company_id' => (int) $successor->company_id,
            'branch_id' => $successor->branch_id !== null ? (int) $successor->branch_id : null,
            'project_id' => (int) $successor->project_id,
            'predecessor_task_id' => $predecessorTaskId,
            'successor_task_id' => $successorTaskId,
            'type' => $type,
            'lag_days' => $lagDays,
        ];

        return $this->companyContext->runWith(
            (int) $attributes['company_id'],
            $attributes['branch_id'],
            (int) $actor->getAuthIdentifier(),
            function () use ($attributes): ScheduleTaskDependency {
                return DB::transaction(function () use ($attributes): ScheduleTaskDependency {
                    $this->assertDependencyPairAvailable(
                        (int) $attributes['predecessor_task_id'],
                        (int) $attributes['successor_task_id'],
                        (string) $attributes['type'],
                    );

                    return ScheduleTaskDependency::create($attributes);
                });
            },
        );
    }

    /**
     * Hapus satu dependensi. Baris dihapus fisik (bukan
     * soft-delete) agar pasangan+type yang sama bebas dibuat
     * ulang: unique (predecessor, successor, type) bersifat
     * permanen di DB termasuk baris terarsip (preseden
     * RabRevisionService::removeItem).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict dependensi
     */
    public function removeDependency(int $dependencyId, User $actor): void
    {
        $dependency = $this->findDependency($dependencyId);
        $this->assertWithinStrictScope($actor, $dependency);
        $this->assertProjectNotClosed($this->findProject((int) $dependency->project_id));

        $this->companyContext->runWith(
            (int) $dependency->company_id,
            $dependency->branch_id !== null ? (int) $dependency->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($dependency): void {
                DB::transaction(function () use ($dependency): void {
                    $dependency->forceDelete();
                });
            },
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveTaskUpdateAttributes(ScheduleTask $task, Project $project, array $data): array
    {
        $attributes = [];

        if (array_key_exists('code', $data)) {
            $attributes['code'] = $this->requireText($data['code'], 'code', 'Kode task wajib diisi.');
        }

        if (array_key_exists('name', $data)) {
            $attributes['name'] = $this->requireText($data['name'], 'name', 'Nama task wajib diisi.');
        }

        if (array_key_exists('description', $data)) {
            $attributes['description'] = $this->nullableText($data['description']);
        }

        $startChanged = array_key_exists('planned_start_date', $data);
        $endChanged = array_key_exists('planned_end_date', $data);

        if ($startChanged || $endChanged) {
            $start = $startChanged
                ? $this->parseDate($data['planned_start_date'], 'planned_start_date')
                : $task->planned_start_date->format('Y-m-d');
            $end = $endChanged
                ? $this->parseDate($data['planned_end_date'], 'planned_end_date')
                : $task->planned_end_date->format('Y-m-d');

            $this->assertValidDateRange($start, $end);

            $attributes['planned_start_date'] = $start;
            $attributes['planned_end_date'] = $end;
            $attributes['duration_days'] = $this->inclusiveDurationDays($start, $end);
        }

        if (array_key_exists('status', $data)) {
            $attributes['status'] = $this->resolveStatus($data['status'], null);
        }

        if (array_key_exists('rab_revision_id', $data)) {
            if ($data['rab_revision_id'] === null || $data['rab_revision_id'] === '') {
                $attributes['rab_revision_id'] = null;
            } elseif ((int) $data['rab_revision_id'] === (int) $task->rab_revision_id) {
                // Tautan historis yang sama: tetap lolos walau
                // revisinya kini terarsip (bukan penugasan baru).
                $attributes['rab_revision_id'] = (int) $data['rab_revision_id'];
            } else {
                $attributes['rab_revision_id'] = $this->resolveRabRevisionIdForProject($data['rab_revision_id'], $project);
            }
        }

        return $attributes;
    }

    /**
     * Guard perubahan revisi efektif pada updateTask (fix wave
     * final Paket C), dipanggil SEBELUM tulis apa pun: nilai yang
     * sama dengan tersimpan selalu lolos (tautan historis); nilai
     * baru yang berbeda (termasuk null) ditolak bila (i) ada
     * dependensi hidup di mana task ini salah satu ujungnya dan
     * revisi ujung lainnya terisi berbeda dari nilai baru, atau
     * (ii) task punya baris alokasi bobot hidup. Dependensi yang
     * dihapus sudah force-delete sehingga tidak ikut dihitung;
     * baris alokasi terarsip (soft-deleted) juga tidak dihitung
     * (live-set, pola ScheduleCurveService).
     *
     * @throws DomainException SCHEDULE_DEPENDENCY_CROSS_REVISION | SCHEDULE_ALLOCATION_CROSS_REVISION
     */
    private function assertRabRevisionChangeAllowed(ScheduleTask $task, ?int $newRevisionId): void
    {
        $currentRevisionId = $task->rab_revision_id !== null ? (int) $task->rab_revision_id : null;

        if ($newRevisionId === $currentRevisionId) {
            return;
        }

        $asSuccessor = ScheduleTaskDependency::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('successor_task_id', (int) $task->id)
            ->get();

        foreach ($asSuccessor as $dependency) {
            if ($this->otherTaskConflictsWithRevision((int) $dependency->predecessor_task_id, $newRevisionId)) {
                throw new DomainException('SCHEDULE_DEPENDENCY_CROSS_REVISION');
            }
        }

        $asPredecessor = ScheduleTaskDependency::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('predecessor_task_id', (int) $task->id)
            ->get();

        foreach ($asPredecessor as $dependency) {
            if ($this->otherTaskConflictsWithRevision((int) $dependency->successor_task_id, $newRevisionId)) {
                throw new DomainException('SCHEDULE_DEPENDENCY_CROSS_REVISION');
            }
        }

        $hasAllocation = ScheduleTaskRabAllocation::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('schedule_task_id', (int) $task->id)
            ->exists();

        if ($hasAllocation) {
            throw new DomainException('SCHEDULE_ALLOCATION_CROSS_REVISION');
        }
    }

    /**
     * Ujung lain konflik bila revisinya terisi dan berbeda dari
     * nilai baru (nilai baru null karenanya konflik dengan ujung
     * ber-revisi apa pun; ujung tanpa revisi tidak pernah konflik,
     * sejalan aturan addDependency).
     */
    private function otherTaskConflictsWithRevision(int $otherTaskId, ?int $newRevisionId): bool
    {
        // Tanpa filter deleted_at pada task ujung: dependensi
        // hidup ke task yang kini terarsip tetap konflik fail-closed.
        $other = ScheduleTask::query()
            ->withoutGlobalScopes()
            ->find($otherTaskId);

        return $other !== null
            && $other->rab_revision_id !== null
            && (int) $other->rab_revision_id !== $newRevisionId;
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: keputusan
        // scope diambil withinScope terhadap aktor eksplisit.
        // Proyek terarsip tidak dapat melahirkan jadwal baru.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function findTask(int $taskId): ScheduleTask
    {
        return ScheduleTask::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($taskId);
    }

    private function findDependency(int $dependencyId): ScheduleTaskDependency
    {
        return ScheduleTaskDependency::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($dependencyId);
    }

    /**
     * Revisi yang dapat dipakai untuk penugasan jadwal BARU:
     * tidak terarsip dan milik proyek yang sama.
     */
    private function resolveRabRevisionIdForProject(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $revision = RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($revision === null || (int) $revision->project_id !== (int) $project->id) {
            throw new DomainException('SCHEDULE_TASK_REVISION_CROSS_PROJECT');
        }

        return (int) $revision->id;
    }

    /**
     * Task yang dapat dipakai untuk penempelan milestone BARU:
     * tidak terarsip dan milik proyek yang sama.
     */
    private function resolveUsableTaskIdForProject(int $taskId, Project $project): int
    {
        $task = ScheduleTask::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($taskId);

        if ($task === null || (int) $task->project_id !== (int) $project->id) {
            throw new DomainException('SCHEDULE_MILESTONE_TASK_CROSS_PROJECT');
        }

        return (int) $task->id;
    }

    private function assertTaskCodeAvailable(int $projectId, string $code, ?int $ignoreTaskId = null): void
    {
        // Tanpa filter deleted_at: unique DB project_id + code
        // permanen termasuk baris terarsip, jadi pemeriksaan
        // harus melihat semua baris agar tidak 500 di DB.
        $query = ScheduleTask::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('code', $code);

        if ($ignoreTaskId !== null) {
            $query->where('id', '!=', $ignoreTaskId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => ['Kode task sudah dipakai pada proyek ini.'],
            ]);
        }
    }

    private function assertMilestoneCodeAvailable(int $projectId, string $code): void
    {
        $query = ScheduleMilestone::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('code', $code);

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => ['Kode milestone sudah dipakai pada proyek ini.'],
            ]);
        }
    }

    private function assertDependencyPairAvailable(int $predecessorTaskId, int $successorTaskId, string $type): void
    {
        $exists = ScheduleTaskDependency::query()
            ->withoutGlobalScopes()
            ->where('predecessor_task_id', $predecessorTaskId)
            ->where('successor_task_id', $successorTaskId)
            ->where('type', $type)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'predecessor_task_id' => ['Dependensi dengan pasangan dan tipe ini sudah ada.'],
            ]);
        }
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch jadwal.');
        }
    }

    private function assertValidDateRange(string $start, string $end): void
    {
        if ($end < $start) {
            throw ValidationException::withMessages([
                'planned_end_date' => ['Tanggal selesai rencana harus setelah atau sama dengan tanggal mulai.'],
            ]);
        }
    }

    /**
     * Parse ketat Y-m-d: string wajib persis format kanonis dan
     * tanggal kalender nyata (2026-02-30 ditolak, bukan rollover);
     * instance DateTime diterima sebagai nilai terformat ulang.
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

    private function inclusiveDurationDays(string $start, string $end): int
    {
        $days = (new DateTimeImmutable($start))
            ->diff(new DateTimeImmutable($end))
            ->format('%a');

        return (int) $days + 1;
    }

    private function resolveStatus(mixed $value, ?string $default): ?string
    {
        if ($value === null || $value === '') {
            if ($default !== null) {
                return $default;
            }

            throw ValidationException::withMessages([
                'status' => ['Status task tidak dikenal.'],
            ]);
        }

        $status = trim((string) $value);

        if (! in_array($status, ScheduleTask::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Status task harus Planned atau Cancelled.'],
            ]);
        }

        return $status;
    }

    private function requireText(mixed $value, string $field, string $message): string
    {
        if ($value === null || trim((string) $value) === '') {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        return trim((string) $value);
    }

    private function nullableText(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }
}
