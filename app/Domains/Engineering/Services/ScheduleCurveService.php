<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jembatan bobot RAB <-> jadwal Tahap 2: alokasi porsi bobot
 * RabItem ke ScheduleTask (Task 9; pembuatan kurva-S rencana
 * ditambahkan Task 10 pada service yang sama).
 *
 * Semua method MUTASI wajib aktor eksplisit dan memeriksa scope
 * strict (withinScope) terhadap proyek/record aktor sebelum
 * tulis; permission adalah gerbang policy/resource (pola
 * ScheduleService). Nilai company/branch/project setiap baris
 * alokasi selalu diturunkan dari task, bukan dari payload.
 *
 * Semantik yang dikunci:
 * - Task dan item wajib pada RabRevision yang sama (keduanya
 *   tidak null) dan pada proyek yang sama; duplikat pasangan
 *   (task, item) ditolak eksplisit di service sebelum tulis
 *   (unique DB hanya pengaman kedua). Total alokasi sebuah item
 *   tidak boleh melebihi bobot item (bcmath skala 4); pada
 *   update baris alokasi itu sendiri dikecualikan dari hitungan.
 * - Alokasi boleh dibuat pada revisi Draft maupun Approved
 *   (penjadwalan mendahului persetujuan adalah alur sah);
 *   pembuatan kurva Task 10 mensyaratkan revisi Approved.
 * - Bobot item Draft masih dapat bergerak SETELAH alokasi dibuat
 *   (recalculate Task 5): service ini sengaja tidak mengunci
 *   item yang sudah teralokasi. Kelengkapan alokasi (= bobot
 *   item persis) ditegakkan guard generate kurva-S Task 10,
 *   dan revisi Approved membekukan bobot (guard Draft Task 5).
 * - Penugasan BARU anti-arsip (ruling Task 4/5): task/item
 *   terarsip (soft-deleted) tidak dapat menjadi target
 *   addAllocation (lookup mengecualikan trashed). Update
 *   tidak membuat penugasan baru, jadi tautan historis ke
 *   task/item yang kini terarsip tetap dapat diubah bobotnya.
 * - Alokasi ke task Cancelled DITOLAK fail-closed pada add
 *   maupun update (SCHEDULE_ALLOCATION_TASK_CANCELLED):
 *   kurva-S hanya hidup dari live-set Planned (amendemen CPM
 *   Task 8), sehingga bobot pada task batal tidak pernah
 *   boleh bertambah/berubah. removeAllocation tetap boleh
 *   sebagai pembersihan baris existing dalam scope.
 * - Kurva-S rencana (Task 10) adalah snapshot per RabRevision:
 *   generateForRevision mensyaratkan revisi Approved dan
 *   alokasi live-set Planned setiap item lengkap sama persis
 *   dengan bobot itemnya, lalu menyebar bobot alokasi LINEAR
 *   per hari kalender atas tanggal RENCANA task (bukan
 *   tanggal CPM). Snapshot ditulis massal lewat query set
 *   dalam satu transaksi (regenerasi hanya menyentuh baris
 *   revisi itu sendiri) dan diaudit tepat satu baris
 *   curve_generated pada RabRevision — bukan satu audit per
 *   titik. curveForRevision adalah baca read-only murni tanpa
 *   aktor (pengecualian C-06, pola CpmService::calculate).
 * - Proyek Closed read-only (fix wave final Paket D): titik masuk
 *   mutasi addAllocation/updateAllocation/removeAllocation/
 *   generateForRevision memanggil AssertsProjectNotClosed
 *   terhadap proyek pemiliknya sebelum tulis; baca
 *   allocatedWeightForItem/curveForRevision tidak berubah.
 */
class ScheduleCurveService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Alokasikan porsi bobot item ke task (keduanya satu revisi
     * dan satu proyek, tidak terarsip, task berstatus Planned).
     * company/branch/project baris diturunkan dari task.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict task/item
     * @throws DomainException SCHEDULE_ALLOCATION_CROSS_REVISION | SCHEDULE_ALLOCATION_CROSS_PROJECT | SCHEDULE_ALLOCATION_TASK_CANCELLED | SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT
     * @throws ValidationException Bila bobot tidak numerik/<= 0 atau pasangan (task, item) sudah ada
     */
    public function addAllocation(int $taskId, int $rabItemId, string $allocatedWeightPercent, User $actor): ScheduleTaskRabAllocation
    {
        $task = $this->findTask($taskId);
        $this->assertWithinStrictScope($actor, $task);

        $item = $this->findItem($rabItemId);
        $this->assertSameRevisionAndProject($task, $item);
        $this->assertWithinStrictScope($actor, $item);
        $this->assertTaskPlanned($task);
        $this->assertProjectNotClosed($this->findProject((int) $task->project_id));

        $weight = $this->requirePositiveWeight($allocatedWeightPercent);
        $attributes = [
            'company_id' => (int) $task->company_id,
            'branch_id' => $task->branch_id !== null ? (int) $task->branch_id : null,
            'project_id' => (int) $task->project_id,
            'schedule_task_id' => (int) $task->id,
            'rab_item_id' => (int) $item->id,
            'allocated_weight_percent' => $weight,
        ];

        return $this->companyContext->runWith(
            (int) $attributes['company_id'],
            $attributes['branch_id'],
            (int) $actor->getAuthIdentifier(),
            function () use ($attributes, $item, $weight): ScheduleTaskRabAllocation {
                return DB::transaction(function () use ($attributes, $item, $weight): ScheduleTaskRabAllocation {
                    $this->assertAllocationPairAvailable(
                        (int) $attributes['schedule_task_id'],
                        (int) $attributes['rab_item_id'],
                    );
                    $this->assertAllocationTotalWithinItemWeight($item, $weight, null);

                    return ScheduleTaskRabAllocation::create($attributes);
                });
            },
        );
    }

    /**
     * Ubah bobot satu alokasi existing. Pasangan task/item tidak
     * berubah; konsistensi se-revisi/se-proyek dan status Planned
     * task diperiksa ulang fail-closed, dan total item dihitung
     * dengan MENGECUALIKAN baris alokasi ini sendiri.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict alokasi
     * @throws DomainException SCHEDULE_ALLOCATION_CROSS_REVISION | SCHEDULE_ALLOCATION_CROSS_PROJECT | SCHEDULE_ALLOCATION_TASK_CANCELLED | SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT
     * @throws ValidationException Bila bobot tidak numerik/<= 0
     */
    public function updateAllocation(int $allocationId, string $allocatedWeightPercent, User $actor): ScheduleTaskRabAllocation
    {
        $allocation = $this->findAllocation($allocationId);
        $this->assertWithinStrictScope($actor, $allocation);

        // Tautan historis: task/item boleh kini terarsip, tetapi
        // pasangan tetap wajib se-revisi/se-proyek dan task wajib
        // tetap Planned (fail-closed untuk task Cancelled).
        $task = $this->findHistoricalTask((int) $allocation->schedule_task_id);
        $item = $this->findHistoricalItem((int) $allocation->rab_item_id);
        $this->assertSameRevisionAndProject($task, $item);
        $this->assertTaskPlanned($task);
        $this->assertProjectNotClosed($this->findProject((int) $allocation->project_id));

        $weight = $this->requirePositiveWeight($allocatedWeightPercent);
        $excludeId = (int) $allocation->id;

        return $this->companyContext->runWith(
            (int) $allocation->company_id,
            $allocation->branch_id !== null ? (int) $allocation->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($allocation, $item, $weight, $excludeId): ScheduleTaskRabAllocation {
                return DB::transaction(function () use ($allocation, $item, $weight, $excludeId): ScheduleTaskRabAllocation {
                    $this->assertAllocationTotalWithinItemWeight($item, $weight, $excludeId);
                    $allocation->update(['allocated_weight_percent' => $weight]);

                    return $allocation->fresh() ?? $allocation;
                });
            },
        );
    }

    /**
     * Hapus satu alokasi. Baris dihapus fisik (bukan soft-delete)
     * agar pasangan (task, item) yang sama bebas dialokasikan
     * ulang: unique pair bersifat permanen di DB termasuk baris
     * terarsip (preseden removeDependency/removeItem).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict alokasi
     */
    public function removeAllocation(int $allocationId, User $actor): void
    {
        $allocation = $this->findAllocation($allocationId);
        $this->assertWithinStrictScope($actor, $allocation);
        $this->assertProjectNotClosed($this->findProject((int) $allocation->project_id));

        $this->companyContext->runWith(
            (int) $allocation->company_id,
            $allocation->branch_id !== null ? (int) $allocation->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($allocation): void {
                DB::transaction(function () use ($allocation): void {
                    $allocation->forceDelete();
                });
            },
        );
    }

    /**
     * Jumlah seluruh alokasi sebuah item (bcmath skala 4),
     * '0.0000' bila belum ada alokasi. Termasuk alokasi yang
     * menempel pada task yang kini Cancelled/terarsip — kurva-S
     * memakai penjumlahan live-set Planned-nya sendiri (lihat
     * generateForRevision).
     *
     * Read-only murni tanpa aktor: pengecualian C-06 yang sah
     * sesuai signature brief (pola CpmService::calculate Task 8);
     * otorisasi ditegakkan pemanggil/resource, bukan di sini.
     */
    public function allocatedWeightForItem(int $rabItemId): string
    {
        return $this->sumAllocatedWeightForItem($rabItemId, null);
    }

    /**
     * Generate (atau regenerasi) snapshot kurva-S rencana milik
     * satu RabRevision: revisi wajib Approved dan alokasi setiap
     * item wajib lengkap sama persis dengan weight_percent item
     * (bcmath skala 4) — selain itu exception domain dan TIDAK ada
     * baris yang dibuat/ditimpa (fail-closed; snapshot lama utuh
     * karena seluruh penulisan dalam satu transaksi).
     *
     * Distribusi linear per hari kalender atas tanggal rencana
     * task (planned_start_date..planned_end_date inklusif):
     * kontribusi harian = bcdiv(bobot alokasi, durasi, 6); baris
     * dibuat untuk SETIAP tanggal dari tanggal rencana terawal
     * sampai terakhır di antara task teralokasi (tanggal tanpa
     * kontribusi: daily 0.000000, kumulatif tetap); residual
     * pemotongan 6dp ditambahkan pada baris tanggal terakhir
     * sehingga kumulatif terakhir persis 100.000000.
     *
     * Hanya alokasi pada task Planned yang tidak terarsip dan
     * masih tertaut ke revisi ini yang dihitung (live-set
     * Task 8): alokasi yang menempel pada task yang kemudian
     * Cancelled membuat kelengkapan gagal sampai alokasi itu
     * dihapus/dipindah — tidak dihitung diam-diam.
     * Regenerasi menghapus baris kurva revisi itu saja lewat
     * query set lalu menulis ulang dalam satu transaksi; baris
     * revisi lain tidak disentuh. Tepat satu baris audit manual
     * curve_generated pada RabRevision per generate.
     *
     * @return Collection<int, ScheduleCurvePoint> Titik kurva urut tanggal
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi
     * @throws DomainException RAB_REVISION_NOT_APPROVED Bila revisi bukan Approved; SCHEDULE_ALLOCATION_INCOMPLETE Bila alokasi live-set belum lengkap sama persis per item (termasuk total bobot revisi != 100.0000); SCHEDULE_TASK_INVALID_DATES Bila tanggal rencana task terbalik/kosong
     */
    public function generateForRevision(int $rabRevisionId, User $actor): Collection
    {
        $revision = $this->findRevision($rabRevisionId);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertApproved($revision);
        $this->assertProjectNotClosed($this->findProject((int) $revision->project_id));

        return $this->companyContext->runWith(
            (int) $revision->company_id,
            $revision->branch_id !== null ? (int) $revision->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($rabRevisionId, $actor): Collection {
                return DB::transaction(function () use ($rabRevisionId, $actor): Collection {
                    /** @var RabRevision $locked */
                    $locked = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->whereKey($rabRevisionId)
                        ->lockForUpdate()
                        ->firstOrFail();
                    $this->assertApproved($locked);

                    $rows = $this->buildCurveRows($locked);
                    $existingCount = ScheduleCurvePoint::query()
                        ->where('rab_revision_id', $rabRevisionId)
                        ->count();

                    // Query set (bukan per-record): satu-satunya penghapus
                    // sah snapshot — tidak memicu listener immutable.
                    ScheduleCurvePoint::query()
                        ->where('rab_revision_id', $rabRevisionId)
                        ->delete();

                    $now = now()->format('Y-m-d H:i:s');
                    $insertRows = [];

                    foreach ($rows as $row) {
                        $insertRows[] = [...$row, 'created_at' => $now, 'updated_at' => $now];
                    }

                    ScheduleCurvePoint::query()->insert($insertRows);

                    $this->auditLogger->log(
                        'curve_generated',
                        RabRevision::class,
                        $rabRevisionId,
                        ['point_count' => $existingCount],
                        [
                            'point_count' => count($rows),
                            'first_curve_date' => $rows[0]['curve_date'],
                            'last_curve_date' => $rows[count($rows) - 1]['curve_date'],
                            'cumulative_weight_percent' => '100.000000',
                        ],
                        (int) $actor->getAuthIdentifier(),
                    );

                    return $this->curveForRevision($rabRevisionId);
                });
            },
        );
    }

    /**
     * Titik kurva-S tersimpan milik satu revisi, urut tanggal.
     * Koleksi kosong bila kurva revisi itu belum pernah dibuat.
     *
     * Read-only murni tanpa aktor: pengecualian C-06 yang sah
     * sesuai signature brief (pola CpmService::calculate Task 8);
     * otorisasi ditegakkan pemanggil/resource, bukan di sini.
     *
     * @return Collection<int, ScheduleCurvePoint>
     */
    public function curveForRevision(int $rabRevisionId): Collection
    {
        return ScheduleCurvePoint::query()
            ->withoutGlobalScopes()
            ->where('rab_revision_id', $rabRevisionId)
            ->orderBy('curve_date')
            ->get();
    }

    /**
     * Susun baris snapshot kurva revisi dari alokasi live-set
     * (task Planned, tidak terarsip) atas tanggal rencana task.
     * Melempar SCHEDULE_ALLOCATION_INCOMPLETE sebelum baris
     * apa pun ditulis bila ada item yang alokasi live-set-nya
     * tidak sama persis dengan bobot item, atau total bobot
     * revisi bukan 100.0000.
     *
     * @return list<array{company_id: int, branch_id: int|null, project_id: int, rab_revision_id: int, curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>
     *
     * @throws DomainException SCHEDULE_ALLOCATION_INCOMPLETE | SCHEDULE_TASK_INVALID_DATES
     */
    private function buildCurveRows(RabRevision $revision): array
    {
        $items = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_revision_id', (int) $revision->id)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            throw new DomainException('SCHEDULE_ALLOCATION_INCOMPLETE');
        }

        $allocations = ScheduleTaskRabAllocation::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('rab_item_id', $items->modelKeys())
            ->get();

        $tasksById = ScheduleTask::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $allocations->pluck('schedule_task_id')->unique())
            ->get()
            ->keyBy('id');

        // Live-set kurva revisi ini: task Planned, tidak terarsip,
        // dan masih tertaut ke revisi ini (pointer rab_revision_id
        // task dapat berubah lewat updateTask sesudah alokasi
        // dibuat — task yang kini menunjuk revisi lain/null tidak
        // lagi bagian kurva revisi ini dan membuat kelengkapan
        // gagal, bukan dihitung diam-diam).
        $liveAllocations = $allocations->filter(
            static fn (ScheduleTaskRabAllocation $allocation): bool => isset($tasksById[(int) $allocation->schedule_task_id])
                && $tasksById[(int) $allocation->schedule_task_id]->status === ScheduleTask::STATUS_PLANNED
                && (int) $tasksById[(int) $allocation->schedule_task_id]->rab_revision_id === (int) $revision->id,
        );

        $this->assertLiveAllocationsComplete($items, $liveAllocations);

        return $this->distributeLinearDailyWeights($revision, $liveAllocations, $tasksById);
    }

    /**
     * @param  Collection<int, RabItem>  $items
     * @param  Collection<int, ScheduleTaskRabAllocation>  $liveAllocations
     *
     * @throws DomainException SCHEDULE_ALLOCATION_INCOMPLETE
     */
    private function assertLiveAllocationsComplete(Collection $items, Collection $liveAllocations): void
    {
        $liveByItem = [];

        foreach ($liveAllocations as $allocation) {
            $itemId = (int) $allocation->rab_item_id;
            $liveByItem[$itemId] = bcadd($liveByItem[$itemId] ?? '0.0000', bcadd((string) $allocation->allocated_weight_percent, '0', 4), 4);
        }

        $totalWeight = '0.0000';

        foreach ($items as $item) {
            $itemWeight = bcadd((string) $item->weight_percent, '0', 4);
            $totalWeight = bcadd($totalWeight, $itemWeight, 4);

            if (bccomp($liveByItem[(int) $item->id] ?? '0.0000', $itemWeight, 4) !== 0) {
                throw new DomainException('SCHEDULE_ALLOCATION_INCOMPLETE');
            }
        }

        if (bccomp($totalWeight, '100.0000', 4) !== 0) {
            throw new DomainException('SCHEDULE_ALLOCATION_INCOMPLETE');
        }
    }

    /**
     * Sebar bobot alokasi tiap task linear per hari kalender atas
     * tanggal rencana inklusif, lalu materialisasi satu baris per
     * tanggal pada rentang terawal..terakhır (tanggal tanpa
     * kontribusi: daily 0.000000). Residual pemotongan 6dp
     * ditambahkan pada baris tanggal terakhir.
     *
     * @param  Collection<int, ScheduleTaskRabAllocation>  $liveAllocations
     * @param  Collection<int|string, ScheduleTask>  $tasksById
     * @return list<array{company_id: int, branch_id: int|null, project_id: int, rab_revision_id: int, curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>
     *
     * @throws DomainException SCHEDULE_TASK_INVALID_DATES
     */
    private function distributeLinearDailyWeights(RabRevision $revision, Collection $liveAllocations, Collection $tasksById): array
    {
        $dailyByDate = [];
        $firstDate = null;
        $lastDate = null;

        foreach ($liveAllocations as $allocation) {
            $task = $tasksById[(int) $allocation->schedule_task_id];
            $start = $task->planned_start_date?->format('Y-m-d');
            $end = $task->planned_end_date?->format('Y-m-d');

            if ($start === null || $end === null) {
                throw new DomainException('SCHEDULE_TASK_INVALID_DATES');
            }

            $durationDays = $this->inclusiveDurationDays($start, $end);

            if ($durationDays < 1) {
                throw new DomainException('SCHEDULE_TASK_INVALID_DATES');
            }

            $daily = bcdiv(bcadd((string) $allocation->allocated_weight_percent, '0', 4), (string) $durationDays, 6);
            $firstDate = $firstDate === null || $start < $firstDate ? $start : $firstDate;
            $lastDate = $lastDate === null || $end > $lastDate ? $end : $lastDate;

            for ($offset = 0; $offset < $durationDays; $offset++) {
                $date = (new DateTimeImmutable($start))->modify(sprintf('%+d days', $offset))->format('Y-m-d');
                $dailyByDate[$date] = bcadd($dailyByDate[$date] ?? '0.000000', $daily, 6);
            }
        }

        $rows = [];
        $cumulative = '0.000000';
        $date = new DateTimeImmutable($firstDate);

        while (true) {
            $dateString = $date->format('Y-m-d');
            $daily = $dailyByDate[$dateString] ?? '0.000000';
            $cumulative = bcadd($cumulative, $daily, 6);
            $rows[] = [
                'company_id' => (int) $revision->company_id,
                'branch_id' => $revision->branch_id !== null ? (int) $revision->branch_id : null,
                'project_id' => (int) $revision->project_id,
                'rab_revision_id' => (int) $revision->id,
                'curve_date' => $dateString,
                'daily_weight_percent' => $daily,
                'cumulative_weight_percent' => $cumulative,
            ];

            if ($dateString === $lastDate) {
                break;
            }

            $date = $date->modify('+1 day');
        }

        // Total bobot revisi sudah dipastikan tepat 100.0000 oleh
        // assertLiveAllocationsComplete, jadi residualnya murni
        // pemotongan bcdiv skala 6.
        $residual = bcsub('100.000000', $cumulative, 6);
        $lastIndex = count($rows) - 1;
        $rows[$lastIndex]['daily_weight_percent'] = bcadd($rows[$lastIndex]['daily_weight_percent'], $residual, 6);
        $rows[$lastIndex]['cumulative_weight_percent'] = bcadd($rows[$lastIndex]['cumulative_weight_percent'], $residual, 6);

        return $rows;
    }

    private function inclusiveDurationDays(string $start, string $end): int
    {
        $diff = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end));
        $days = (int) $diff->format('%a');

        return ($diff->invert === 1 ? -$days : $days) + 1;
    }

    /**
     * @throws DomainException RAB_REVISION_NOT_APPROVED
     */
    private function assertApproved(RabRevision $revision): void
    {
        if ($revision->status !== RabRevision::STATUS_APPROVED) {
            throw new DomainException('RAB_REVISION_NOT_APPROVED');
        }
    }

    private function assertSameRevisionAndProject(ScheduleTask $task, RabItem $item): void
    {
        if ($task->rab_revision_id === null
            || $item->rab_revision_id === null
            || (int) $task->rab_revision_id !== (int) $item->rab_revision_id) {
            throw new DomainException('SCHEDULE_ALLOCATION_CROSS_REVISION');
        }

        if ((int) $task->project_id !== (int) $item->project_id) {
            throw new DomainException('SCHEDULE_ALLOCATION_CROSS_PROJECT');
        }
    }

    private function assertTaskPlanned(ScheduleTask $task): void
    {
        if ($task->status !== ScheduleTask::STATUS_PLANNED) {
            throw new DomainException('SCHEDULE_ALLOCATION_TASK_CANCELLED');
        }
    }

    private function assertAllocationPairAvailable(int $taskId, int $rabItemId): void
    {
        // Tanpa filter deleted_at: unique DB pair permanen
        // termasuk baris terarsip, jadi pemeriksaan harus melihat
        // semua baris agar tidak 500 di DB.
        $exists = ScheduleTaskRabAllocation::query()
            ->withoutGlobalScopes()
            ->where('schedule_task_id', $taskId)
            ->where('rab_item_id', $rabItemId)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'rab_item_id' => ['Alokasi untuk pasangan task dan item ini sudah ada.'],
            ]);
        }
    }

    private function assertAllocationTotalWithinItemWeight(RabItem $item, string $weight, ?int $excludeAllocationId): void
    {
        $totalAfter = bcadd($this->sumAllocatedWeightForItem((int) $item->id, $excludeAllocationId), $weight, 4);
        $itemWeight = bcadd((string) $item->weight_percent, '0', 4);

        if (bccomp($totalAfter, $itemWeight, 4) > 0) {
            throw new DomainException('SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT');
        }
    }

    private function sumAllocatedWeightForItem(int $rabItemId, ?int $excludeAllocationId): string
    {
        $allocations = ScheduleTaskRabAllocation::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', $rabItemId)
            ->get();

        $total = '0.0000';

        foreach ($allocations as $allocation) {
            if ($excludeAllocationId !== null && (int) $allocation->id === $excludeAllocationId) {
                continue;
            }

            $total = bcadd($total, bcadd((string) $allocation->allocated_weight_percent, '0', 4), 4);
        }

        return $total;
    }

    private function requirePositiveWeight(string $value): string
    {
        $trimmed = trim($value);

        // Regex desimal polos, bukan is_numeric: bcadd menolak
        // notasi saintifik ('1e2' lolos is_numeric tetapi melempar
        // ValueError di bcmath), jadi bentuk itu ditolak di sini.
        if (preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'allocated_weight_percent' => ['Bobot alokasi harus berupa angka.'],
            ]);
        }

        $normalized = bcadd($trimmed, '0', 4);

        if (bccomp($normalized, '0', 4) <= 0) {
            throw ValidationException::withMessages([
                'allocated_weight_percent' => ['Bobot alokasi harus lebih besar dari nol.'],
            ]);
        }

        return $normalized;
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: hanya
        // dibaca statusnya oleh AssertsProjectNotClosed.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function findRevision(int $revisionId): RabRevision
    {
        // Lookup tanpa global scope konteks ambient: keputusan
        // scope diambil withinScope terhadap aktor eksplisit.
        return RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($revisionId);
    }

    private function findTask(int $taskId): ScheduleTask
    {
        // Lookup tanpa global scope konteks ambient: keputusan
        // scope diambil withinScope terhadap aktor eksplisit.
        // Task terarsip tidak dapat menjadi target alokasi baru.
        return ScheduleTask::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($taskId);
    }

    private function findItem(int $rabItemId): RabItem
    {
        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($rabItemId);
    }

    private function findHistoricalTask(int $taskId): ScheduleTask
    {
        return ScheduleTask::query()
            ->withoutGlobalScopes()
            ->findOrFail($taskId);
    }

    private function findHistoricalItem(int $rabItemId): RabItem
    {
        return RabItem::query()
            ->withoutGlobalScopes()
            ->findOrFail($rabItemId);
    }

    private function findAllocation(int $allocationId): ScheduleTaskRabAllocation
    {
        return ScheduleTaskRabAllocation::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($allocationId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch alokasi jadwal.');
        }
    }
}
