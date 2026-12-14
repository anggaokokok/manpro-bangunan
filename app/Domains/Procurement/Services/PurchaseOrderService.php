<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Currency\Models\Currency;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah dan penerbit PO material dan
 * subkontraktor: `createDraft` (material) dan
 * `createSubcontractorDraft` (Task 5 Tahap 4) serta
 * `updateDraftLines`, penerbitan `issue()` (nomor P-12 +
 * snapshot kurs) dan `cancel()` (Task 4 Tahap 4). PO subkon
 * lahir dengan header `type = subcontractor`, `supplier_id`
 * null, dan baris yang menempel `RabItem` pekerjaan (bukan
 * material master); penerbitannya memakai jalur yang sama
 * dengan PO material kecuali gate material-kritis dilewati
 * karena tidak ada baris material. Sertifikasi subkon dan
 * timbul hutang adalah ranah Task 9, bukan service ini pada
 * tahap ini.
 *
 * PO lahir sebagai Draft tanpa nomor: `number` dan
 * `exchange_rate_to_project` tetap null sepanjang Draft dan
 * penomoran P-12 hanya dialokasikan saat terbit lewat `issue()`.
 *
 * Gate material-kritis TIDAK ditegakkan di Draft: baris material
 * `is_critical` boleh masuk Draft tanpa MaterialApproval Approved.
 * Gate itu ditegakkan `issue()` yang membaca flag `is_critical`
 * TERKINI dari master saat terbit (material yang di-flip kritis
 * sesudah Draft wajib Approved; yang diturunkan lagi tidak digate).
 *
 * Urutan `issue()` dikunci (semua pemeriksaan SEBELUM nomor
 * dialokasikan): muat PO tanpa global scope, aktor `withinScope`
 * strict, proyek tidak Closed, status wajib Draft, PO wajib
 * minimal satu baris, pemeriksaan ulang usability (supplier,
 * kontrak se-proyek tidak terarsip, material per baris), re-check
 * MRQ induk setiap baris masih Submitted (`PURCHASE_REQUEST_NOT_
 * SUBMITTED` fail-closed; brief Task 4 tidak menamai kode ini
 * sehingga dipakai pola kode MRQ existing), gate per baris
 * kritis via `MaterialApprovalService::assertApprovedFor` persis
 * signature-nya, snapshot kurs `CurrencyService::snapshotRate`
 * (null -> `EXCHANGE_RATE_NOT_FOUND`), alokasi nomor
 * `DocumentNumberService::next(..., 'purchase_order', at:
 * order_date)`, lalu satu transaksi tulis: kunci header
 * `lockForUpdate`, periksa ulang status masih Draft pada instance
 * terkunci, tulis Issued + nomor + snapshot + issued_by/at dan
 * tepat satu audit manual `issued` (observer generik ditekan).
 * `issue()` TIDAK memanggil `PeriodLockService::ensureOpen`:
 * `order_date` adalah tanggal komitmen, bukan posting periode.
 * Baris PO beku sesudah terbit (`updateDraftLines` menolak
 * non-Draft).
 *
 * `cancel()` bertahap per lahirnya tabel (Interfaces Task 4
 * mengikat, diperluas Task 7): dari Draft boleh (pola Task 4);
 * dari Issued kini boleh SELAMA belum ada GoodsReceipt yang
 * merujuk PO ini — keberadaan penerimaan (Draft maupun Confirmed)
 * menolak dengan `PURCHASE_ORDER_NOT_CANCELLABLE`, karena stok
 * mungkin sudah masuk dan penerimaan Draft tidak boleh yatim di
 * bawah PO yang dibatalkan. Cek Payable menyusul Task 9 pada
 * method yang sama. Completed dan Cancelled selalu
 * `PURCHASE_ORDER_NOT_CANCELLABLE`. Efek Cancelled + tepat satu
 * audit manual `cancelled`; nomor yang sudah terbit tidak pernah
 * dipakai ulang.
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
 * terkunci dan baris MRQ terkait dikunci terurut id (Task 10).
 * `createDraft`/`createSubcontractorDraft` mengunci baris proyek
 * PERTAMA di dalam transaksi penulis lalu me-resolusi ulang
 * baris dari angka terkunci (guard kumulatif sesudah
 * serialisasi per proyek; fail-fast sebelum transaksi tetap
 * dipertahankan); `issue()` menjalankan ulang gate kritis/MRQ/
 * usable pada instance terkunci sesudah lock header PO —
 * kegagalan recheck me-rollback dan nomor P-12 yang sudah
 * teralokasi hangus sebagai gap registry yang sah. Residu yang
 * diterima sadar: balapan cancel MRQ (mengunci header MRQ,
 * bukan proyek) vs createDraft PO tidak tertutup oleh kunci
 * proyek, tetapi issue() yang diperkeras menutup akibat
 * operasionalnya.
 *
 * Baris subkon (`createSubcontractorDraft` dan cabang subkon
 * `updateDraftLines` berdasar type tersimpan): `rab_item_id`
 * wajib per baris (kosong -> ValidationException field
 * `lines.{i}.rab_item_id`), se-proyek dan tidak terarsip else
 * `RAB_ITEM_NOT_USABLE`; kunci `material_id`/
 * `purchase_request_line_id` pada payload dengan nilai terisi
 * -> ValidationException field terkait (baris subkon tidak
 * pernah bermaterial, tidak ada baris hibrida); `unit_id`
 * disnapshot dari `RabItem.unit_id`; quantity/harga pola validasi
 * baris material yang sama. Subkontraktor wajib usable (ada,
 * tidak terarsip, aktif, se-company dan cabangnya kompatibel
 * strict terhadap proyek) else `SUBCONTRACTOR_NOT_USABLE`;
 * spesialisasi subkontraktor hanya data master, tidak
 * digerbang. Guard volume RAB: jumlah qty seluruh baris pada PO
 * bertipe `subcontractor` berstatus selain `Cancelled`
 * (termasuk Draft; baris terarsip dikecualikan) per
 * `rab_item_id`, ditambah seluruh payload, tidak boleh
 * melampaui `RabItem.volume` (bccomp skala 4) else
 * `SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME`;
 * `updateDraftLines` mengecualikan PO-nya sendiri. `issue()`
 * untuk type subkon melewati gate material dan re-check MRQ,
 * memeriksa ulang usability subkontraktor dan RabItem per
 * baris, lalu nomor/snapshot/transaksi identik.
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
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly CurrencyService $currencyService,
        private readonly DocumentNumberService $documentNumberService,
        private readonly MaterialApprovalService $materialApprovalService,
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
            function () use ($attributes, $data, $project): PurchaseOrder {
                return DB::transaction(function () use ($attributes, $data, $project): PurchaseOrder {
                    // Hardening Task 10: baris proyek dikunci
                    // PERTAMA (pola lockProject), Closed dicek pada
                    // instance terkunci, baris MRQ terkait dikunci
                    // terurut id, lalu baris di-resolusi ulang dari
                    // angka terkunci sesudah serialisasi per proyek
                    // sebelum header+baris ditulis.
                    $lockedProject = $this->lockProject((int) $project->id);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->lockPurchaseRequestLinesForLineIds(
                        $this->purchaseRequestLineIdsFromRawLines($data['lines'] ?? null),
                    );
                    $lockedLines = $this->resolveLines($data['lines'] ?? null, $lockedProject, null);

                    $purchaseOrder = PurchaseOrder::create($attributes);

                    foreach ($lockedLines as $line) {
                        static::createLine($purchaseOrder, $line);
                    }

                    return $purchaseOrder;
                });
            },
        );
    }

    /**
     * Buat PO subkontraktor Draft untuk proyek, termasuk seluruh
     * baris awal dari `lines` (list<array{rab_item_id, quantity,
     * unit_price}>). `$data`: project_id, contract_id?,
     * subcontractor_id, currency_code?, order_date, notes?,
     * lines[]. Header lahir `type = subcontractor`,
     * `supplier_id` null, `number` null, status Draft; validasi
     * header lain dan urutan scope/Closed persis pola
     * `createDraft`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PURCHASE_ORDER_NO_LINES | SUBCONTRACTOR_NOT_USABLE | CONTRACT_OUT_OF_SCOPE | RAB_ITEM_NOT_USABLE | SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila field wajib tidak valid
     */
    public function createSubcontractorDraft(array $data, User $actor): PurchaseOrder
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);

        $subcontractorId = $this->resolveUsableSubcontractorId($data['subcontractor_id'] ?? null, $project);
        $contractId = $this->resolveContractId($data['contract_id'] ?? null, $project);
        $currencyCode = $this->resolveCurrencyCode($data['currency_code'] ?? null, $project);
        $orderDate = $this->parseStrictDate($data['order_date'] ?? null, 'order_date', true);
        $lines = $this->resolveSubcontractorLines($data['lines'] ?? null, $project, null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'contract_id' => $contractId,
            'type' => PurchaseOrder::TYPE_SUBCONTRACTOR,
            'supplier_id' => null,
            'subcontractor_id' => $subcontractorId,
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
            function () use ($attributes, $data, $project): PurchaseOrder {
                return DB::transaction(function () use ($attributes, $data, $project): PurchaseOrder {
                    // Hardening Task 10: pola createDraft — proyek
                    // terkunci paling pertama, Closed pada instance
                    // terkunci, RabItem terkait dikunci terurut id,
                    // lalu resolusi ulang guard volume RAB dari
                    // angka terkunci sebelum tulis.
                    $lockedProject = $this->lockProject((int) $project->id);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->lockRabItemsForLineIds(
                        $this->rabItemIdsFromRawLines($data['lines'] ?? null),
                    );
                    $lockedLines = $this->resolveSubcontractorLines($data['lines'] ?? null, $lockedProject, null);

                    $purchaseOrder = PurchaseOrder::create($attributes);

                    foreach ($lockedLines as $line) {
                        static::createSubcontractorLine($purchaseOrder, $line);
                    }

                    return $purchaseOrder;
                });
            },
        );
    }

    /**
     * Ganti header terpilih PO Draft (supplier untuk material /
     * subcontractor untuk subkon, contract/currency/order_date/
     * notes bila kuncinya ada pada payload; proyek dan type
     * tidak berubah — cabang validasi baris berdasar type
     * tersimpan) dan ganti seluruh baris dari `lines`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_ORDER_NOT_DRAFT | PURCHASE_ORDER_NO_LINES | SUPPLIER_NOT_USABLE | SUBCONTRACTOR_NOT_USABLE | CONTRACT_OUT_OF_SCOPE | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | PURCHASE_ORDER_LINE_MATERIAL_MISMATCH | PURCHASE_ORDER_LINE_RAB_MISMATCH | PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY | SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME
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

        // Cabang berdasar type header tersimpan: payload tidak
        // dapat mengubah type PO.
        $isSubcontractor = $purchaseOrder->type === PurchaseOrder::TYPE_SUBCONTRACTOR;

        $supplierId = $isSubcontractor
            ? null
            : (array_key_exists('supplier_id', $data)
                ? $this->resolveUsableSupplierId($data['supplier_id'], $project)
                : $this->resolveUsableSupplierId($purchaseOrder->supplier_id, $project));
        $subcontractorId = $isSubcontractor
            ? (array_key_exists('subcontractor_id', $data)
                ? $this->resolveUsableSubcontractorId($data['subcontractor_id'], $project)
                : $this->resolveUsableSubcontractorId($purchaseOrder->subcontractor_id, $project))
            : null;
        $contractId = array_key_exists('contract_id', $data)
            ? $this->resolveContractId($data['contract_id'], $project)
            : $this->resolveContractId($purchaseOrder->contract_id, $project);
        $currencyCode = array_key_exists('currency_code', $data)
            ? $this->resolveCurrencyCode($data['currency_code'], $project)
            : $this->resolveCurrencyCode($purchaseOrder->currency_code, $project);
        $orderDate = $this->resolveUpdateOrderDate($purchaseOrder, $data);
        $notesPresent = array_key_exists('notes', $data);
        $notes = $notesPresent ? $this->normalizeNullableText($data['notes']) : null;

        $lines = $isSubcontractor
            ? $this->resolveSubcontractorLines($data['lines'] ?? null, $project, $purchaseOrderId)
            : $this->resolveLines($data['lines'] ?? null, $project, $purchaseOrderId);

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            $actorId,
            function () use ($purchaseOrderId, $actor, $isSubcontractor, $supplierId, $subcontractorId, $contractId, $currencyCode, $orderDate, $notesPresent, $notes, $lines): PurchaseOrder {
                return DB::transaction(function () use ($purchaseOrderId, $actor, $isSubcontractor, $supplierId, $subcontractorId, $contractId, $currencyCode, $orderDate, $notesPresent, $notes, $lines): PurchaseOrder {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockPurchaseOrder($purchaseOrderId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    // Baris MRQ/RabItem yang menyentuh guard
                    // kumulatif dikunci terurut id sesudah header
                    // PO (urutan header->baris existing tidak
                    // dibalik; Task 10), lalu guard dihitung ulang
                    // dari angka terkunci.
                    if ($isSubcontractor) {
                        $this->lockRabItemsForLineIds($this->rabItemIdsFromResolvedLines($lines));
                    } else {
                        $this->lockPurchaseRequestLinesForLineIds($this->purchaseRequestLineIdsFromResolvedLines($lines));
                    }

                    // Guard kumulatif dihitung ulang dari DB terkini
                    // (baris PO lain dapat berubah sejak validasi awal).
                    if ($isSubcontractor) {
                        $this->assertWithinRabVolumes($lines, $purchaseOrderId);
                    } else {
                        $this->assertWithinRequestQuantities($lines, $purchaseOrderId);
                    }

                    $locked->supplier_id = $supplierId;
                    $locked->subcontractor_id = $subcontractorId;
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
                        if ($isSubcontractor) {
                            static::createSubcontractorLine($locked, $line);
                        } else {
                            static::createLine($locked, $line);
                        }
                    }

                    return $locked;
                });
            },
        );
    }

    /**
     * Terbitkan PO Draft (material atau subkon): sejajarkan
     * urutan Interfaces Task 4 persis — scope strict, proyek
     * tidak Closed (`PROJECT_CLOSED`), status wajib Draft,
     * minimal satu baris, usable ulang pihak/kontrak/baris,
     * re-check MRQ induk dan gate kritis terkini (khusus
     * material), snapshot kurs, nomor P-12, lalu satu
     * transaksi terkunci menulis Issued + nomor + snapshot +
     * issued_by/at dengan tepat satu audit manual `issued`.
     * Untuk type `subcontractor` gate material dan re-check MRQ
     * dilewati (tidak ada baris material); usability ulang
     * memeriksa subkontraktor (`SUBCONTRACTOR_NOT_USABLE`) dan
     * RabItem per baris. Tanpa `PeriodLockService::ensureOpen`
     * (`order_date` bukan posting periode).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_ORDER_NOT_DRAFT | PURCHASE_ORDER_NO_LINES | SUPPLIER_NOT_USABLE | SUBCONTRACTOR_NOT_USABLE | CONTRACT_OUT_OF_SCOPE | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | PURCHASE_REQUEST_NOT_SUBMITTED | MATERIAL_APPROVAL_REQUIRED | EXCHANGE_RATE_NOT_FOUND
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     */
    public function issue(int $purchaseOrderId, User $actor): PurchaseOrder
    {
        $purchaseOrder = $this->findPurchaseOrder($purchaseOrderId);
        $this->assertWithinStrictScope($actor, $purchaseOrder);
        $project = $this->findProject((int) $purchaseOrder->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($purchaseOrder);

        $lines = $purchaseOrder->lines()->get();

        if ($lines->isEmpty()) {
            throw new DomainException('PURCHASE_ORDER_NO_LINES');
        }

        if ($purchaseOrder->type === PurchaseOrder::TYPE_SUBCONTRACTOR) {
            $this->resolveUsableSubcontractorId($purchaseOrder->subcontractor_id, $project);
            $this->resolveContractId($purchaseOrder->contract_id, $project);
            $this->assertSubcontractorLinesStillUsable($lines, $project);
        } else {
            $this->resolveUsableSupplierId($purchaseOrder->supplier_id, $project);
            $this->resolveContractId($purchaseOrder->contract_id, $project);
            $resolvedLines = $this->resolveIssuableLines($lines, $project);
            $this->assertCriticalMaterialsApproved($resolvedLines, $project);
        }

        $orderDate = $this->parseStrictDate($purchaseOrder->order_date, 'order_date', true);
        $at = new DateTimeImmutable((string) $orderDate);

        $rate = $this->currencyService->snapshotRate(
            (string) $purchaseOrder->currency_code,
            (string) $project->currency_code,
            $at,
            (int) $project->company_id,
        );

        if ($rate === null) {
            throw new DomainException('EXCHANGE_RATE_NOT_FOUND');
        }

        $exchangeRateToProject = bcadd($rate, '0', 6);

        $companyId = (int) $purchaseOrder->company_id;
        $branchId = $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Nomor dialokasikan SEBELUM transaksi tulis dibuka (P-12);
        // seluruh pemeriksaan di atas selesai lebih dulu sehingga
        // penolakan bisnis tidak membakar nomor.
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'purchase_order',
                at: $at,
            ),
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($purchaseOrderId, $actor, $actorId, $number, $exchangeRateToProject): PurchaseOrder {
                return DB::transaction(function () use ($purchaseOrderId, $actor, $actorId, $number, $exchangeRateToProject): PurchaseOrder {
                    // Keputusan otoritatif pada instance terkunci:
                    // issue konkuren kedua gagal di sini, bukan
                    // menulis nomor/status ganda untuk PO yang sama.
                    $locked = $this->lockPurchaseOrder($purchaseOrderId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $lockedProject = $this->findProject((int) $locked->project_id);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertDraft($locked);

                    // Recheck gate pada instance terkunci (Task 10):
                    // fail-fast sebelum alokasi nomor tidak cukup
                    // karena MRQ/flag kritis/usable dapat berubah
                    // di antara fail-fast dan kunci header.
                    // Kegagalan di sini me-rollback transaksi;
                    // nomor P-12 yang sudah teralokasi hangus
                    // sebagai gap registry yang sah.
                    $lockedLines = $locked->lines()->get();

                    if ($locked->type === PurchaseOrder::TYPE_SUBCONTRACTOR) {
                        $this->resolveUsableSubcontractorId($locked->subcontractor_id, $lockedProject);
                        $this->resolveContractId($locked->contract_id, $lockedProject);
                        $this->assertSubcontractorLinesStillUsable($lockedLines, $lockedProject);
                    } else {
                        $this->resolveUsableSupplierId($locked->supplier_id, $lockedProject);
                        $this->resolveContractId($locked->contract_id, $lockedProject);
                        $resolvedLockedLines = $this->resolveIssuableLines($lockedLines, $lockedProject);
                        $this->assertCriticalMaterialsApproved($resolvedLockedLines, $lockedProject);
                    }

                    $beforeStatus = (string) $locked->status;

                    $locked->status = PurchaseOrder::STATUS_ISSUED;
                    $locked->number = $number;
                    $locked->exchange_rate_to_project = $exchangeRateToProject;
                    $locked->issued_by = $actorId;
                    $locked->issued_at = now();
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'issued', ['status' => $beforeStatus], [
                        'status' => PurchaseOrder::STATUS_ISSUED,
                        'number' => $number,
                        'exchange_rate_to_project' => $exchangeRateToProject,
                        'issued_by' => $actorId,
                        'issued_at' => $locked->issued_at->format('Y-m-d H:i:s'),
                    ], $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * Batalkan PO. Dari Draft maupun Issued boleh selama belum
     * ada GoodsReceipt (Task 7 untuk Issued, ruling Task 8 untuk
     * Draft; cek Payable menyusul Task 9 pada method yang sama);
     * dari Completed atau Cancelled selalu
     * `PURCHASE_ORDER_NOT_CANCELLABLE`. Tepat satu audit
     * manual `cancelled`.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_ORDER_NOT_CANCELLABLE
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     */
    public function cancel(int $purchaseOrderId, User $actor): PurchaseOrder
    {
        $purchaseOrder = $this->findPurchaseOrder($purchaseOrderId);
        $this->assertWithinStrictScope($actor, $purchaseOrder);
        $this->assertProjectNotClosed($this->findProject((int) $purchaseOrder->project_id));
        $this->assertCancellable($purchaseOrder);

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            $actorId,
            function () use ($purchaseOrderId, $actor, $actorId): PurchaseOrder {
                return DB::transaction(function () use ($purchaseOrderId, $actor, $actorId): PurchaseOrder {
                    // Keputusan otoritatif pada instance terkunci
                    // (pola transisi MRQ/transmittal).
                    $locked = $this->lockPurchaseOrder($purchaseOrderId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertCancellable($locked);

                    $beforeStatus = (string) $locked->status;

                    $locked->status = PurchaseOrder::STATUS_CANCELLED;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'cancelled', ['status' => $beforeStatus], [
                        'status' => PurchaseOrder::STATUS_CANCELLED,
                    ], $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * Baris segar untuk penerbitan (baris sudah dipastikan tidak
     * kosong di `issue()`): material tiap baris masih usable saat
     * terbit, dan MRQ induk tiap rujukan masih Submitted
     * se-proyek sematerial (re-check ruling: MRQ yang di-cancel
     * sesudah Draft menolak issue fail-closed sebelum nomor).
     *
     * @param  Collection<int, PurchaseOrderLine>  $lines
     * @return list<array{line: PurchaseOrderLine, material: Material}>
     *
     * @throws DomainException MATERIAL_NOT_USABLE | PURCHASE_REQUEST_NOT_SUBMITTED
     */
    private function resolveIssuableLines(Collection $lines, Project $project): array
    {
        $resolved = [];

        foreach ($lines as $line) {
            $material = $this->resolveUsableMaterial($line->material_id, $project);
            $this->assertRelatedRequestStillIssuable($line, $project, $material);

            $resolved[] = [
                'line' => $line,
                'material' => $material,
            ];
        }

        return $resolved;
    }

    /**
     * Recheck usability baris subkon saat terbit (pola recheck
     * material pada jalur material): RabItem tiap baris wajib
     * masih ada tanpa trashed, se-proyek, dan se-company.
     * Baris subkon tanpa RabItem (hanya mungkin lewat data
     * termanipulasi di luar service) ditolak fail-closed
     * dengan kode yang sama sebelum nomor.
     *
     * @param  Collection<int, PurchaseOrderLine>  $lines
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     */
    private function assertSubcontractorLinesStillUsable(Collection $lines, Project $project): void
    {
        foreach ($lines as $line) {
            $this->resolveUsableRabItem($line->rab_item_id, $project);
        }
    }

    /**
     * Re-check rujukan MRQ satu baris PO saat terbit: baris MRQ
     * dan induknya wajib ada tanpa trashed, induk Submitted
     * se-proyek, dan material sama. Kode `PURCHASE_REQUEST_NOT_
     * SUBMITTED` mengikuti pola kode status existing
     * (`MATERIAL_APPROVAL_NOT_SUBMITTED`/`RAB_REVISION_NOT_
     * SUBMITTED`); brief Task 4 tidak menamai kode re-check ini.
     *
     * @throws DomainException PURCHASE_REQUEST_NOT_SUBMITTED
     */
    private function assertRelatedRequestStillIssuable(PurchaseOrderLine $line, Project $project, Material $material): void
    {
        if ($line->purchase_request_line_id === null) {
            return;
        }

        $requestLine = PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $line->purchase_request_line_id);

        if ($requestLine === null) {
            throw new DomainException('PURCHASE_REQUEST_NOT_SUBMITTED');
        }

        $request = PurchaseRequest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $requestLine->purchase_request_id);

        if ($request === null
            || $request->status !== PurchaseRequest::STATUS_SUBMITTED
            || (int) $request->project_id !== (int) $project->id
            || (int) $requestLine->material_id !== (int) $material->id) {
            throw new DomainException('PURCHASE_REQUEST_NOT_SUBMITTED');
        }
    }

    /**
     * Gate material-kritis saat terbit: hanya baris yang
     * materialnya `is_critical === true` SAAT INI (material segar
     * dari master, bukan snapshot Draft) yang wajib submittal
     * Approved, lewat `assertApprovedFor` persis signature Task 2
     * (asimetri parameter null apa adanya). Kegagalan pertama
     * melempar `MATERIAL_APPROVAL_REQUIRED` sebelum nomor.
     *
     * @param  list<array{line: PurchaseOrderLine, material: Material}>  $resolvedLines
     *
     * @throws DomainException MATERIAL_APPROVAL_REQUIRED
     */
    private function assertCriticalMaterialsApproved(array $resolvedLines, Project $project): void
    {
        foreach ($resolvedLines as $resolved) {
            $material = $resolved['material'];

            if ($material->is_critical !== true) {
                continue;
            }

            $line = $resolved['line'];

            $this->materialApprovalService->assertApprovedFor(
                (int) $material->id,
                (int) $project->id,
                $line->rab_item_id !== null ? (int) $line->rab_item_id : null,
                $line->purchase_request_line_id !== null ? (int) $line->purchase_request_line_id : null,
            );
        }
    }

    /**
     * Aturan cancel bertahap (staging final Task 9): Draft dan
     * Issued boleh selama belum ada GoodsReceipt yang merujuk
     * PO ini (perluasan Task 7 untuk Issued, diperluas ruling
     * Task 8 untuk Draft — penerimaan Draft maupun Confirmed
     * sama-sama mengunci, agar tidak ada GR yatim yang tak
     * pernah bisa confirm) dan belum ada Payable untuk PO ini
     * (perluasan Task 9 — hutang yang sudah timbul dari
     * penerimaan supplier maupun sertifikasi subkon mengunci
     * cancel dari status mana pun yang dapat di-cancel);
     * Completed dan Cancelled selalu ditolak. Preseden
     * PROJECT_CLOSED tetap di tangan pemanggil (`cancel()`
     * memeriksa Closed sebelum method ini, ruling Task 4).
     *
     * @throws DomainException PURCHASE_ORDER_NOT_CANCELLABLE
     */
    private function assertCancellable(PurchaseOrder $purchaseOrder): void
    {
        $cancellableStatus = $purchaseOrder->status === PurchaseOrder::STATUS_DRAFT
            || $purchaseOrder->status === PurchaseOrder::STATUS_ISSUED;

        if ($cancellableStatus
            && ! $this->purchaseOrderHasGoodsReceipt((int) $purchaseOrder->id)
            && ! $this->purchaseOrderHasPayable((int) $purchaseOrder->id)) {
            return;
        }

        throw new DomainException('PURCHASE_ORDER_NOT_CANCELLABLE');
    }

    /**
     * Keberadaan penerimaan tidak terarsip yang merujuk PO ini
     * (Draft maupun Confirmed): keduanya mengunci cancel dari
     * Draft maupun Issued. Lookup tanpa global scope konteks ambient.
     */
    private function purchaseOrderHasGoodsReceipt(int $purchaseOrderId): bool
    {
        return GoodsReceipt::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('purchase_order_id', $purchaseOrderId)
            ->exists();
    }

    /**
     * Keberadaan hutang yang merujuk PO ini (Task 9): hutang
     * supplier lahir hanya dari penerimaan Confirmed (yang
     * sudah mengunci lewat cek GoodsReceipt di atas) dan hutang
     * subkon dari sertifikasi parsial pada PO yang masih Issued
     * — cek ini menutup jalur subkon itu. Payable sengaja tanpa
     * SoftDeletes, jadi tidak ada baris terarsip yang
     * dikecualikan. Lookup tanpa global scope konteks ambient.
     */
    private function purchaseOrderHasPayable(int $purchaseOrderId): bool
    {
        return Payable::query()
            ->withoutGlobalScopes()
            ->where('purchase_order_id', $purchaseOrderId)
            ->exists();
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * header dan beraktor $actorId, apa pun CompanyContext
     * pemanggil saat ini (pola PurchaseRequestService).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(PurchaseOrder $purchaseOrder, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            $actorId,
            function () use ($purchaseOrder, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    PurchaseOrder::class,
                    (int) $purchaseOrder->id,
                    $before,
                    $after,
                    $actorId,
                );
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
     * Subkontraktor usable untuk PO subkon: wajib terisi,
     * ditemukan tanpa trashed, aktif, se-company dengan proyek,
     * dan cabangnya kompatibel strict terhadap `branch_id`
     * proyek (pola `resolveUsableSupplierId`). Spesialisasi
     * subkontraktor sengaja tidak digerbang (hanya data master).
     *
     * @throws DomainException SUBCONTRACTOR_NOT_USABLE
     */
    private function resolveUsableSubcontractorId(mixed $value, Project $project): int
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('SUBCONTRACTOR_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas BranchScope dan
        // SoftDeletingScope, jadi whereNull('deleted_at')
        // eksplisit menolak subkontraktor terarsip.
        $subcontractor = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($subcontractor === null
            || ! $subcontractor->is_active
            || (int) $subcontractor->company_id !== (int) $project->company_id) {
            throw new DomainException('SUBCONTRACTOR_NOT_USABLE');
        }

        if ($project->branch_id !== null
            && ($subcontractor->branch_id === null || (int) $subcontractor->branch_id !== (int) $project->branch_id)) {
            throw new DomainException('SUBCONTRACTOR_NOT_USABLE');
        }

        return (int) $subcontractor->id;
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
     * Validasi penuh daftar baris subkon tanpa menulis apa pun
     * (dipakai `createSubcontractorDraft` dan cabang subkon
     * `updateDraftLines`), termasuk guard volume RAB.
     * Mengembalikan baris ter-resolve siap tulis; `unit_id`
     * diambil dari RabItem ter-resolve. Kunci material/MRQ pada
     * payload dengan nilai terisi ditolak ValidationException
     * per field terkait sebelum pemeriksaan lain per baris,
     * sehingga tidak ada baris hibrida; nilai null/kosong pada
     * kunci itu diterima dan tidak pernah mengisi baris.
     *
     * @return list<array{rab_item: RabItem, rab_item_id: int, quantity: string, unit_price: string}>
     *
     * @throws DomainException PURCHASE_ORDER_NO_LINES | RAB_ITEM_NOT_USABLE | SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME
     * @throws ValidationException Bila rab_item_id kosong, kunci material/MRQ terisi, atau quantity/harga baris tidak valid
     */
    private function resolveSubcontractorLines(mixed $rawLines, Project $project, ?int $excludePurchaseOrderId): array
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

            foreach (['material_id', 'purchase_request_line_id'] as $materialKey) {
                if (array_key_exists($materialKey, $rawLine)
                    && $rawLine[$materialKey] !== null
                    && $rawLine[$materialKey] !== '') {
                    throw ValidationException::withMessages([
                        "lines.{$index}.{$materialKey}" => ["Baris subkontraktor tidak boleh berisi {$materialKey}."],
                    ]);
                }
            }

            $rabItemValue = $rawLine['rab_item_id'] ?? null;

            if ($rabItemValue === null || $rabItemValue === '') {
                throw ValidationException::withMessages([
                    "lines.{$index}.rab_item_id" => ['Item RAB pekerjaan wajib diisi untuk baris subkontraktor.'],
                ]);
            }

            $rabItem = $this->resolveUsableRabItem($rabItemValue, $project);

            $lines[] = [
                'rab_item' => $rabItem,
                'rab_item_id' => (int) $rabItem->id,
                'quantity' => $this->requirePositiveQuantity($rawLine['quantity'] ?? null, "lines.{$index}.quantity"),
                'unit_price' => $this->requireNonNegativeMoney($rawLine['unit_price'] ?? null, "lines.{$index}.unit_price"),
            ];
        }

        $this->assertWithinRabVolumes($lines, $excludePurchaseOrderId);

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
     * Guard volume RAB untuk baris subkon: existing (baris pada PO
     * bertipe subcontractor selain Cancelled dan selain PO yang
     * dikecualikan) + seluruh payload tidak boleh melampaui
     * `RabItem.volume` per `rab_item_id` (bccomp skala 4, pola
     * guard anti-over-order material).
     *
     * @param  list<array{rab_item: RabItem, quantity: string}>  $lines
     *
     * @throws DomainException SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME
     */
    private function assertWithinRabVolumes(array $lines, ?int $excludePurchaseOrderId): void
    {
        $payloadByRabItem = [];
        $limits = [];

        foreach ($lines as $line) {
            $rabItemId = (int) $line['rab_item']->id;
            $limits[$rabItemId] = bcadd((string) $line['rab_item']->volume, '0', 4);
            $payloadByRabItem[$rabItemId] = bcadd(
                $payloadByRabItem[$rabItemId] ?? '0.0000',
                $line['quantity'],
                4,
            );
        }

        foreach ($payloadByRabItem as $rabItemId => $payloadQuantity) {
            if (bccomp($payloadQuantity, $limits[$rabItemId], 4) > 0) {
                throw new DomainException('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME');
            }

            $existingQuantity = $this->existingSubcontractorQuantity($rabItemId, $excludePurchaseOrderId);
            $total = bcadd($existingQuantity, $payloadQuantity, 4);

            if (bccomp($total, $limits[$rabItemId], 4) > 0) {
                throw new DomainException('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME');
            }
        }
    }

    /**
     * Jumlah kuantitas baris subkon yang sudah tersimpan untuk
     * satu RabItem: hanya baris tidak terarsip pada PO bertipe
     * subcontractor tidak terarsip berstatus selain Cancelled
     * (Draft termasuk; baris PO material tidak pernah dihitung
     * terhadap volume RAB).
     */
    private function existingSubcontractorQuantity(int $rabItemId, ?int $excludePurchaseOrderId): string
    {
        $query = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('purchase_order_lines.deleted_at')
            ->where('rab_item_id', $rabItemId)
            ->whereHas('purchaseOrder', static function (Builder $query): void {
                $query->where('type', PurchaseOrder::TYPE_SUBCONTRACTOR)
                    ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED);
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

        return (int) $this->resolveUsableRabItem($value, $project)->id;
    }

    /**
     * RabItem usable untuk baris baru / recheck terbit: wajib
     * ditemukan tanpa trashed, se-proyek dengan proyek header,
     * dan se-company. Status revisi induk sengaja tidak
     * diperiksa (Global Constraints).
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
     * Tulis satu baris subkon milik header; audit generik baris
     * ditekan seperti `createLine`. Baris subkon tidak pernah
     * bermaterial/MRQ; `unit_id` adalah snapshot
     * `RabItem.unit_id` saat baris dibuat.
     *
     * @param  array{rab_item: RabItem, rab_item_id: int, quantity: string, unit_price: string}  $line
     */
    private static function createSubcontractorLine(PurchaseOrder $purchaseOrder, array $line): void
    {
        $row = new PurchaseOrderLine([
            'company_id' => (int) $purchaseOrder->company_id,
            'branch_id' => $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            'purchase_order_id' => (int) $purchaseOrder->id,
            'material_id' => null,
            'rab_item_id' => $line['rab_item_id'],
            'purchase_request_line_id' => null,
            // Snapshot satuan dari RabItem saat baris dibuat.
            'unit_id' => (int) $line['rab_item']->unit_id,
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
     * Ambil proyek terkunci untuk penulis Draft (pola
     * `FinancialTransactionService::lockProject`/
     * `StockOpnameService::lockProject`): baris proyek dikunci
     * `lockForUpdate` agar pemeriksaan ulang Closed dan guard
     * kumulatif otoritatif pada angka terkunci sesudah dua
     * createDraft konkuren terserialisasi per proyek. Wajib
     * dipanggil di dalam DB::transaction.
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

    /**
     * Kunci baris MRQ terkait guard kumulatif terurut id
     * (lockForUpdate kelompok, pola existing) di dalam transaksi
     * yang sama. Id tak dikenal tidak menghasilkan kunci —
     * resolusi ulang sesudahnya yang menolaknya.
     *
     * @param  list<int>  $ids
     */
    private function lockPurchaseRequestLinesForLineIds(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Kunci RabItem terkait guard volume terurut id
     * (lockForUpdate kelompok, pola existing) di dalam transaksi
     * yang sama.
     *
     * @param  list<int>  $ids
     */
    private function lockRabItemsForLineIds(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Id baris MRQ dari payload mentah untuk penguncian sebelum
     * resolusi ulang; ekstraksi defensif murni (tanpa validasi —
     * resolusi ulang yang memutuskan validitas).
     *
     * @return list<int>
     */
    private function purchaseRequestLineIdsFromRawLines(mixed $rawLines): array
    {
        if (! is_array($rawLines)) {
            return [];
        }

        $ids = [];

        foreach ($rawLines as $rawLine) {
            if (! is_array($rawLine)) {
                continue;
            }

            $value = $rawLine['purchase_request_line_id'] ?? null;

            if (! is_bool($value) && is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Id RabItem dari payload mentah subkon untuk penguncian
     * sebelum resolusi ulang (ekstraksi defensif, pola di atas).
     *
     * @return list<int>
     */
    private function rabItemIdsFromRawLines(mixed $rawLines): array
    {
        if (! is_array($rawLines)) {
            return [];
        }

        $ids = [];

        foreach ($rawLines as $rawLine) {
            if (! is_array($rawLine)) {
                continue;
            }

            $value = $rawLine['rab_item_id'] ?? null;

            if (! is_bool($value) && is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Id baris MRQ dari baris ter-resolve untuk penguncian di
     * `updateDraftLines` sesudah header terkunci.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<int>
     */
    private function purchaseRequestLineIdsFromResolvedLines(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            $requestLine = $line['purchase_request_line'] ?? null;

            if ($requestLine instanceof PurchaseRequestLine) {
                $ids[] = (int) $requestLine->id;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Id RabItem dari baris subkon ter-resolve untuk penguncian
     * di `updateDraftLines` sesudah header terkunci.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<int>
     */
    private function rabItemIdsFromResolvedLines(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            $rabItemId = $line['rab_item_id'] ?? null;

            if (! is_bool($rabItemId) && is_numeric($rabItemId) && (int) $rabItemId > 0) {
                $ids[] = (int) $rabItemId;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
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
