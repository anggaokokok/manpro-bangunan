<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Models\Currency;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah PO material Draft (subset Task 3
 * Tahap 4): `createDraft` dan `updateDraftLines`. Penerbitan
 * (`issue()` + nomor P-12 + snapshot kurs) dan `cancel()` adalah
 * Task 4 — service ini sengaja tidak memuat keduanya.
 *
 * PO lahir sebagai Draft tanpa nomor: `number` dan
 * `exchange_rate_to_project` tetap null sepanjang Draft dan
 * penomoran tidak dialokasikan pada tahap ini sama sekali.
 *
 * Gate material-kritis TIDAK ditegakkan di Draft: baris material
 * `is_critical` boleh masuk Draft tanpa MaterialApproval Approved.
 * Gate itu milik `issue()` Task 4 yang membaca flag terkini.
 *
 * Urutan create/updateDraftLines: proyek/header ditemukan tanpa
 * trashed, aktor se-scope strict, proyek tidak Closed
 * (`PROJECT_CLOSED` sebelum tulis apa pun), validasi header
 * (supplier usable, kontrak se-proyek, mata uang dikenal,
 * `order_date` parse ketat Y-m-d), validasi seluruh baris tanpa
 * tulis, lalu guard kumulatif anti-over-order — semuanya selesai
 * sebelum satu DB::transaction menulis header+baris.
 *
 * Pemeriksaan baris: `lines` tidak kosong
 * (`PURCHASE_ORDER_NO_LINES`); material ditemukan tanpa trashed,
 * `is_active`, se-company dengan proyek dan cabangnya kompatibel
 * strict terhadap `branch_id` proyek, else `MATERIAL_NOT_USABLE`
 * (pola Task 1); `rab_item_id` bila terisi ditemukan tanpa
 * trashed, se-proyek dan se-company, else `RAB_ITEM_NOT_USABLE`;
 * `purchase_request_line_id` bila terisi wajib menunjuk baris MRQ
 * yang ada, induknya `Submitted` dan se-proyek, else
 * `PURCHASE_ORDER_LINE_MATERIAL_MISMATCH` (satu kode untuk seluruh
 * invaliditas rujukan MRQ, pola Task 2); material baris MRQ sama
 * dengan material baris PO else kode yang sama; bila kedua
 * `rab_item_id` terisi keduanya wajib sama else
 * `PURCHASE_ORDER_LINE_RAB_MISMATCH`; `quantity` skala 4 wajib
 * > 0 else ValidationException field `lines.{i}.quantity`;
 * `unit_price` dinormalisasi bcmath 2dp pola `decimalString`
 * TenderService dan menerima nol (bukan
 * `requirePositiveMoney` apa adanya): non-numerik/negatif ->
 * ValidationException field `lines.{i}.unit_price`. Bentuk
 * eksponen (`1e3`) dan non-numerik pada quantity/harga ditolak
 * ValidationException per field SEBELUM bcmath disentuh.
 * `order_date` (dan tanggal lain) memakai parse ketat Y-m-d pola
 * ScheduleService (createFromFormat '!Y-m-d' + round-trip);
 * helper lax `normalizeDate` dilarang untuk input baru.
 * `unit_id` baris adalah snapshot `Material.unit_id`, bukan
 * input bebas.
 *
 * Guard anti-over-order per baris MRQ: jumlah kuantitas seluruh
 * baris PO berstatus selain `Cancelled` (termasuk Draft; baris
 * terarsip dikecualikan) yang merujuk `purchase_request_line_id`
 * yang sama, ditambah seluruh baris payload baru, tidak boleh
 * melampaui `quantity` baris MRQ (bccomp skala 4), else
 * `PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY`.
 * `updateDraftLines` mengecualikan baris PO-nya sendiri dari
 * hitungan lama lalu memvalidasi payload baru secara utuh;
 * guard dijalankan ulang di dalam transaksi sesudah header
 * terkunci. Residu konkurensi antar-PO (dua Draft konkuren
 * sama-sama lolos) diterima untuk tahap ini (ruling locking).
 *
 * `updateDraftLines` hanya untuk Draft
 * (`PURCHASE_ORDER_NOT_DRAFT`): kunci header yang ada pada
 * payload (`supplier_id`/`contract_id`/`currency_code`/
 * `order_date`/`notes`) diganti dan divalidasi penuh, kunci yang
 * tidak ada mempertahankan nilai tersimpan (supplier/kontrak/
 * mata uang tersimpan tetap divalidasi ulang); proyek header
 * tidak dapat
 * diubah. Seluruh baris diganti dalam satu transaksi yang sama.
 *
 * Audit mengikuti observer generik: create menulis satu baris
 * audit `created` header dan update satu baris `updated` header
 * bila ada atribut header yang berubah; audit generik baris
 * ditekan sehingga pembuatan/penggantian baris adalah bagian
 * pembuatan/perubahan Draft header, bukan audit tersendiri (pola
 * DocumentTransmittalService/PurchaseRequestService). Tidak ada
 * audit manual pada edit Draft tahap ini.
 */
class PurchaseOrderService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly CurrencyService $currencyService,
    ) {}

    /**
     * Buat PO material Draft untuk proyek, termasuk seluruh baris
     * awal dari `lines` (list<array{material_id, rab_item_id?,
     * purchase_request_line_id?, quantity, unit_price}>).
     * `$data`: project_id, contract_id?, supplier_id,
     * currency_code?, order_date, notes?, lines[].
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PURCHASE_ORDER_NO_LINES | SUPPLIER_NOT_USABLE | CONTRACT_OUT_OF_SCOPE | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | PURCHASE_ORDER_LINE_MATERIAL_MISMATCH | PURCHASE_ORDER_LINE_RAB_MISMATCH | PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila field wajib tidak valid
     */
    public function createDraft(array $data, User $actor): PurchaseOrder
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);

        $supplierId = $this->resolveUsableSupplierId($data['supplier_id'] ?? null, $project);
        $contractId = $this->resolveContractId($data['contract_id'] ?? null, $project);
        $currencyCode = $this->resolveCurrencyCode($data['currency_code'] ?? null, $project);
        $orderDate = $this->parseStrictDate($data['order_date'] ?? null, 'order_date', true);
        $lines = $this->resolveLines($data['lines'] ?? null, $project, null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'contract_id' => $contractId,
            'type' => PurchaseOrder::TYPE_MATERIAL,
            'supplier_id' => $supplierId,
            'subcontractor_id' => null,
            'number' => null,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'currency_code' => $currencyCode,
            'exchange_rate_to_project' => null,
            'order_date' => $orderDate,
            'issued_by' => null,
            'issued_at' => null,
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes, $lines): PurchaseOrder {
                return DB::transaction(static function () use ($attributes, $lines): PurchaseOrder {
                    $purchaseOrder = PurchaseOrder::create($attributes);

                    foreach ($lines as $line) {
                        static::createLine($purchaseOrder, $line);
                    }

                    return $purchaseOrder;
                });
            },
        );
    }

    /**
     * Ganti header terpilih PO Draft (supplier/contract/currency/
     * order_date/notes bila kuncinya ada pada payload; proyek
     * tidak berubah) dan ganti seluruh baris dari `lines`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_ORDER_NOT_DRAFT | PURCHASE_ORDER_NO_LINES | SUPPLIER_NOT_USABLE | CONTRACT_OUT_OF_SCOPE | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | PURCHASE_ORDER_LINE_MATERIAL_MISMATCH | PURCHASE_ORDER_LINE_RAB_MISMATCH | PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     * @throws ValidationException Bila field wajib tidak valid
     */
    public function updateDraftLines(int $purchaseOrderId, array $data, User $actor): PurchaseOrder
    {
        $purchaseOrder = $this->findPurchaseOrder($purchaseOrderId);
        $this->assertWithinStrictScope($actor, $purchaseOrder);
        $project = $this->findProject((int) $purchaseOrder->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($purchaseOrder);

        $supplierId = array_key_exists('supplier_id', $data)
            ? $this->resolveUsableSupplierId($data['supplier_id'], $project)
            : $this->resolveUsableSupplierId($purchaseOrder->supplier_id, $project);
        $contractId = array_key_exists('contract_id', $data)
            ? $this->resolveContractId($data['contract_id'], $project)
            : $this->resolveContractId($purchaseOrder->contract_id, $project);
        $currencyCode = array_key_exists('currency_code', $data)
            ? $this->resolveCurrencyCode($data['currency_code'], $project)
            : $this->resolveCurrencyCode($purchaseOrder->currency_code, $project);
        $orderDate = $this->resolveUpdateOrderDate($purchaseOrder, $data);
        $notesPresent = array_key_exists('notes', $data);
        $notes = $notesPresent ? $this->normalizeNullableText($data['notes']) : null;

        $lines = $this->resolveLines($data['lines'] ?? null, $project, $purchaseOrderId);

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            $actorId,
            function () use ($purchaseOrderId, $actor, $supplierId, $contractId, $currencyCode, $orderDate, $notesPresent, $notes, $lines): PurchaseOrder {
                return DB::transaction(function () use ($purchaseOrderId, $actor, $supplierId, $contractId, $currencyCode, $orderDate, $notesPresent, $notes, $lines): PurchaseOrder {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockPurchaseOrder($purchaseOrderId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    // Guard kumulatif dihitung ulang dari DB terkini
                    // (baris PO lain dapat berubah sejak validasi awal).
                    $this->assertWithinRequestQuantities($lines, $purchaseOrderId);

                    $locked->supplier_id = $supplierId;
                    $locked->contract_id = $contractId;
                    $locked->currency_code = $currencyCode;
                    $locked->order_date = $orderDate;

                    if ($notesPresent) {
                        $locked->notes = $notes;
                    }

                    $locked->save();

                    foreach ($locked->lines()->get() as $oldLine) {
                        // Penggantian baris adalah bagian perubahan
                        // draft header, bukan perubahan tersendiri.
                        $oldLine->suppressNextAuditLog();
                        $oldLine->delete();
                    }

                    foreach ($lines as $line) {
                        static::createLine($locked, $line);
                    }

                    return $locked;
                });
            },
        );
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

        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil withinScope terhadap aktor eksplisit di sini.
        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Supplier usable untuk PO material: wajib terisi, ditemukan
     * tanpa trashed, aktif, se-company dengan proyek, dan
     * cabangnya kompatibel strict terhadap `branch_id` proyek.
     *
     * @throws DomainException SUPPLIER_NOT_USABLE
     */
    private function resolveUsableSupplierId(mixed $value, Project $project): int
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('SUPPLIER_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak supplier terarsip.
        $supplier = Supplier::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($supplier === null
            || ! $supplier->is_active
            || (int) $supplier->company_id !== (int) $project->company_id) {
            throw new DomainException('SUPPLIER_NOT_USABLE');
        }

        if ($project->branch_id !== null
            && ($supplier->branch_id === null || (int) $supplier->branch_id !== (int) $project->branch_id)) {
            throw new DomainException('SUPPLIER_NOT_USABLE');
        }

        return (int) $supplier->id;
    }

    /**
     * Kontrak opsional: bila terisi wajib ditemukan tanpa trashed
     * dan milik proyek yang sama (se-company terhadap proyek).
     *
     * @throws DomainException CONTRACT_OUT_OF_SCOPE
     */
    private function resolveContractId(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('CONTRACT_OUT_OF_SCOPE');
        }

        $contract = Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($contract === null
            || (int) $contract->project_id !== (int) $project->id
            || (int) $contract->company_id !== (int) $project->company_id) {
            throw new DomainException('CONTRACT_OUT_OF_SCOPE');
        }

        return (int) $contract->id;
    }

    /**
     * Mata uang PO: kosong memakai `projects.currency_code`; bila
     * terisi wajib sama dengan currency default service atau ada
     * di tabel `currencies` (pola ProjectService/TenderService).
     *
     * @throws ValidationException
     */
    private function resolveCurrencyCode(mixed $value, Project $project): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            $projectCurrency = strtoupper(trim((string) $project->currency_code));

            return $projectCurrency !== '' ? $projectCurrency : $this->currencyService->defaultCurrency();
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'currency_code' => ['Mata uang tidak dikenal.'],
            ]);
        }

        $code = strtoupper(trim($value));

        if ($code !== $this->currencyService->defaultCurrency()
            && ! Currency::query()->where('code', $code)->exists()) {
            throw ValidationException::withMessages([
                'currency_code' => ['Mata uang tidak dikenal.'],
            ]);
        }

        return $code;
    }

    /**
     * Tanggal pesanan untuk update: kunci `order_date` pada payload
     * divalidasi parse ketat; tanpa kunci memakai nilai tersimpan.
     *
     * @throws ValidationException
     */
    private function resolveUpdateOrderDate(PurchaseOrder $purchaseOrder, array $data): string
    {
        if (array_key_exists('order_date', $data)) {
            return (string) $this->parseStrictDate($data['order_date'], 'order_date', true);
        }

        $stored = $purchaseOrder->order_date;

        if ($stored instanceof DateTimeInterface) {
            return $stored->format('Y-m-d');
        }

        return (string) $this->parseStrictDate($stored, 'order_date', true);
    }

    /**
     * Validasi penuh daftar baris tanpa menulis apa pun (dipakai
     * createDraft dan updateDraftLines), termasuk guard kumulatif
     * anti-over-order. Mengembalikan baris ter-resolve siap tulis;
     * `unit_id` diambil dari material ter-resolve.
     *
     * @return list<array{material: Material, rab_item_id: ?int, purchase_request_line: ?PurchaseRequestLine, quantity: string, unit_price: string}>
     *
     * @throws DomainException PURCHASE_ORDER_NO_LINES | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | PURCHASE_ORDER_LINE_MATERIAL_MISMATCH | PURCHASE_ORDER_LINE_RAB_MISMATCH | PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY
     * @throws ValidationException Bila quantity/harga baris tidak valid
     */
    private function resolveLines(mixed $rawLines, Project $project, ?int $excludePurchaseOrderId): array
    {
        if (! is_array($rawLines) || $rawLines === []) {
            throw new DomainException('PURCHASE_ORDER_NO_LINES');
        }

        $lines = [];

        foreach (array_values($rawLines) as $index => $rawLine) {
            if (! is_array($rawLine)) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['Baris PO tidak valid.'],
                ]);
            }

            $material = $this->resolveUsableMaterial($rawLine['material_id'] ?? null, $project);
            $rabItemId = $this->resolveRabItemId($rawLine['rab_item_id'] ?? null, $project);
            $requestLine = $this->resolvePurchaseRequestLine(
                $rawLine['purchase_request_line_id'] ?? null,
                $project,
                $material,
                $rabItemId,
            );

            $lines[] = [
                'material' => $material,
                'rab_item_id' => $rabItemId,
                'purchase_request_line' => $requestLine,
                'quantity' => $this->requirePositiveQuantity($rawLine['quantity'] ?? null, "lines.{$index}.quantity"),
                'unit_price' => $this->requireNonNegativeMoney($rawLine['unit_price'] ?? null, "lines.{$index}.unit_price"),
            ];
        }

        $this->assertWithinRequestQuantities($lines, $excludePurchaseOrderId);

        return $lines;
    }

    /**
     * Rujukan baris MRQ opsional: bila terisi wajib baris MRQ yang
     * ada tanpa trashed, induknya Submitted dan se-proyek, dan
     * materialnya sama dengan material baris PO (satu kode
     * `PURCHASE_ORDER_LINE_MATERIAL_MISMATCH` untuk seluruh
     * invaliditas itu, pola Task 2); bila kedua rab_item_id
     * terisi wajib sama.
     *
     * @throws DomainException PURCHASE_ORDER_LINE_MATERIAL_MISMATCH | PURCHASE_ORDER_LINE_RAB_MISMATCH
     */
    private function resolvePurchaseRequestLine(mixed $value, Project $project, Material $material, ?int $rabItemId): ?PurchaseRequestLine
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('PURCHASE_ORDER_LINE_MATERIAL_MISMATCH');
        }

        $line = PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($line === null) {
            throw new DomainException('PURCHASE_ORDER_LINE_MATERIAL_MISMATCH');
        }

        $request = PurchaseRequest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $line->purchase_request_id);

        if ($request === null
            || $request->status !== PurchaseRequest::STATUS_SUBMITTED
            || (int) $request->project_id !== (int) $project->id
            || (int) $line->material_id !== (int) $material->id) {
            throw new DomainException('PURCHASE_ORDER_LINE_MATERIAL_MISMATCH');
        }

        if ($rabItemId !== null
            && $line->rab_item_id !== null
            && (int) $line->rab_item_id !== $rabItemId) {
            throw new DomainException('PURCHASE_ORDER_LINE_RAB_MISMATCH');
        }

        return $line;
    }

    /**
     * Guard anti-over-order per baris MRQ: existing (baris PO pada
     * PO selain Cancelled dan selain PO yang dikecualikan) +
     * seluruh payload tidak boleh melampaui kuantitas baris MRQ.
     *
     * @param  list<array{purchase_request_line: ?PurchaseRequestLine, quantity: string}>  $lines
     *
     * @throws DomainException PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY
     */
    private function assertWithinRequestQuantities(array $lines, ?int $excludePurchaseOrderId): void
    {
        $payloadByRequestLine = [];
        $limits = [];

        foreach ($lines as $line) {
            $requestLine = $line['purchase_request_line'];

            if ($requestLine === null) {
                continue;
            }

            $requestLineId = (int) $requestLine->id;
            $limits[$requestLineId] = bcadd((string) $requestLine->quantity, '0', 4);
            $payloadByRequestLine[$requestLineId] = bcadd(
                $payloadByRequestLine[$requestLineId] ?? '0.0000',
                $line['quantity'],
                4,
            );
        }

        foreach ($payloadByRequestLine as $requestLineId => $payloadQuantity) {
            if (bccomp($payloadQuantity, $limits[$requestLineId], 4) > 0) {
                throw new DomainException('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY');
            }

            $existingQuantity = $this->existingOrderedQuantity($requestLineId, $excludePurchaseOrderId);
            $total = bcadd($existingQuantity, $payloadQuantity, 4);

            if (bccomp($total, $limits[$requestLineId], 4) > 0) {
                throw new DomainException('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY');
            }
        }
    }

    /**
     * Jumlah kuantitas baris PO yang sudah tersimpan untuk satu
     * baris MRQ: hanya baris tidak terarsip pada PO tidak
     * terarsip berstatus selain Cancelled (Draft termasuk).
     */
    private function existingOrderedQuantity(int $requestLineId, ?int $excludePurchaseOrderId): string
    {
        $query = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('purchase_order_lines.deleted_at')
            ->where('purchase_request_line_id', $requestLineId)
            ->whereHas('purchaseOrder', static function (Builder $query): void {
                $query->where('status', '!=', PurchaseOrder::STATUS_CANCELLED);
            });

        if ($excludePurchaseOrderId !== null) {
            $query->where('purchase_order_id', '!=', $excludePurchaseOrderId);
        }

        $total = '0.0000';

        foreach ($query->get() as $line) {
            $total = bcadd($total, bcadd((string) $line->quantity, '0', 4), 4);
        }

        return $total;
    }

    /**
     * Material usable untuk baris PO baru: ditemukan tanpa
     * trashed, aktif, se-company dengan proyek, dan cabangnya
     * kompatibel strict terhadap `branch_id` proyek (pola Task 1).
     *
     * @throws DomainException MATERIAL_NOT_USABLE
     */
    private function resolveUsableMaterial(mixed $value, Project $project): Material
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak material terarsip.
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
     * RabItem rujukan opsional: bila terisi wajib ditemukan tanpa
     * trashed, se-proyek dengan proyek header, dan se-company.
     * Status revisi induk sengaja tidak diperiksa.
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     */
    private function resolveRabItemId(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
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

        return (int) $rabItem->id;
    }

    /**
     * Kuantitas wajib > 0 skala 4. Bentuk eksponen dan
     * non-numerik ditolak SEBELUM bcmath (bcadd menolak string
     * eksponen dengan ValueError).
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
     * Harga satuan wajib >= 0 skala 2 (nol dibolehkan), pola
     * adaptasi `decimalString` TenderService tanpa penolakan nol
     * dari `requirePositiveMoney`.
     *
     * @throws ValidationException
     */
    private function requireNonNegativeMoney(mixed $value, string $field): string
    {
        $normalized = $this->normalizeStrictDecimal($value, $field, 2, 'Harga satuan harus berupa angka dan tidak boleh negatif.');

        if (bccomp($normalized, '0', 2) < 0) {
            throw ValidationException::withMessages([
                $field => ['Harga satuan harus berupa angka dan tidak boleh negatif.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Normalisasi desimal ketat untuk input baru: hanya draf
     * desimal polos (`123`, `123.45`, `.5`, bertanda) sebagai
     * string, atau int/float asli. Bentuk eksponen ('1e3'),
     * pemisah ribuan, dan non-numerik ditolak ValidationException
     * per field sebelum bcmath.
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
     * Tanggal wajib parse ketat Y-m-d pola ScheduleService
     * (createFromFormat '!Y-m-d' + round-trip), atau opsional
     * bila $required false. Helper lax dilarang untuk input baru.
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

    /**
     * Tulis satu baris PO milik header; audit generik baris
     * ditekan karena kelahiran baris adalah bagian pembuatan/
     * pengubahan Draft header (pola transmittal).
     *
     * @param  array{material: Material, rab_item_id: ?int, purchase_request_line: ?PurchaseRequestLine, quantity: string, unit_price: string}  $line
     */
    private static function createLine(PurchaseOrder $purchaseOrder, array $line): void
    {
        $row = new PurchaseOrderLine([
            'company_id' => (int) $purchaseOrder->company_id,
            'branch_id' => $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            'purchase_order_id' => (int) $purchaseOrder->id,
            'material_id' => (int) $line['material']->id,
            'rab_item_id' => $line['rab_item_id'],
            'purchase_request_line_id' => $line['purchase_request_line'] !== null ? (int) $line['purchase_request_line']->id : null,
            // Snapshot satuan dari material saat baris dibuat.
            'unit_id' => (int) $line['material']->unit_id,
            'quantity' => $line['quantity'],
            'unit_price' => $line['unit_price'],
            'received_quantity' => '0.0000',
            'certified_quantity' => '0.0000',
        ]);
        $row->suppressNextAuditLog();
        $row->save();
    }

    /**
     * @throws DomainException PURCHASE_ORDER_NOT_DRAFT
     */
    private function assertDraft(PurchaseOrder $purchaseOrder): void
    {
        if ($purchaseOrder->status !== PurchaseOrder::STATUS_DRAFT) {
            throw new DomainException('PURCHASE_ORDER_NOT_DRAFT');
        }
    }

    private function findPurchaseOrder(int $purchaseOrderId): PurchaseOrder
    {
        return PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($purchaseOrderId);
    }

    /**
     * Ambil satu header terkunci untuk mutator konkuren-aman
     * (pola DocumentTransmittalService::lockTransmittal). Wajib
     * dipanggil di dalam DB::transaction.
     */
    private function lockPurchaseOrder(int $purchaseOrderId): PurchaseOrder
    {
        /** @var PurchaseOrder */
        return PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($purchaseOrderId);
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

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch PO.');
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
