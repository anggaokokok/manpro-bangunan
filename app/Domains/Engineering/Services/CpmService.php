<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Engineering\Data\CpmResult;
use App\Domains\Engineering\Data\CpmTaskResult;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Mesin CPM (Critical Path Method) di atas ScheduleTask dan
 * ScheduleTaskDependency Tahap 2: forward pass, backward pass,
 * total float, lintasan kritis, dan deteksi siklus.
 *
 * calculate() adalah PERHITUNGAN READ-ONLY murni — pengecualian
 * sah dari kewajiban aktor (C-06): tanpa parameter aktor sesuai
 * signature yang dikunci, dan tidak menulis apa pun ke DB.
 * Hasil CPM tidak dipersist; ia turunan on-demand dari tanggal
 * rencana dan dependensi tersimpan, sehingga selalu konsisten
 * dengan data terbaru. Milestone bukan node CPM dan tidak
 * pernah dimuat di sini.
 *
 * Granularitas tanggal Y-m-d; durasi inklusif hari kalender
 * (end - start + 1, dihitung ulang dari tanggal — kolom
 * duration_days tersimpan diabaikan bila berbeda) dan tanpa
 * kalender kerja. Tanggal rencana awal task berfungsi sebagai
 * tanggal rilis: jaringan tidak dapat menarik task lebih awal
 * dari planned_start_date-nya. Semua perhitungan berjalan
 * dalam offset hari integer dari tanggal acuan (tanggal rilis
 * rencana paling awal) dan dikonversi kembali ke Y-m-d di
 * hasil.
 *
 * Fail-closed pada kasus yang tidak dispesifikasikan brief
 * (daripada diam-diam menghitung subset yang berubah makna):
 * task berstatus selain Planned di himpunan hitung ditolak,
 * rentang tanggal terbalik ditolak, tipe dependensi di luar
 * FS/SS/FF/SF ditolak. Pada hitung level proyek, dependensi
 * yang salah satu ujungnya di luar himpunan task hidup proyek
 * (predecessor/successor terarsip, hilang, atau lintas proyek)
 * ditolak, dan edge lintas-revisi (kedua rab_revision_id terisi
 * dan berbeda — keadaan yang dapat lahir lewat updateTask
 * sesudah dependensi dibuat, pointer Task 7) ditolak dengan
 * kode yang sama seperti ScheduleService::
 * SCHEDULE_DEPENDENCY_CROSS_REVISION. Pada hitung terfilter
 * revisi, brief secara eksplisit menetapkan filter: yang
 * dihitung hanya task dengan rab_revision_id itu beserta
 * dependensi di antara mereka, sehingga edge yang melintasi
 * batas filter memang di luar jaringan yang dihitung.
 */
class CpmService
{
    /**
     * Hitung CPM proyek, opsional hanya untuk task pada satu
     * RabRevision beserta dependensi di antara mereka.
     *
     * @throws DomainException SCHEDULE_NO_TASKS Bila tidak ada task dalam himpunan hitung
     * @throws DomainException SCHEDULE_TASK_CANCELLED Bila ada task berstatus selain Planned dalam himpunan hitung
     * @throws DomainException SCHEDULE_TASK_INVALID_DATES Bila planned_end_date lebih awal dari planned_start_date
     * @throws DomainException SCHEDULE_DEPENDENCY_TASK_MISSING Bila (hitung level proyek) ujung dependensi di luar himpunan task hidup proyek
     * @throws DomainException SCHEDULE_DEPENDENCY_CROSS_REVISION Bila (hitung level proyek) edge menghubungkan dua revisi berbeda yang sama-sama terisi
     * @throws DomainException SCHEDULE_DEPENDENCY_TYPE_INVALID Bila tipe dependensi dalam jaringan di luar FS/SS/FF/SF
     * @throws DomainException SCHEDULE_CYCLE_DETECTED Bila jaringan dependensi mengandung siklus
     */
    public function calculate(int $projectId, ?int $rabRevisionId = null): CpmResult
    {
        $tasks = $this->loadTasks($projectId, $rabRevisionId);

        if ($tasks->isEmpty()) {
            throw new DomainException('SCHEDULE_NO_TASKS');
        }

        [$taskById, $durationById, $releaseById, $referenceDate] = $this->taskMaps($tasks);

        $dependencies = $this->includedDependencies($projectId, $taskById, $rabRevisionId);

        [$earlyStart, $earlyFinish, $topologicalOrder] = $this->forwardPass(
            $taskById,
            $dependencies,
            $durationById,
            $releaseById,
        );

        [$lateStart, $lateFinish] = $this->backwardPass(
            $topologicalOrder,
            $dependencies,
            $durationById,
            $earlyFinish,
        );

        $results = $this->buildTaskResults(
            $taskById,
            $referenceDate,
            $earlyStart,
            $earlyFinish,
            $lateStart,
            $lateFinish,
        );

        $maxEarlyFinish = max($earlyFinish);
        $minEarlyStart = min($earlyStart);

        return new CpmResult(
            tasks: $results,
            criticalPathTaskIds: array_values(array_map(
                fn (CpmTaskResult $result): int => $result->taskId,
                array_filter($results, fn (CpmTaskResult $result): bool => $result->totalFloatDays === 0),
            )),
            projectFinishDate: $this->offsetToDate($referenceDate, $maxEarlyFinish),
            totalDurationDays: $maxEarlyFinish - $minEarlyStart + 1,
        );
    }

    /**
     * Task hidup proyek (terarsip dikecualikan oleh
     * whereNull deleted_at, pola lookup ScheduleService),
     * opsional hanya satu revisi RAB.
     *
     * @return Collection<int, ScheduleTask>
     */
    private function loadTasks(int $projectId, ?int $rabRevisionId): Collection
    {
        $query = ScheduleTask::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->orderBy('id');

        if ($rabRevisionId !== null) {
            $query->where('rab_revision_id', $rabRevisionId);
        }

        return $query->get();
    }

    /**
     * Tanggal rilis rencana paling awal; seluruh offset hari
     * dihitung dari tanggal ini.
     *
     * @param  Collection<int, ScheduleTask>  $tasks
     */
    private function referenceDate(Collection $tasks): string
    {
        $earliest = null;

        foreach ($tasks as $task) {
            $start = $this->dateString($task->planned_start_date);
            $earliest = $earliest === null || $start < $earliest ? $start : $earliest;
        }

        return (string) $earliest;
    }

    /**
     * Peta task, durasi inklusif dari tanggal, dan offset
     * rilis rencana per task, beserta tanggal acuan offset.
     *
     * @param  Collection<int, ScheduleTask>  $tasks
     * @return array{0: array<int, ScheduleTask>, 1: array<int, int>, 2: array<int, int>, 3: string}
     */
    private function taskMaps(Collection $tasks): array
    {
        $referenceDate = $this->referenceDate($tasks);
        $taskById = [];
        $durationById = [];
        $releaseById = [];

        foreach ($tasks as $task) {
            $this->assertTaskCalculable($task);
            $start = $this->dateString($task->planned_start_date);
            $end = $this->dateString($task->planned_end_date);
            $duration = $this->dayOffset($start, $end) + 1;

            if ($duration < 1) {
                throw new DomainException('SCHEDULE_TASK_INVALID_DATES');
            }

            $taskById[(int) $task->id] = $task;
            $durationById[(int) $task->id] = $duration;
            $releaseById[(int) $task->id] = $this->dayOffset($referenceDate, $start);
        }

        return [$taskById, $durationById, $releaseById, $referenceDate];
    }

    private function assertTaskCalculable(ScheduleTask $task): void
    {
        if ($task->status !== ScheduleTask::STATUS_PLANNED) {
            throw new DomainException('SCHEDULE_TASK_CANCELLED');
        }
    }

    /**
     * Dependensi jaringan hitung. Level proyek: semua
     * dependensi proyek, dengan guard fail-closed untuk
     * ujung di luar himpunan dan edge lintas-revisi.
     * Terfilter revisi: hanya dependensi dengan kedua ujung
     * di dalam himpunan (filter eksplisit brief).
     *
     * @param  array<int, ScheduleTask>  $taskById
     * @return list<ScheduleTaskDependency>
     */
    private function includedDependencies(int $projectId, array $taskById, ?int $rabRevisionId): array
    {
        $dependencies = ScheduleTaskDependency::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->orderBy('id')
            ->get();

        $included = [];

        foreach ($dependencies as $dependency) {
            $predecessorId = (int) $dependency->predecessor_task_id;
            $successorId = (int) $dependency->successor_task_id;
            $predecessorInSet = isset($taskById[$predecessorId]);
            $successorInSet = isset($taskById[$successorId]);

            if ($rabRevisionId === null) {
                if (! $predecessorInSet || ! $successorInSet) {
                    throw new DomainException('SCHEDULE_DEPENDENCY_TASK_MISSING');
                }

                $predecessorRevision = $taskById[$predecessorId]->rab_revision_id;
                $successorRevision = $taskById[$successorId]->rab_revision_id;

                if ($predecessorRevision !== null
                    && $successorRevision !== null
                    && (int) $predecessorRevision !== (int) $successorRevision) {
                    throw new DomainException('SCHEDULE_DEPENDENCY_CROSS_REVISION');
                }
            } elseif (! $predecessorInSet || ! $successorInSet) {
                continue;
            }

            if (! in_array($dependency->type, ScheduleTaskDependency::TYPES, true)) {
                throw new DomainException('SCHEDULE_DEPENDENCY_TYPE_INVALID');
            }

            $included[] = $dependency;
        }

        return $included;
    }

    /**
     * Forward pass Kahn: ES(task) adalah maksimum tanggal
     * rilis rencana dan seluruh batas bawah dependensi dari
     * predecessor yang sudah terproses; EF = ES + D - 1.
     * Task yang tidak pernah siap membentuk siklus.
     *
     * @param  array<int, ScheduleTask>  $taskById
     * @param  list<ScheduleTaskDependency>  $dependencies
     * @param  array<int, int>  $durationById
     * @param  array<int, int>  $releaseById
     * @return array{0: array<int, int>, 1: array<int, int>, 2: list<int>}
     */
    private function forwardPass(array $taskById, array $dependencies, array $durationById, array $releaseById): array
    {
        [$predecessorsBySuccessor, $successorsByPredecessor, $indegree] = $this->adjacency(array_keys($taskById), $dependencies);

        $ready = [];

        foreach ($indegree as $taskId => $degree) {
            if ($degree === 0) {
                $ready[] = $taskId;
            }
        }

        $earlyStart = [];
        $earlyFinish = [];
        $topologicalOrder = [];

        for ($index = 0; $index < count($ready); $index++) {
            $taskId = $ready[$index];
            $topologicalOrder[] = $taskId;

            $start = $releaseById[$taskId];

            foreach ($predecessorsBySuccessor[$taskId] as $dependency) {
                $start = max($start, $this->forwardLowerBound($dependency, $durationById, $earlyStart, $earlyFinish));
            }

            $earlyStart[$taskId] = $start;
            $earlyFinish[$taskId] = $start + $durationById[$taskId] - 1;

            foreach ($successorsByPredecessor[$taskId] as $dependency) {
                $successorId = (int) $dependency->successor_task_id;

                if (--$indegree[$successorId] === 0) {
                    $ready[] = $successorId;
                }
            }
        }

        if (count($topologicalOrder) < count($taskById)) {
            throw new DomainException('SCHEDULE_CYCLE_DETECTED');
        }

        return [$earlyStart, $earlyFinish, $topologicalOrder];
    }

    /**
     * Batas bawah ES successor dari satu dependensi
     * predecessor→successor (lag L, offset hari):
     * FS: ES_succ ≥ EF_pred + 1 + L; SS: ≥ ES_pred + L;
     * FF: ≥ EF_pred + L − D_succ + 1;
     * SF: ≥ ES_pred + L − D_succ + 1.
     *
     * @param  array<int, int>  $durationById
     * @param  array<int, int>  $earlyStart
     * @param  array<int, int>  $earlyFinish
     */
    private function forwardLowerBound(ScheduleTaskDependency $dependency, array $durationById, array $earlyStart, array $earlyFinish): int
    {
        $predecessorId = (int) $dependency->predecessor_task_id;
        $successorId = (int) $dependency->successor_task_id;
        $lag = (int) $dependency->lag_days;

        return match ($dependency->type) {
            ScheduleTaskDependency::TYPE_FS => $earlyFinish[$predecessorId] + 1 + $lag,
            ScheduleTaskDependency::TYPE_SS => $earlyStart[$predecessorId] + $lag,
            ScheduleTaskDependency::TYPE_FF => $earlyFinish[$predecessorId] + $lag - $durationById[$successorId] + 1,
            ScheduleTaskDependency::TYPE_SF => $earlyStart[$predecessorId] + $lag - $durationById[$successorId] + 1,
            default => throw new DomainException('SCHEDULE_DEPENDENCY_TYPE_INVALID'),
        };
    }

    /**
     * Backward pass dalam urutan topologis terbalik. Task
     * terminal (tanpa successor dalam jaringan) ber-LF =
     * maksimum EF seluruh task; task lain mengambil minimum
     * seluruh batas atas dari dependensinya. LS = LF − D + 1.
     *
     * @param  list<int>  $topologicalOrder
     * @param  list<ScheduleTaskDependency>  $dependencies
     * @param  array<int, int>  $durationById
     * @param  array<int, int>  $earlyFinish
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private function backwardPass(array $topologicalOrder, array $dependencies, array $durationById, array $earlyFinish): array
    {
        [, $successorsByPredecessor] = $this->adjacency($topologicalOrder, $dependencies);

        $maxEarlyFinish = max($earlyFinish);
        $lateStart = [];
        $lateFinish = [];

        foreach (array_reverse($topologicalOrder) as $taskId) {
            $successorDependencies = $successorsByPredecessor[$taskId] ?? [];

            if ($successorDependencies === []) {
                $lateFinish[$taskId] = $maxEarlyFinish;
            } else {
                $bound = null;

                foreach ($successorDependencies as $dependency) {
                    $candidate = $this->backwardUpperBound($dependency, $durationById, $lateStart, $lateFinish);
                    $bound = $bound === null ? $candidate : min($bound, $candidate);
                }

                $lateFinish[$taskId] = $bound;
            }

            $lateStart[$taskId] = $lateFinish[$taskId] - $durationById[$taskId] + 1;
        }

        return [$lateStart, $lateFinish];
    }

    /**
     * Batas atas LF predecessor dari satu dependensi
     * predecessor→successor (lag L, offset hari):
     * FS: LF_pred ≤ LS_succ − 1 − L;
     * SS: ≤ LS_succ − L + D_pred − 1;
     * FF: ≤ LF_succ − L; SF: ≤ LF_succ − L + D_pred − 1.
     *
     * @param  array<int, int>  $durationById
     * @param  array<int, int>  $lateStart
     * @param  array<int, int>  $lateFinish
     */
    private function backwardUpperBound(ScheduleTaskDependency $dependency, array $durationById, array $lateStart, array $lateFinish): int
    {
        $predecessorId = (int) $dependency->predecessor_task_id;
        $successorId = (int) $dependency->successor_task_id;
        $lag = (int) $dependency->lag_days;

        return match ($dependency->type) {
            ScheduleTaskDependency::TYPE_FS => $lateStart[$successorId] - 1 - $lag,
            ScheduleTaskDependency::TYPE_SS => $lateStart[$successorId] - $lag + $durationById[$predecessorId] - 1,
            ScheduleTaskDependency::TYPE_FF => $lateFinish[$successorId] - $lag,
            ScheduleTaskDependency::TYPE_SF => $lateFinish[$successorId] - $lag + $durationById[$predecessorId] - 1,
            default => throw new DomainException('SCHEDULE_DEPENDENCY_TYPE_INVALID'),
        };
    }

    /**
     * Pasangan adjacency jaringan: dependensi masuk per
     * successor, dependensi keluar per predecessor, dan
     * indegree Kahn per task.
     *
     * @param  list<int>  $taskIds
     * @param  list<ScheduleTaskDependency>  $dependencies
     * @return array{0: array<int, list<ScheduleTaskDependency>>, 1: array<int, list<ScheduleTaskDependency>>, 2: array<int, int>}
     */
    private function adjacency(array $taskIds, array $dependencies): array
    {
        $predecessorsBySuccessor = [];
        $successorsByPredecessor = [];
        $indegree = [];

        foreach ($taskIds as $taskId) {
            $predecessorsBySuccessor[$taskId] = [];
            $successorsByPredecessor[$taskId] = [];
            $indegree[$taskId] = 0;
        }

        foreach ($dependencies as $dependency) {
            $predecessorId = (int) $dependency->predecessor_task_id;
            $successorId = (int) $dependency->successor_task_id;
            $predecessorsBySuccessor[$successorId][] = $dependency;
            $successorsByPredecessor[$predecessorId][] = $dependency;
            $indegree[$successorId]++;
        }

        return [$predecessorsBySuccessor, $successorsByPredecessor, $indegree];
    }

    /**
     * DTO hasil terurut ES lalu code lalu id; float adalah
     * LS − ES apa adanya (tanpa clamp), kritis tepat pada 0.
     *
     * @param  array<int, ScheduleTask>  $taskById
     * @param  array<int, int>  $earlyStart
     * @param  array<int, int>  $earlyFinish
     * @param  array<int, int>  $lateStart
     * @param  array<int, int>  $lateFinish
     * @return list<CpmTaskResult>
     */
    private function buildTaskResults(
        array $taskById,
        string $referenceDate,
        array $earlyStart,
        array $earlyFinish,
        array $lateStart,
        array $lateFinish,
    ): array {
        $results = [];

        foreach ($taskById as $taskId => $task) {
            $float = $lateStart[$taskId] - $earlyStart[$taskId];

            $results[] = new CpmTaskResult(
                taskId: $taskId,
                code: (string) $task->code,
                earlyStart: $this->offsetToDate($referenceDate, $earlyStart[$taskId]),
                earlyFinish: $this->offsetToDate($referenceDate, $earlyFinish[$taskId]),
                lateStart: $this->offsetToDate($referenceDate, $lateStart[$taskId]),
                lateFinish: $this->offsetToDate($referenceDate, $lateFinish[$taskId]),
                totalFloatDays: $float,
                isCritical: $float === 0,
            );
        }

        usort($results, static function (CpmTaskResult $a, CpmTaskResult $b): int {
            $byStart = strcmp($a->earlyStart, $b->earlyStart);

            if ($byStart !== 0) {
                return $byStart;
            }

            $byCode = strcmp($a->code, $b->code);

            if ($byCode !== 0) {
                return $byCode;
            }

            return $a->taskId <=> $b->taskId;
        });

        return $results;
    }

    private function dateString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return (string) $value;
    }

    /**
     * Selisih hari bertanda $to − $from pada granularitas
     * tanggal Y-m-d.
     */
    private function dayOffset(string $from, string $to): int
    {
        $diff = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to));
        $days = (int) $diff->format('%a');

        return $diff->invert === 1 ? -$days : $days;
    }

    private function offsetToDate(string $referenceDate, int $offset): string
    {
        return (new DateTimeImmutable($referenceDate))
            ->modify(sprintf('%+d days', $offset))
            ->format('Y-m-d');
    }
}
