<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\StockMovement;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis ledger stok: saldo dan valuasi SELALU
 * diturunkan dari `stock_movements` (tidak ada kolom saldo yang
 * dapat ditulis jalur lain), dan movement hanya lahir lewat tiga
 * pintu ini.
 *
 * Pool valuasi adalah tripel (`project_id`, `material_id`,
 * `currency_code`) — tanpa entitas gudang (keputusan File
 * Structure). `onHandQuantity` menjumlah bertanda seluruh movement
 * pool (`in` +, `out` −, `adjustment` apa adanya) bcadd skala 4.
 * Fungsi baca murni tanpa pemeriksaan Closed: histori proyek
 * Closed tetap dapat dibaca.
 *
 * Valuasi rata-rata tertimbang HANYA dari penerimaan (spec §14.1
 * butir 9, C-6): `averageCost` = Σ nilai/penerimaan dibagi Σ qty
 * penerimaan (poin pelampung). Movement keluar dinilai dari
 * rata-rata itu tetapi tidak masuk numerator/denominator;
 * adjustment juga tidak masuk keduanya. Pool tanpa penerimaan
 * (hanya adjustment) bernilai '0.0000' walau saldo fisik > 0.
 *
 * `issue()` adalah satu-satunya pintu keluar manual, dengan
 * urutan validasi persis Interfaces Task 6: scope strict aktor
 * terhadap proyek, proyek tidak Closed, material usable
 * se-scope proyek (`MATERIAL_NOT_USABLE`), `rab_item_id` wajib
 * se-proyek tidak terarsip (kosong -> ValidationException field
 * `rab_item_id`; tidak usable -> `RAB_ITEM_NOT_USABLE`), quantity
 * skala 4 > 0, tanggal parse ketat Y-m-d pola ScheduleService,
 * `ensureOpen` SEBELUM tulis (C-7), lalu kecukupan saldo pool saat
 * posting (bukan as-of tanggal) else `STOCK_INSUFFICIENT`.
 * Movement `out` dinilai dari `averageCost` pool sebelum movement
 * ini dibuat. Kecukupan dan rata-rata dihitung ulang di dalam
 * transaksi sesudah baris proyek terkunci `lockForUpdate` (pola
 * kunci header existing `PurchaseOrderService::lockPurchaseOrder`;
 * brief diam soal penguncian sehingga diikuti pola terdekat itu —
 * dua penulis pengurang (issue/adjustment) terserialisasi per
 * proyek, sedangkan penerimaan hanya menambah sehingga tidak
 * dapat membuat saldo negatif). Satu audit manual `stock_issued`;
 * observer generik ditekan.
 *
 * `recordReceiptIn()` hanya dipakai `GoodsReceiptService::confirm`
 * (Task 7) di dalam transaksinya sesudah seluruh pemeriksaan
 * penerimaan lolos: tanpa pemeriksaan periode sendiri (tanggalnya
 * sudah diperiksa pemanggil pada `received_date` yang sama).
 * `recordAdjustment()` hanya dipakai `StockOpnameService::finalize`
 * (Task 8) di dalam transaksinya; adjustment memanggil
 * `ensureOpen` pada tanggalnya di dalam transaksi terkuncinya
 * sebelum tulis (C-7 mengikat adjustment juga; pengecualian
 * pemeriksaan periode hanya stock-in penerimaan Task 7).
 * Keduanya menolak
 * movement baru untuk proyek terarsip/Closed atau material yang
 * sudah tidak ada/terarsip/di luar company proyek (fail-closed,
 * anti-arsip); adjustment yang membuat saldo pool negatif ditolak
 * `STOCK_INSUFFICIENT` sebelum tulis (kode yang sama dengan
 * `issue()`). Audit movement dari kedua pintu ini mengikuti
 * observer generik (`created`, satu baris per movement), di-scope
 * `runWith` subjek proyek.
 */
class StockService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly PeriodLockService $periodLockService,
    ) {}

    /**
     * Saldo kuantitas pool sekarang, selalu diturunkan dari ledger:
     * `in` +, `out` −, `adjustment` apa adanya (bcadd skala 4).
     * Baca murni: tanpa pemeriksaan Closed/scope/period.
     */
    public function onHandQuantity(int $projectId, int $materialId, string $currencyCode): string
    {
        $currency = $this->normalizeCurrency($currencyCode);
        $total = '0.0000';

        $movements = StockMovement::query()
            ->where('project_id', $projectId)
            ->where('material_id', $materialId)
            ->where('currency_code', $currency)
            ->get(['type', 'quantity']);

        foreach ($movements as $movement) {
            $quantity = bcadd((string) $movement->quantity, '0', 4);
            $total = $movement->type === StockMovement::TYPE_OUT
                ? bcsub($total, $quantity, 4)
                : bcadd($total, $quantity, 4);
        }

        return bcadd($total, '0', 4);
    }

    /**
     * Rata-rata tertimbang dari PENERIMAAN saja: movement keluar
     * dan adjustment tidak masuk numerator maupun denominator.
     * Pool tanpa penerimaan bernilai '0.0000'.
     */
    public function averageCost(int $projectId, int $materialId, string $currencyCode): string
    {
        $currency = $this->normalizeCurrency($currencyCode);
        $totalInQuantity = '0.0000';
        $totalInValue = '0.00';

        $movements = StockMovement::query()
            ->where('project_id', $projectId)
            ->where('material_id', $materialId)
            ->where('currency_code', $currency)
            ->where('type', StockMovement::TYPE_IN)
            ->get(['quantity', 'unit_cost']);

        foreach ($movements as $movement) {
            $quantity = bcadd((string) $movement->quantity, '0', 4);
            $totalInQuantity = bcadd($totalInQuantity, $quantity, 4);
            $totalInValue = bcadd(
                $totalInValue,
                bcmul($quantity, bcadd((string) $movement->unit_cost, '0', 4), 2),
                2,
            );
        }

        if (bccomp($totalInQuantity, '0', 4) <= 0) {
            return '0.0000';
        }

        return bcdiv($totalInValue, $totalInQuantity, 4);
    }

    /**
     * Nilai stok pool sekarang: saldo x rata-rata penerimaan.
     */
    public function stockValue(int $projectId, int $materialId, string $currencyCode): string
    {
        $onHand = $this->onHandQuantity($projectId, $materialId, $currencyCode);
        $average = $this->averageCost($projectId, $materialId, $currencyCode);

        return bcmul($onHand, $average, 2);
    }

    /**
     * Catat movement keluar manual ke pekerjaan. `$data`:
     * project_id, material_id, rab_item_id, quantity,
     * currency_code, movement_date, notes?. Urutan validasi
     * persis Interfaces Task 6 (lihat docblock class); tulis
     * terjadi hanya sesudah ensureOpen dan kecukupan lolos,
     * dengan tepat satu audit manual `stock_issued`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | PERIOD_CLOSED | PERIOD_NOT_DEFINED | STOCK_INSUFFICIENT
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila rab_item_id/quantity/currency_code/movement_date tidak valid
     */
    public function issue(array $data, User $actor): StockMovement
    {
        $project = $this->resolveProjectFromPayload($data, $actor);
        $this->assertProjectNotClosed($project);
        $material = $this->resolveUsableMaterial($data['material_id'] ?? null, $project);
        $rabItem = $this->resolveRequiredRabItem($data['rab_item_id'] ?? null, $project);
        $quantity = $this->requirePositiveQuantity($data['quantity'] ?? null, 'quantity');
        $currencyCode = $this->requireCurrencyCode($data['currency_code'] ?? null);
        $movementDate = $this->parseStrictDate($data['movement_date'] ?? null, 'movement_date', true);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $materialId = (int) $material->id;
        $rabItemId = (int) $rabItem->id;
        $actorId = (int) $actor->getAuthIdentifier();

        // Gerbang periode SEBELUM tulis apa pun (C-7): tanggal
        // movement keluar manual adalah posting periode.
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            $projectId,
            new DateTimeImmutable((string) $movementDate),
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $materialId, $rabItemId, $quantity, $currencyCode, $movementDate, $notes, $actor, $actorId): StockMovement {
                return DB::transaction(function () use ($projectId, $materialId, $rabItemId, $quantity, $currencyCode, $movementDate, $notes, $actor, $actorId): StockMovement {
                    // Keputusan otoritatif pada proyek terkunci:
                    // saldo dan rata-rata dihitung dari ledger
                    // terkini sesudah kunci diperoleh.
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);

                    $onHand = $this->onHandQuantity($projectId, $materialId, $currencyCode);

                    if (bccomp($quantity, $onHand, 4) > 0) {
                        throw new DomainException('STOCK_INSUFFICIENT');
                    }

                    $unitCost = $this->averageCost($projectId, $materialId, $currencyCode);

                    $movement = new StockMovement([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'material_id' => $materialId,
                        'rab_item_id' => $rabItemId,
                        'type' => StockMovement::TYPE_OUT,
                        'quantity' => $quantity,
                        'unit_cost' => $unitCost,
                        'currency_code' => $currencyCode,
                        'movement_date' => $movementDate,
                        'source_type' => null,
                        'source_id' => null,
                        'purchase_order_line_id' => null,
                        'goods_receipt_line_id' => null,
                        'notes' => $notes,
                        'created_by' => $actorId,
                    ]);
                    // Audit manual stock_issued di bawah adalah
                    // satu-satunya baris audit movement ini.
                    $movement->suppressNextAuditLog();
                    $movement->save();

                    $this->auditLogger->log('stock_issued', StockMovement::class, (int) $movement->id, null, [
                        'project_id' => $projectId,
                        'material_id' => $materialId,
                        'rab_item_id' => $rabItemId,
                        'type' => StockMovement::TYPE_OUT,
                        'quantity' => $quantity,
                        'unit_cost' => $unitCost,
                        'currency_code' => $currencyCode,
                        'movement_date' => $movementDate,
                        'computed_total' => $movement->computedTotal(),
                    ], $actorId);

                    return $movement;
                });
            },
        );
    }

    /**
     * Catat movement masuk dari penerimaan yang sudah terkonfirmasi
     * (hanya `GoodsReceiptService::confirm`, Task 7, di dalam
     * transaksinya). Tanpa pemeriksaan periode sendiri — tanggal
     * yang sama sudah diperiksa pemanggil pada `received_date`.
     * `unit_cost` = `bcadd($unitPrice, '0', 4)`; sumber movement
     * adalah GoodsReceipt dengan id `$goodsReceiptId`.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | MATERIAL_NOT_USABLE
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila quantity/unit_price/currency_code/movement_date tidak valid
     */
    public function recordReceiptIn(int $projectId, int $materialId, ?int $rabItemId, string $quantity, string $unitPrice, string $currencyCode, string $movementDate, int $purchaseOrderLineId, int $goodsReceiptLineId, int $goodsReceiptId, User $actor): StockMovement
    {
        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->resolveExistingMaterial($materialId, $project);

        $normalizedQuantity = $this->requirePositiveQuantity($quantity, 'quantity');
        $unitCost = $this->requireNonNegativeUnitCost($unitPrice, 'unit_price');
        $currency = $this->requireCurrencyCode($currencyCode);
        $date = $this->parseStrictDate($movementDate, 'movement_date', true);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($companyId, $branchId, $projectId, $materialId, $rabItemId, $normalizedQuantity, $unitCost, $currency, $date, $purchaseOrderLineId, $goodsReceiptLineId, $goodsReceiptId, $actorId): StockMovement {
                return DB::transaction(static function () use ($companyId, $branchId, $projectId, $materialId, $rabItemId, $normalizedQuantity, $unitCost, $currency, $date, $purchaseOrderLineId, $goodsReceiptLineId, $goodsReceiptId, $actorId): StockMovement {
                    $movement = new StockMovement([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'project_id' => $projectId,
                        'material_id' => $materialId,
                        'rab_item_id' => $rabItemId,
                        'type' => StockMovement::TYPE_IN,
                        'quantity' => $normalizedQuantity,
                        'unit_cost' => $unitCost,
                        'currency_code' => $currency,
                        'movement_date' => $date,
                        'source_type' => GoodsReceipt::class,
                        'source_id' => $goodsReceiptId,
                        'purchase_order_line_id' => $purchaseOrderLineId,
                        'goods_receipt_line_id' => $goodsReceiptLineId,
                        'notes' => null,
                        'created_by' => $actorId,
                    ]);
                    $movement->save();

                    return $movement;
                });
            },
        );
    }

    /**
     * Catat movement adjustment bertanda dari opname final (hanya
     * `StockOpnameService::finalize`, Task 8, di dalam
     * transaksinya). Kuantitas bertanda persis argumen (pemanggil
     * menolak nol; service juga menolak nol fail-closed) dan
     * `unit_cost` argumen (pemanggil menghitung dari
     * `averageCost`). Adjustment yang membuat saldo pool negatif
     * ditolak `STOCK_INSUFFICIENT` sebelum tulis, dihitung ulang
     * sesudah proyek terkunci. Gerbang periode (C-7): `ensureOpen`
     * pada tanggal adjustment dipanggil di dalam transaksi
     * terkunci sesudah `lockProject` dan sebelum cek saldo/tulis,
     * sehingga adjustment pada periode Closed/undefined ditolak
     * tanpa movement/audit tertulis.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | MATERIAL_NOT_USABLE | PERIOD_CLOSED | PERIOD_NOT_DEFINED | STOCK_INSUFFICIENT
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila quantity/unitCost/currency_code/movement_date/source_type tidak valid
     */
    public function recordAdjustment(int $projectId, int $materialId, ?int $rabItemId, string $signedQuantity, string $unitCost, string $currencyCode, string $movementDate, string $sourceType, int $sourceId, User $actor, ?string $notes = null): StockMovement
    {
        $project = $this->findProject($projectId);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->resolveExistingMaterial($materialId, $project);

        $quantity = $this->requireNonZeroSignedQuantity($signedQuantity, 'quantity');
        $normalizedUnitCost = $this->requireNonNegativeUnitCost($unitCost, 'unit_cost');
        $currency = $this->requireCurrencyCode($currencyCode);
        $date = $this->parseStrictDate($movementDate, 'movement_date', true);
        $source = trim($sourceType);

        if ($source === '') {
            throw ValidationException::withMessages([
                'source_type' => ['Tipe sumber adjustment wajib diisi.'],
            ]);
        }

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedNotes = $this->normalizeNullableText($notes);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $materialId, $rabItemId, $quantity, $normalizedUnitCost, $currency, $date, $source, $sourceId, $normalizedNotes, $actor, $actorId): StockMovement {
                return DB::transaction(function () use ($projectId, $materialId, $rabItemId, $quantity, $normalizedUnitCost, $currency, $date, $source, $sourceId, $normalizedNotes, $actor, $actorId): StockMovement {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);

                    // Gerbang periode adjustment (C-7) di dalam
                    // transaksi terkunci, sebelum cek saldo/tulis.
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        $projectId,
                        new DateTimeImmutable((string) $date),
                    );

                    $onHand = $this->onHandQuantity($projectId, $materialId, $currency);
                    $resulting = bcadd($onHand, $quantity, 4);

                    if (bccomp($resulting, '0', 4) < 0) {
                        throw new DomainException('STOCK_INSUFFICIENT');
                    }

                    $movement = new StockMovement([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'material_id' => $materialId,
                        'rab_item_id' => $rabItemId,
                        'type' => StockMovement::TYPE_ADJUSTMENT,
                        'quantity' => $quantity,
                        'unit_cost' => $normalizedUnitCost,
                        'currency_code' => $currency,
                        'movement_date' => $date,
                        'source_type' => $source,
                        'source_id' => $sourceId,
                        'purchase_order_line_id' => null,
                        'goods_receipt_line_id' => null,
                        'notes' => $normalizedNotes,
                        'created_by' => $actorId,
                    ]);
                    $movement->save();

                    return $movement;
                });
            },
        );
    }

    /**
     * Proyek dari payload `issue()`: field wajib divalidasi,
     * proyek ditemukan tanpa trashed, lalu scope strict aktor
     * terhadap proyek (pola PurchaseOrderService).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     */
    private function resolveProjectFromPayload(array $data, User $actor): Project
    {
        if (! array_key_exists('project_id', $data) || $data['project_id'] === null || $data['project_id'] === '') {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib diisi.'],
            ]);
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Material usable untuk movement keluar manual: ditemukan
     * tanpa trashed, aktif, se-company dengan proyek, dan
     * cabangnya kompatibel strict terhadap `branch_id` proyek
     * (pola PurchaseOrderService::resolveUsableMaterial).
     *
     * @throws DomainException MATERIAL_NOT_USABLE
     */
    private function resolveUsableMaterial(mixed $value, Project $project): Material
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        $material = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($material === null
            || ! $material->is_active
            || (int) $material->company_id !== (int) $project->company_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        $materialBranchId = $material->branch_id !== null ? (int) $material->branch_id : null;

        if ($project->branch_id !== null && $materialBranchId !== (int) $project->branch_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        return $material;
    }

    /**
     * Material untuk pintu sistem (recordReceiptIn/
     * recordAdjustment): wajib masih ada tanpa trashed dan
     * se-company dengan proyek. Status aktif dan kompatibilitas
     * cabang sengaja tidak diperiksa ulang di sini — pemanggil
     * domain yang sama sudah menggerbang usability saat
     * pemesanan/opname; yang dijaga pintu ini adalah anti-arsip
     * dan anti-lintas-company fail-closed.
     *
     * @throws DomainException MATERIAL_NOT_USABLE
     */
    private function resolveExistingMaterial(int $materialId, Project $project): Material
    {
        $material = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($materialId);

        if ($material === null
            || (int) $material->company_id !== (int) $project->company_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        return $material;
    }

    /**
     * RabItem wajib movement keluar: kosong ditolak
     * ValidationException field `rab_item_id`; terisi wajib
     * usable se-proyek tidak terarsip.
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     * @throws ValidationException Bila rab_item_id kosong
     */
    private function resolveRequiredRabItem(mixed $value, Project $project): RabItem
    {
        if ($value === null || $value === '') {
            throw ValidationException::withMessages([
                'rab_item_id' => ['Item RAB pekerjaan wajib diisi untuk movement keluar.'],
            ]);
        }

        return $this->resolveUsableRabItem($value, $project);
    }

    /**
     * RabItem usable: ditemukan tanpa trashed, se-proyek dengan
     * proyek movement, dan se-company. Status revisi induk
     * sengaja tidak diperiksa (pola existing).
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     */
    private function resolveUsableRabItem(mixed $value, Project $project): RabItem
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('RAB_ITEM_NOT_USABLE');
        }

        $rabItem = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($rabItem === null
            || (int) $rabItem->project_id !== (int) $project->id
            || (int) $rabItem->company_id !== (int) $project->company_id) {
            throw new DomainException('RAB_ITEM_NOT_USABLE');
        }

        return $rabItem;
    }

    /**
     * Kuantitas wajib > 0 skala 4 untuk in/out. Bentuk eksponen
     * dan non-numerik ditolak SEBELUM bcmath (pola
     * PurchaseOrderService::requirePositiveQuantity).
     *
     * @throws ValidationException
     */
    private function requirePositiveQuantity(mixed $value, string $field): string
    {
        $normalized = $this->normalizeStrictDecimal($value, $field, 4, 'Kuantitas wajib diisi dan lebih besar dari nol.');

        if (bccomp($normalized, '0', 4) <= 0) {
            throw ValidationException::withMessages([
                $field => ['Kuantitas wajib diisi dan lebih besar dari nol.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Kuantitas adjustment wajib bertanda dan tidak nol skala 4
     * (pemanggil opname sudah menolak nol; service menolak juga
     * fail-closed agar ledger tidak memuat adjustment kosong).
     *
     * @throws ValidationException
     */
    private function requireNonZeroSignedQuantity(mixed $value, string $field): string
    {
        $normalized = $this->normalizeStrictDecimal($value, $field, 4, 'Kuantitas adjustment harus berupa angka dan tidak boleh nol.');

        if (bccomp($normalized, '0', 4) === 0) {
            throw ValidationException::withMessages([
                $field => ['Kuantitas adjustment tidak boleh nol.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Biaya satuan wajib >= 0 skala 4 (kolom unit_cost ledger),
     * pola adaptasi `decimalString` tanpa penolakan nol. Untuk
     * recordReceiptIn hasil ini identik `bcadd($unitPrice, '0', 4)`.
     *
     * @throws ValidationException
     */
    private function requireNonNegativeUnitCost(mixed $value, string $field): string
    {
        $normalized = $this->normalizeStrictDecimal($value, $field, 4, 'Biaya satuan harus berupa angka dan tidak boleh negatif.');

        if (bccomp($normalized, '0', 4) < 0) {
            throw ValidationException::withMessages([
                $field => ['Biaya satuan harus berupa angka dan tidak boleh negatif.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Mata uang pool untuk penulis: string non-kosong,
     * dinormalisasi uppercase. Keberadaan mata uang di tabel
     * currencies sengaja tidak digerbang di sini — pool tak
     * dikenal tertolak alami oleh kecukupan saldo pada issue().
     *
     * @throws ValidationException
     */
    private function requireCurrencyCode(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([
                'currency_code' => ['Mata uang wajib diisi.'],
            ]);
        }

        return strtoupper(trim($value));
    }

    /**
     * Normalisasi mata uang untuk fungsi baca murni.
     */
    private function normalizeCurrency(string $currencyCode): string
    {
        return strtoupper(trim($currencyCode));
    }

    /**
     * Normalisasi desimal ketat untuk input baru: hanya draf
     * desimal polos (`123`, `123.45`, `.5`, bertanda) sebagai
     * string, atau int/float asli. Bentuk eksponen ('1e3'),
     * pemisah ribuan, dan non-numerik ditolak ValidationException
     * per field sebelum bcmath (pola PurchaseOrderService).
     *
     * @throws ValidationException
     */
    private function normalizeStrictDecimal(mixed $value, string $field, int $scale, string $message): string
    {
        if (is_int($value)) {
            return bcadd((string) $value, '0', $scale);
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw ValidationException::withMessages([$field => [$message]]);
            }

            return bcadd(number_format($value, $scale, '.', ''), '0', $scale);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $trimmed) === 1) {
                return bcadd($trimmed, '0', $scale);
            }
        }

        throw ValidationException::withMessages([$field => [$message]]);
    }

    /**
     * Tanggal movement wajib parse ketat Y-m-d pola
     * ScheduleService (createFromFormat '!Y-m-d' + round-trip).
     *
     * @throws ValidationException
     */
    private function parseStrictDate(mixed $value, string $field, bool $required): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                throw ValidationException::withMessages([
                    $field => ["{$field} wajib diisi."],
                ]);
            }

            return null;
        }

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
            $field => ["{$field} harus berupa tanggal Y-m-d yang valid."],
        ]);
    }

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * Ambil satu proyek terkunci untuk mutator ledger pengurang
     * (pola lock header `PurchaseOrderService::lockPurchaseOrder`):
     * kunci baris subjek pool agar hitungan saldo otoritatif tidak
     * balapan dengan penulis pengurang lain. Wajib dipanggil di
     * dalam DB::transaction.
     */
    private function lockProject(int $projectId): Project
    {
        /** @var Project */
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek stok.');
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
}
