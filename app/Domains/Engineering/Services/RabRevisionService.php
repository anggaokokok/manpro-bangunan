<?php

namespace App\Domains\Engineering\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah revisi RAB Draft dan item-itemnya.
 *
 * Semua mutasi item mensyaratkan revisi Draft dan scope strict
 * aktor terhadap revisi (withinScope); permission adalah gerbang
 * policy/resource (pola ProjectService/ContractService). Nilai
 * company/branch/project setiap baris selalu diturunkan dari
 * revisi induknya, bukan dari payload, dan setiap perubahan item
 * menghitung ulang bobot seluruh revisi dalam transaksi yang sama.
 *
 * Harga dari template AHSP memakai WorkItem::ahspUnitPrice() yang
 * sudah final-normalized (fix wave Tahap 1) — service ini tidak
 * menghitung ulang AHSP per baris. Nominal selalu diturunkan
 * volume x harga satuan (bcmath, tanpa float); tidak ada kolom
 * amount tersimpan.
 *
 * Penugasan BARU (ruling arsip Task 4): template WorkItem dan Unit
 * yang soft-deleted atau nonaktif tidak dapat dipakai membuat
 * RabItem baru — lookup mengecualikan trashed dan menolaknya dengan
 * exception scope domain yang sama seperti record lintas-scope.
 * RabItem existing yang templat/unitnya kemudian diarsipkan tidak
 * ikut dibatalkan: updateItem tetap mengizinkan nilai yang sama
 * persis dengan tersimpan (tautan historis), hanya nilai baru yang
 * wajib template/unit aktif se-scope.
 *
 * Proyek Closed read-only (fix wave final Paket D): semua titik
 * masuk mutasi publik service ini (createDraft, copyDraftFrom,
 * addItem/addItemFromWorkItem, updateItem, removeItem,
 * recalculateWeights publik, submitForApproval) memanggil
 * AssertsProjectNotClosed dan menolak PROJECT_CLOSED sebelum
 * tulis. Recalculate privat internal tidak digerbang ulang
 * (pemanggil internal sudah melewati guard titik masuknya).
 *
 * Mutasi dijalankan dalam runWith(scope revisi, aktor) agar
 * observer audit generik menulis actor_id/scope yang benar.
 * Transisi approval (Task 6) menulis tepat satu baris audit manual
 * per transisi bisnis (submitted/approved/rejected/superseded)
 * dengan observer generik ditekan pada instance yang sama.
 */
class RabRevisionService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly ApprovalService $approvalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Buat revisi Draft baru untuk proyek dengan nomor urut
     * berikutnya per proyek (maks + 1, dihitung di dalam transaksi
     * dengan proyek terkunci lockForUpdate). Kontrak opsional
     * adalah snapshot tautan saat revisi dibuat dan wajib kontrak
     * milik proyek yang sama.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException RAB_REVISION_CONTRACT_OUT_OF_SCOPE Bila kontrak bukan milik proyek yang sama (termasuk terarsip)
     * @throws ValidationException Bila judul kosong
     */
    public function createDraft(int $projectId, string $title, User $actor, ?int $contractId = null): RabRevision
    {
        $title = $this->requireText($title, 'title', 'Judul revisi RAB wajib diisi.');

        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $contractId = $contractId !== null
            ? $this->resolveContractIdForProject($project, $contractId)
            : null;

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $title, $contractId, $companyId, $branchId): RabRevision {
                return DB::transaction(function () use ($projectId, $title, $contractId, $companyId, $branchId): RabRevision {
                    // Proyek terkunci: dua pembuatan konkuren untuk
                    // proyek sama tidak dapat membaca maks yang sama.
                    Project::query()
                        ->withoutGlobalScopes()
                        ->whereKey($projectId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    /** @var int|string|null $maxNumber */
                    $maxNumber = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->where('project_id', $projectId)
                        ->max('revision_number');

                    return RabRevision::create([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'project_id' => $projectId,
                        'contract_id' => $contractId,
                        'revision_number' => (int) ($maxNumber ?? 0) + 1,
                        'title' => $title,
                        'status' => RabRevision::STATUS_DRAFT,
                    ]);
                });
            },
        );
    }

    /**
     * Tambah item manual pada revisi Draft. Unit wajib ada,
     * se-company dan kompatibel cabang dengan revisi, tidak
     * terarsip, dan aktif; currency_code bila diberikan wajib sama
     * dengan currency proyek (kosong mengikuti proyek). Bila
     * work_item_id diberikan, template divalidasi dengan aturan
     * yang sama seperti jalur template.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi
     * @throws DomainException RAB_REVISION_NOT_DRAFT | RAB_ITEM_UNIT_OUT_OF_SCOPE | RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE | RAB_ITEM_CURRENCY_MISMATCH
     * @throws ValidationException Bila field wajib kosong, volume/harga negatif, atau code sudah dipakai pada revisi
     */
    public function addItem(int $revisionId, array $data, User $actor): RabItem
    {
        $revision = $this->findRevision($revisionId);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertDraft($revision);
        $project = $this->findProject((int) $revision->project_id);
        $this->assertProjectNotClosed($project);

        if (! array_key_exists('unit_id', $data) || $data['unit_id'] === null || $data['unit_id'] === '') {
            throw ValidationException::withMessages([
                'unit_id' => ['Unit item wajib diisi.'],
            ]);
        }

        $unit = $this->findUsableUnit((int) $data['unit_id'], $revision);
        $currencyCode = $this->resolveItemCurrency($data['currency_code'] ?? null, $project);

        $workItemId = null;

        if (array_key_exists('work_item_id', $data) && $data['work_item_id'] !== null && $data['work_item_id'] !== '') {
            $workItem = $this->findUsableWorkItem((int) $data['work_item_id'], $revision);
            $this->assertWorkItemCurrency($workItem, $project);
            $workItemId = (int) $workItem->id;
        }

        return $this->persistNewItem($revision, [
            'work_item_id' => $workItemId,
            'code' => $this->requireText($data['code'] ?? null, 'code', 'Kode item wajib diisi.'),
            'name' => $this->requireText($data['name'] ?? null, 'name', 'Nama item wajib diisi.'),
            'specification' => $this->nullableText($data['specification'] ?? null),
            'unit_id' => (int) $unit->id,
            'volume' => $this->requireNonNegativeDecimal($data['volume'] ?? null, 'volume', 4, 'Volume item tidak boleh negatif.'),
            'unit_price' => $this->requireNonNegativeDecimal($data['unit_price'] ?? null, 'unit_price', 2, 'Harga satuan item tidak boleh negatif.'),
            'currency_code' => $currencyCode,
            'requires_shop_drawing' => $this->booleanValue($data['requires_shop_drawing'] ?? false),
            'requires_lab_test' => $this->booleanValue($data['requires_lab_test'] ?? false),
            'requires_qc_inspection' => $this->booleanValue($data['requires_qc_inspection'] ?? false),
        ], $actor);
    }

    /**
     * Tambah item dari template AHSP pada revisi Draft. unit_price
     * default = WorkItem::ahspUnitPrice() (final-normalized definisi
     * template, tidak dihitung ulang di sini); unit_id/name/
     * specification default dari template. code/volume wajib dari
     * $overrides. Override unit_price/unit_id/name/specification
     * bila diberikan menang atas default template.
     *
     * @param  array<string, mixed>  $overrides
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi
     * @throws DomainException RAB_REVISION_NOT_DRAFT | RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE | RAB_ITEM_UNIT_OUT_OF_SCOPE | RAB_ITEM_CURRENCY_MISMATCH
     * @throws ValidationException Bila code/volume kosong, volume/harga negatif, atau code sudah dipakai pada revisi
     */
    public function addItemFromWorkItem(int $revisionId, int $workItemId, array $overrides, User $actor): RabItem
    {
        $revision = $this->findRevision($revisionId);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertDraft($revision);
        $project = $this->findProject((int) $revision->project_id);
        $this->assertProjectNotClosed($project);

        $workItem = $this->findUsableWorkItem($workItemId, $revision);
        $this->assertWorkItemCurrency($workItem, $project);

        // Currency override pada jalur template juga wajib sama
        // dengan proyek; tanpa override item mengikuti currency
        // proyek (yang sudah dipastikan sama dengan template).
        $currencyCode = $this->resolveItemCurrency($overrides['currency_code'] ?? null, $project);

        $unitId = array_key_exists('unit_id', $overrides) && $overrides['unit_id'] !== null && $overrides['unit_id'] !== ''
            ? (int) $overrides['unit_id']
            : (int) $workItem->unit_id;
        $unit = $this->findUsableUnit($unitId, $revision);

        $unitPrice = array_key_exists('unit_price', $overrides) && $overrides['unit_price'] !== null && $overrides['unit_price'] !== ''
            ? $this->requireNonNegativeDecimal($overrides['unit_price'], 'unit_price', 2, 'Harga satuan item tidak boleh negatif.')
            : bcadd($workItem->ahspUnitPrice(), '0', 2);

        $name = array_key_exists('name', $overrides) && $overrides['name'] !== null && trim((string) $overrides['name']) !== ''
            ? trim((string) $overrides['name'])
            : $this->requireText($workItem->name ?? null, 'name', 'Nama item wajib diisi.');

        $specification = array_key_exists('specification', $overrides)
            ? $this->nullableText($overrides['specification'])
            : $this->nullableText($workItem->specification ?? null);

        return $this->persistNewItem($revision, [
            'work_item_id' => (int) $workItem->id,
            'code' => $this->requireText($overrides['code'] ?? null, 'code', 'Kode item wajib diisi.'),
            'name' => $name,
            'specification' => $specification,
            'unit_id' => (int) $unit->id,
            'volume' => $this->requireNonNegativeDecimal($overrides['volume'] ?? null, 'volume', 4, 'Volume item tidak boleh negatif.'),
            'unit_price' => $unitPrice,
            'currency_code' => $currencyCode,
            'requires_shop_drawing' => $this->booleanValue($overrides['requires_shop_drawing'] ?? false),
            'requires_lab_test' => $this->booleanValue($overrides['requires_lab_test'] ?? false),
            'requires_qc_inspection' => $this->booleanValue($overrides['requires_qc_inspection'] ?? false),
        ], $actor);
    }

    /**
     * Ubah sebagian item pada revisi Draft (hanya kunci yang ada di
     * $data). weight_percent tidak dapat diubah lewat method ini —
     * bobot hanya ditulis recalculate. Nilai unit/template yang
     * sama persis dengan tersimpan tetap lolos walau kini
     * terarsip/nonaktif (tautan historis); nilai baru wajib
     * template/unit aktif se-scope, dan currency_code bila
     * diberikan wajib sama dengan currency proyek.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi induk
     * @throws DomainException RAB_REVISION_NOT_DRAFT | RAB_ITEM_UNIT_OUT_OF_SCOPE | RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE | RAB_ITEM_CURRENCY_MISMATCH
     * @throws ValidationException Bila field yang diubah kosong tidak valid, volume/harga negatif, atau code sudah dipakai pada revisi
     */
    public function updateItem(int $rabItemId, array $data, User $actor): RabItem
    {
        $item = $this->findItem($rabItemId);
        $revision = $this->findRevision((int) $item->rab_revision_id);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertDraft($revision);
        $project = $this->findProject((int) $revision->project_id);
        $this->assertProjectNotClosed($project);

        $attributes = $this->resolveUpdateAttributes($item, $revision, $project, $data);

        $companyId = (int) $revision->company_id;
        $branchId = $revision->branch_id !== null ? (int) $revision->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($item, $revision, $attributes): RabItem {
                return DB::transaction(function () use ($item, $revision, $attributes): RabItem {
                    if (array_key_exists('code', $attributes)) {
                        $this->assertCodeAvailable((int) $revision->id, (string) $attributes['code'], (int) $item->id);
                    }

                    if ($attributes !== []) {
                        $item->update($attributes);
                    }

                    $this->recalculateWeightsForRevision($revision);

                    return $item->fresh() ?? $item;
                });
            },
        );
    }

    /**
     * Hapus satu item dari revisi Draft. Baris item dihapus fisik
     * (bukan soft-delete) agar code-nya bebas dipakai ulang dalam
     * revisi yang sama (unique rab_revision_id + code bersifat
     * permanen di DB); sisa item dihitung ulang bobotnya dalam
     * transaksi yang sama.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi induk
     * @throws DomainException RAB_REVISION_NOT_DRAFT
     */
    public function removeItem(int $rabItemId, User $actor): void
    {
        $item = $this->findItem($rabItemId);
        $revision = $this->findRevision((int) $item->rab_revision_id);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertDraft($revision);
        $this->assertProjectNotClosed($this->findProject((int) $revision->project_id));

        $companyId = (int) $revision->company_id;
        $branchId = $revision->branch_id !== null ? (int) $revision->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($item, $revision): void {
                DB::transaction(function () use ($item, $revision): void {
                    $item->forceDelete();
                    $this->recalculateWeightsForRevision($revision);
                });
            },
        );
    }

    /**
     * Hitung ulang bobot tersimpan seluruh item revisi Draft.
     *
     * Method ini MEMUTASI weight_percent, sehingga mengikuti
     * ruling C-06 (pengecualian tanpa aktor hanya untuk
     * perhitungan read-only murni) wajib menerima aktor eksplisit
     * dan memeriksa scope strict terhadap revisi, sama seperti
     * method mutasi lain di service ini. Jalur internal
     * add/update/remove/copyDraftFrom memanggil recalc privat
     * setelah guard mereka sendiri dalam transaksi yang sama.
     * Revisi non-Draft (beku) tidak dapat dihitung ulang bobotnya
     * lewat jalur ini.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi
     * @throws DomainException RAB_REVISION_NOT_DRAFT
     */
    public function recalculateWeights(int $revisionId, User $actor): RabRevision
    {
        $revision = $this->findRevision($revisionId);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertDraft($revision);
        $this->assertProjectNotClosed($this->findProject((int) $revision->project_id));

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $revision->company_id,
            $revision->branch_id !== null ? (int) $revision->branch_id : null,
            $actorId,
            function () use ($revision): RabRevision {
                DB::transaction(function () use ($revision): void {
                    $this->recalculateWeightsForRevision($revision);
                });

                return $revision->fresh() ?? $revision;
            },
        );
    }

    /**
     * Salin revisi Approved menjadi revisi Draft bernomor
     * berikutnya (dipakai VO Task 12): seluruh item disalin
     * (code/name/spec/unit/volume/price/flags/work_item_id/
     * currency), lalu bobot dihitung ulang. Alokasi jadwal tidak
     * ikut disalin — jadwal revisi baru disusun ulang.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi sumber
     * @throws DomainException RAB_REVISION_NOT_APPROVED
     */
    public function copyDraftFrom(int $sourceRevisionId, User $actor, ?string $title = null): RabRevision
    {
        $source = $this->findRevision($sourceRevisionId);
        $this->assertWithinStrictScope($actor, $source);
        $this->assertProjectNotClosed($this->findProject((int) $source->project_id));

        if ($source->status !== RabRevision::STATUS_APPROVED) {
            throw new DomainException('RAB_REVISION_NOT_APPROVED');
        }

        $effectiveTitle = $title !== null && trim($title) !== '' ? trim($title) : (string) $source->title;
        $projectId = (int) $source->project_id;
        $companyId = (int) $source->company_id;
        $branchId = $source->branch_id !== null ? (int) $source->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($source, $projectId, $effectiveTitle, $companyId, $branchId): RabRevision {
                return DB::transaction(function () use ($source, $projectId, $effectiveTitle, $companyId, $branchId): RabRevision {
                    Project::query()
                        ->withoutGlobalScopes()
                        ->whereKey($projectId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    /** @var int|string|null $maxNumber */
                    $maxNumber = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->where('project_id', $projectId)
                        ->max('revision_number');

                    $copy = RabRevision::create([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'project_id' => $projectId,
                        'contract_id' => $source->contract_id !== null ? (int) $source->contract_id : null,
                        'revision_number' => (int) ($maxNumber ?? 0) + 1,
                        'title' => $effectiveTitle,
                        'status' => RabRevision::STATUS_DRAFT,
                    ]);

                    foreach ($source->items()->get() as $sourceItem) {
                        RabItem::create([
                            'company_id' => $companyId,
                            'branch_id' => $branchId,
                            'project_id' => $projectId,
                            'rab_revision_id' => (int) $copy->id,
                            'work_item_id' => $sourceItem->work_item_id !== null ? (int) $sourceItem->work_item_id : null,
                            'code' => (string) $sourceItem->code,
                            'name' => (string) $sourceItem->name,
                            'specification' => $sourceItem->specification !== null ? (string) $sourceItem->specification : null,
                            'unit_id' => (int) $sourceItem->unit_id,
                            'volume' => bcadd((string) $sourceItem->volume, '0', 4),
                            'unit_price' => bcadd((string) $sourceItem->unit_price, '0', 2),
                            'currency_code' => (string) $sourceItem->currency_code,
                            'weight_percent' => '0.0000',
                            'requires_shop_drawing' => (bool) $sourceItem->requires_shop_drawing,
                            'requires_lab_test' => (bool) $sourceItem->requires_lab_test,
                            'requires_qc_inspection' => (bool) $sourceItem->requires_qc_inspection,
                        ]);
                    }

                    $this->recalculateWeightsForRevision($copy);

                    return $copy->fresh() ?? $copy;
                });
            },
        );
    }

    /**
     * Ajukan revisi untuk approval multi-subjek (subject_key
     * `rab_revision`).
     *
     * Revisi Draft/Rejected: validasi item (minimal 1 item; setiap
     * volume > 0 dan total > 0), transisi ke Submitted dengan satu
     * baris audit manual `submitted` (observer generik ditekan), dan
     * ApprovalService::submit dilakukan dalam SATU transaksi —
     * kegagalan resolusi chain (APPROVAL_CHAIN_NOT_CONFIGURED) atau
     * guard APPROVAL_ALREADY_PENDING membatalkan status dan audit.
     * Revisi Submitted didelegasikan langsung ke ApprovalService::
     * submit tanpa mengubah status (normalnya melempar
     * APPROVAL_ALREADY_PENDING). Approved/Superseded tidak dapat
     * diajukan ulang.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict revisi
     * @throws DomainException RAB_REVISION_EMPTY | RAB_REVISION_INVALID_ITEMS | RAB_REVISION_NOT_SUBMITTABLE | APPROVAL_CHAIN_NOT_CONFIGURED | APPROVAL_ALREADY_PENDING
     */
    public function submitForApproval(int $revisionId, User $actor): ApprovalRequest
    {
        $revision = $this->findRevision($revisionId);
        $this->assertWithinStrictScope($actor, $revision);
        $this->assertProjectNotClosed($this->findProject((int) $revision->project_id));

        if (in_array($revision->status, [RabRevision::STATUS_APPROVED, RabRevision::STATUS_SUPERSEDED], true)) {
            throw new DomainException('RAB_REVISION_NOT_SUBMITTABLE');
        }

        $actorId = (int) $actor->getAuthIdentifier();

        if ($revision->status === RabRevision::STATUS_SUBMITTED) {
            return $this->approvalService->submit(RabRevision::class, $revisionId, 'rab_revision', $actorId);
        }

        $companyId = (int) $revision->company_id;
        $branchId = $revision->branch_id !== null ? (int) $revision->branch_id : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($revisionId, $actorId): ApprovalRequest {
                return DB::transaction(function () use ($revisionId, $actorId): ApprovalRequest {
                    /** @var RabRevision $locked */
                    $locked = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->whereKey($revisionId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (in_array($locked->status, [RabRevision::STATUS_APPROVED, RabRevision::STATUS_SUPERSEDED], true)) {
                        throw new DomainException('RAB_REVISION_NOT_SUBMITTABLE');
                    }

                    if ($locked->status === RabRevision::STATUS_SUBMITTED) {
                        return $this->approvalService->submit(RabRevision::class, $revisionId, 'rab_revision', $actorId);
                    }

                    $this->assertSubmittableItems($locked);

                    $beforeStatus = (string) $locked->status;
                    $locked->status = RabRevision::STATUS_SUBMITTED;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'submitted', ['status' => $beforeStatus], [
                        'status' => RabRevision::STATUS_SUBMITTED,
                    ], $actorId);

                    return $this->approvalService->submit(RabRevision::class, $revisionId, 'rab_revision', $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi approval: revisi ini menjadi Approved (+approved_by,
     * approved_at, rejection_reason dikosongkan) dan setiap revisi
     * Approved lain pada proyek yang sama menjadi Superseded (hanya
     * status yang berubah) dalam transaksi yang sama — tepat satu
     * revisi Approved per proyek setiap saat. Satu baris audit manual
     * per transisi (`approved` pada revisi ini, `superseded` pada
     * tiap revisi lama); observer generik ditekan. Hanya dipanggil
     * handler approval, tidak oleh resource.
     *
     * @throws DomainException RAB_REVISION_NOT_SUBMITTED Bila status revisi bukan Submitted
     */
    public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void
    {
        $revision = $this->findRevision((int) $request->subject_id);

        $this->companyContext->runWith(
            (int) $revision->company_id,
            $revision->branch_id !== null ? (int) $revision->branch_id : null,
            $actorId,
            function () use ($request, $actorId): void {
                DB::transaction(function () use ($request, $actorId): void {
                    /** @var RabRevision $locked */
                    $locked = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->whereKey((int) $request->subject_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $this->assertSubmitted($locked);

                    $previousApproved = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('project_id', (int) $locked->project_id)
                        ->where('status', RabRevision::STATUS_APPROVED)
                        ->whereKeyNot((int) $locked->id)
                        ->lockForUpdate()
                        ->get();

                    foreach ($previousApproved as $previous) {
                        $previous->status = RabRevision::STATUS_SUPERSEDED;
                        $previous->suppressNextAuditLog();
                        $previous->save();

                        $this->writeAudit($previous, 'superseded', [
                            'status' => RabRevision::STATUS_APPROVED,
                        ], [
                            'status' => RabRevision::STATUS_SUPERSEDED,
                        ], $actorId, ['superseded_by_rab_revision_id' => (int) $locked->id]);
                    }

                    $approvedAt = now();
                    $locked->status = RabRevision::STATUS_APPROVED;
                    $locked->approved_by = $actorId;
                    $locked->approved_at = $approvedAt;
                    $locked->rejection_reason = null;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'approved', [
                        'status' => RabRevision::STATUS_SUBMITTED,
                    ], [
                        'status' => RabRevision::STATUS_APPROVED,
                        'approved_by' => $actorId,
                        'approved_at' => $approvedAt->format('Y-m-d H:i:s'),
                    ], $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi penolakan: revisi → Rejected dengan
     * rejection_reason tersimpan (semantik brief Task 6; ruling
     * koreksi Oscar pra-review menarik parafrase dispatch yang
     * menyebut Draft), satu baris audit manual `rejected`, observer
     * generik ditekan. Revisi Rejected dapat diajukan ulang lewat
     * submitForApproval. Hanya dipanggil handler approval.
     *
     * @throws DomainException RAB_REVISION_NOT_SUBMITTED Bila status revisi bukan Submitted
     * @throws ValidationException Bila alasan kosong
     */
    public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void
    {
        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $revision = $this->findRevision((int) $request->subject_id);

        $this->companyContext->runWith(
            (int) $revision->company_id,
            $revision->branch_id !== null ? (int) $revision->branch_id : null,
            $actorId,
            function () use ($request, $actorId, $trimmedReason): void {
                DB::transaction(function () use ($request, $actorId, $trimmedReason): void {
                    /** @var RabRevision $locked */
                    $locked = RabRevision::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->whereKey((int) $request->subject_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $this->assertSubmitted($locked);

                    $locked->status = RabRevision::STATUS_REJECTED;
                    $locked->rejection_reason = $trimmedReason;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'rejected', [
                        'status' => RabRevision::STATUS_SUBMITTED,
                    ], [
                        'status' => RabRevision::STATUS_REJECTED,
                        'rejection_reason' => $trimmedReason,
                    ], $actorId);
                });
            },
        );
    }

    /**
     * @throws DomainException RAB_REVISION_EMPTY Bila tidak ada item; RAB_REVISION_INVALID_ITEMS Bila volume item <= 0 atau total revisi <= 0
     */
    private function assertSubmittableItems(RabRevision $revision): void
    {
        $items = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_revision_id', (int) $revision->id)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            throw new DomainException('RAB_REVISION_EMPTY');
        }

        $total = '0.00';

        foreach ($items as $item) {
            if (bccomp(bcadd((string) $item->volume, '0', 4), '0', 4) <= 0) {
                throw new DomainException('RAB_REVISION_INVALID_ITEMS');
            }

            $total = bcadd($total, $item->computedAmount(), 2);
        }

        if (bccomp($total, '0', 2) <= 0) {
            throw new DomainException('RAB_REVISION_INVALID_ITEMS');
        }
    }

    /**
     * @throws DomainException RAB_REVISION_NOT_SUBMITTED Bila status revisi bukan Submitted
     */
    private function assertSubmitted(RabRevision $revision): void
    {
        if ($revision->status !== RabRevision::STATUS_SUBMITTED) {
            throw new DomainException('RAB_REVISION_NOT_SUBMITTED');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * revisi dengan aktor eksplisit, dalam runWith scope revisi
     * (pola DocumentAttachmentService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>|null  $context
     */
    private function writeAudit(RabRevision $revision, string $event, array $before, array $after, int $actorId, ?array $context = null): void
    {
        $this->companyContext->runWith(
            (int) $revision->company_id,
            $revision->branch_id !== null ? (int) $revision->branch_id : null,
            $actorId,
            function () use ($revision, $event, $before, $after, $actorId, $context): void {
                $this->auditLogger->log(
                    $event,
                    RabRevision::class,
                    (int) $revision->id,
                    $before,
                    $after,
                    $actorId,
                    $context,
                );
            },
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function persistNewItem(RabRevision $revision, array $attributes, User $actor): RabItem
    {
        $companyId = (int) $revision->company_id;
        $branchId = $revision->branch_id !== null ? (int) $revision->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $revision->project_id,
            'rab_revision_id' => (int) $revision->id,
            'weight_percent' => '0.0000',
            ...$attributes,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($revision, $attributes): RabItem {
                return DB::transaction(function () use ($revision, $attributes): RabItem {
                    $this->assertCodeAvailable((int) $revision->id, (string) $attributes['code']);

                    $item = RabItem::create($attributes);
                    $this->recalculateWeightsForRevision($revision);

                    return $item->fresh() ?? $item;
                });
            },
        );
    }

    /**
     * Algoritma bobot terkunci: weight_i = bcmul(bcdiv(amount_i,
     * total, 6), '100', 4) — rasio dipotong skala 6, produk
     * dipotong skala 4, tanpa float. Residual 100.0000 minus
     * jumlah bobot diberikan ke item dengan computedAmount
     * terbesar (seri: id terkecil) hanya bila total > 0; total 0
     * membuat semua bobot 0.0000. Hanya item yang bobotnya berubah
     * yang ditulis. Pemanggil wajib sudah membuka transaksi dan
     * konteks scope revisi.
     */
    private function recalculateWeightsForRevision(RabRevision $revision): void
    {
        $items = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_revision_id', (int) $revision->id)
            ->orderBy('id')
            ->get();

        $total = '0.00';

        foreach ($items as $item) {
            $total = bcadd($total, $item->computedAmount(), 2);
        }

        $weights = [];

        if (bccomp($total, '0', 2) > 0) {
            $weightSum = '0.0000';

            foreach ($items as $item) {
                $weight = bcmul(bcdiv($item->computedAmount(), $total, 6), '100', 4);
                $weights[(int) $item->id] = $weight;
                $weightSum = bcadd($weightSum, $weight, 4);
            }

            $residual = bcsub('100.0000', $weightSum, 4);

            if (bccomp($residual, '0', 4) !== 0) {
                $largest = null;
                $largestAmount = null;

                // Urutan id menaik: seri dimenangkan id terkecil
                // karena penggantian hanya bila amount lebih besar.
                foreach ($items as $item) {
                    $amount = $item->computedAmount();

                    if ($largest === null || bccomp($amount, $largestAmount, 2) > 0) {
                        $largest = $item;
                        $largestAmount = $amount;
                    }
                }

                if ($largest !== null) {
                    $largestId = (int) $largest->id;
                    $weights[$largestId] = bcadd($weights[$largestId], $residual, 4);
                }
            }
        } else {
            foreach ($items as $item) {
                $weights[(int) $item->id] = '0.0000';
            }
        }

        foreach ($items as $item) {
            $weight = $weights[(int) $item->id] ?? '0.0000';

            if (bccomp(bcadd((string) $item->weight_percent, '0', 4), $weight, 4) !== 0) {
                $item->update(['weight_percent' => $weight]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveUpdateAttributes(RabItem $item, RabRevision $revision, Project $project, array $data): array
    {
        $attributes = [];

        if (array_key_exists('code', $data)) {
            $attributes['code'] = $this->requireText($data['code'], 'code', 'Kode item wajib diisi.');
        }

        if (array_key_exists('name', $data)) {
            $attributes['name'] = $this->requireText($data['name'], 'name', 'Nama item wajib diisi.');
        }

        if (array_key_exists('specification', $data)) {
            $attributes['specification'] = $this->nullableText($data['specification']);
        }

        if (array_key_exists('unit_id', $data) && $data['unit_id'] !== null && $data['unit_id'] !== '') {
            $candidateUnitId = (int) $data['unit_id'];

            // Unit yang sama dengan tersimpan adalah tautan
            // historis: tetap lolos walau kini terarsip/nonaktif.
            if ($candidateUnitId !== (int) $item->unit_id) {
                $this->findUsableUnit($candidateUnitId, $revision);
            }

            $attributes['unit_id'] = $candidateUnitId;
        }

        if (array_key_exists('work_item_id', $data)) {
            if ($data['work_item_id'] === null || $data['work_item_id'] === '') {
                $attributes['work_item_id'] = null;
            } else {
                $candidateWorkItemId = (int) $data['work_item_id'];

                // Template yang sama dengan tersimpan tetap lolos
                // walau kini terarsip/nonaktif; template baru wajib
                // aktif se-scope dan currency-nya sama dengan proyek.
                if ($candidateWorkItemId !== (int) $item->work_item_id) {
                    $workItem = $this->findUsableWorkItem($candidateWorkItemId, $revision);
                    $this->assertWorkItemCurrency($workItem, $project);
                }

                $attributes['work_item_id'] = $candidateWorkItemId;
            }
        }

        if (array_key_exists('currency_code', $data) && $data['currency_code'] !== null && trim((string) $data['currency_code']) !== '') {
            $attributes['currency_code'] = $this->resolveItemCurrency($data['currency_code'], $project);
        }

        if (array_key_exists('volume', $data)) {
            $attributes['volume'] = $this->requireNonNegativeDecimal($data['volume'], 'volume', 4, 'Volume item tidak boleh negatif.');
        }

        if (array_key_exists('unit_price', $data)) {
            $attributes['unit_price'] = $this->requireNonNegativeDecimal($data['unit_price'], 'unit_price', 2, 'Harga satuan item tidak boleh negatif.');
        }

        foreach (['requires_shop_drawing', 'requires_lab_test', 'requires_qc_inspection'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $attributes[$flag] = $this->booleanValue($data[$flag]);
            }
        }

        // weight_percent sengaja tidak pernah diambil dari $data:
        // bobot hanya ditulis recalculateWeightsForRevision.

        return $attributes;
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil withinScope terhadap aktor eksplisit. Proyek
        // terarsip tidak dapat melahirkan revisi/item baru.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function findRevision(int $revisionId): RabRevision
    {
        return RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($revisionId);
    }

    private function findItem(int $rabItemId): RabItem
    {
        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($rabItemId);
    }

    private function resolveContractIdForProject(Project $project, int $contractId): int
    {
        $contract = Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($contractId);

        if ($contract === null || (int) $contract->project_id !== (int) $project->id) {
            throw new DomainException('RAB_REVISION_CONTRACT_OUT_OF_SCOPE');
        }

        return (int) $contract->id;
    }

    /**
     * Unit yang dapat dipakai untuk penugasan BARU: tidak terarsip,
     * aktif, se-company dengan revisi, dan kompatibel cabang
     * (branch salah satu null atau sama).
     */
    private function findUsableUnit(int $unitId, RabRevision $revision): Unit
    {
        $unit = Unit::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($unitId);

        if ($unit === null
            || ! $this->isCompanyAndBranchCompatible($unit, $revision)
            || ! (bool) $unit->is_active) {
            throw new DomainException('RAB_ITEM_UNIT_OUT_OF_SCOPE');
        }

        return $unit;
    }

    /**
     * Template WorkItem yang dapat dipakai untuk penugasan BARU:
     * tidak terarsip, aktif, se-company dengan revisi, dan
     * kompatibel cabang (branch salah satu null atau sama).
     */
    private function findUsableWorkItem(int $workItemId, RabRevision $revision): WorkItem
    {
        $workItem = WorkItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($workItemId);

        if ($workItem === null
            || ! $this->isCompanyAndBranchCompatible($workItem, $revision)
            || ! (bool) $workItem->is_active) {
            throw new DomainException('RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE');
        }

        return $workItem;
    }

    private function isCompanyAndBranchCompatible(Model $candidate, Model $reference): bool
    {
        if ((int) $candidate->getAttribute('company_id') !== (int) $reference->getAttribute('company_id')) {
            return false;
        }

        $candidateBranchId = $candidate->getAttribute('branch_id');
        $referenceBranchId = $reference->getAttribute('branch_id');

        if ($candidateBranchId === null || $referenceBranchId === null) {
            return true;
        }

        return (int) $candidateBranchId === (int) $referenceBranchId;
    }

    private function resolveItemCurrency(mixed $value, Project $project): string
    {
        $expected = strtoupper(trim((string) $project->currency_code));

        if ($value === null || trim((string) $value) === '') {
            return $expected;
        }

        $currency = strtoupper(trim((string) $value));

        if ($currency !== $expected) {
            throw new DomainException('RAB_ITEM_CURRENCY_MISMATCH');
        }

        return $currency;
    }

    private function assertWorkItemCurrency(WorkItem $workItem, Project $project): void
    {
        $expected = strtoupper(trim((string) $project->currency_code));
        $templateCurrency = strtoupper(trim((string) $workItem->currency_code));

        if ($templateCurrency !== $expected) {
            throw new DomainException('RAB_ITEM_CURRENCY_MISMATCH');
        }
    }

    private function assertCodeAvailable(int $revisionId, string $code, ?int $ignoreItemId = null): void
    {
        $query = RabItem::query()
            ->withoutGlobalScopes()
            ->where('rab_revision_id', $revisionId)
            ->where('code', $code);

        if ($ignoreItemId !== null) {
            $query->where('id', '!=', $ignoreItemId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => ['Kode item sudah dipakai pada revisi ini.'],
            ]);
        }
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch revisi RAB.');
        }
    }

    private function assertDraft(RabRevision $revision): void
    {
        if ($revision->status !== RabRevision::STATUS_DRAFT) {
            throw new DomainException('RAB_REVISION_NOT_DRAFT');
        }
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

    private function requireNonNegativeDecimal(mixed $value, string $field, int $scale, string $message): string
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value)) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        $stringValue = is_int($value) || is_float($value)
            ? number_format((float) $value, $scale, '.', '')
            : trim((string) $value);

        $normalized = bcadd($stringValue, '0', $scale);

        if (bccomp($normalized, '0', $scale) < 0) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        return $normalized;
    }

    private function booleanValue(mixed $value): bool
    {
        return $value === true
            || $value === 1
            || $value === '1'
            || (is_string($value) && strtolower($value) === 'true');
    }
}
