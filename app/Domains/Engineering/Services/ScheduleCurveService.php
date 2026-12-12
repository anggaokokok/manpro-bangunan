<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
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
 */
class ScheduleCurveService
{
    use ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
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
     * '0.0000' bila belum ada alokasi.
     *
     * Read-only murni tanpa aktor: pengecualian C-06 yang sah
     * sesuai signature brief (pola CpmService::calculate Task 8);
     * otorisasi ditegakkan pemanggil/resource, bukan di sini.
     */
    public function allocatedWeightForItem(int $rabItemId): string
    {
        return $this->sumAllocatedWeightForItem($rabItemId, null);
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
