<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Satu-satunya pembuat hutang (Payable) Tahap 4: titik hutang
 * adalah momen kontraktual, bukan pembayaran kas (Tahap 7).
 *
 * Jalur supplier: `recordForGoodsReceiptLine()` dipanggil
 * `GoodsReceiptService::confirm()` (Task 7) di dalam transaksi
 * confirm yang sama, persis sesudah `StockService::recordReceiptIn`
 * per baris (C-8) — penerimaan, stok, dan hutang ditulis atomik;
 * kegagalan di titik mana pun sesudahnya me-rollback ketiganya
 * bersama-sama (nomor penerimaan yang sudah dialokasikan boleh
 * hangus sebagai gap registry P-12). Gerbang periode jalur ini
 * sudah diperiksa confirm pada `received_date` yang sama
 * (Task 7 langkah 3), jadi method ini tidak memeriksa
 * `ensureOpen` ulang. Konteks dibaca seluruhnya dari baris PO
 * terhubung: qty = qty baris penerimaan, harga = unit_price
 * baris PO, currency = header PO, payable_date =
 * received_date penerimaan, supplier dari header PO, rab dari
 * baris PO. Audit kelahiran baris hutang mengikuti observer
 * generik (tanpa audit manual `created` duplikat, C-8).
 *
 * Jalur subkon: `recordSubcontractorCertification()` adalah
 * titik timbul hutang subkontraktor — pernyataan jumlah jasa
 * yang diserahkan per baris PO subkon sebagaimana payload
 * pemanggil. Tidak ada entitas sertifikasi/progres baru dan
 * tidak ada pemeriksa fisik progres pada tahap ini (verifikasi
 * fisik adalah ranah Tahap 5). Urutan dikunci (pola mutator
 * terkunci existing): muat baris PO + header PO, scope strict
 * aktor terhadap PO, proyek tidak Closed (PROJECT_CLOSED —
 * preseden Task 4: Closed diperiksa sebelum kode domain lain),
 * baris wajib milik PO subcontractor
 * (PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE), PO wajib
 * Issued (Draft/Cancelled -> PURCHASE_ORDER_NOT_ISSUED; PO
 * Completed sesudah sertifikasi penuh lolos ke guard kumulatif
 * dan ditolak sisa-nol), qty > 0 skala 4 (ValidationException
 * field `quantity`), tanggal parse ketat Y-m-d
 * (ValidationException field `certification_date`), lalu
 * `ensureOpen` pada tanggal sertifikasi SEBELUM tulis apa pun.
 * Satu transaksi: kunci header PO lalu seluruh baris PO
 * (`lockForUpdate`, urutan kunci yang sama dengan confirm agar
 * tidak deadlock), ulang scope/Closed/type/status dan
 * `ensureOpen` pada instance terkunci (pola dua-kali: fail-fast
 * pra-transaksi dipertahankan, periode yang tertutup di
 * jendelanya menolak sebelum penjumlahan kumulatif), lalu guard
 * kumulatif dari angka terkunci (certified_quantity + qty ini
 * <= quantity PO else
 * SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY), naikkan
 * `certified_quantity` (audit generik baris ditekan, pola
 * received_quantity di confirm), tulis Payable Open, dan bila
 * seluruh baris PO kini tersertifikasi penuh PO menjadi
 * Completed dengan satu audit manual `completed` pada PO
 * (pola Task 7). Tidak ada pembayaran/pelunasan apa pun:
 * setiap Payable lahir berstatus Open.
 *
 * Scope baca lenient, mutasi strict (pola entitas baru);
 * `outstandingByCurrency()` adalah baca murni (histori proyek
 * Closed tetap dapat dibaca).
 */
class PayableService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly PeriodLockService $periodLockService,
    ) {}

    /**
     * Tulis hutang supplier untuk satu baris penerimaan yang
     * baru saja di-stock-in oleh confirm. Wajib dipanggil di
     * dalam transaksi confirm Task 7 (di dalam runWith scope
     * penerimaan, sesudah recordReceiptIn baris ini) — kegagalan
     * sesudah panggilan ini di dalam transaksi yang sama
     * me-rollback penerimaan, stok, dan hutang bersama-sama.
     * Tidak memeriksa periode ulang (confirm sudah memeriksa
     * pada received_date yang sama).
     *
     * Guard internal fail-closed (hardening Tahap 8) pada record
     * yang dimuat ulang di sini, sebelum Payable ditulis: aktor
     * strict terhadap PO, proyek pemilik tidak Closed, PO bertipe
     * material, penerimaan berstatus Confirmed dan milik PO itu
     * (baris PO-nya baris PO header penerimaan), status PO
     * Issued/Completed, dan qty baris > 0 skala 4. Pada jalur
     * confirm seluruh guard lolos oleh konstruksi transaksi
     * confirm (status GR sudah Confirmed tersimpan sebelum
     * panggilan per baris, PO Issued, aktor sudah strict, proyek
     * sudah tidak Closed); panggilan langsung di luar confirm
     * ditolak domain, bukan menulis hutang parsial.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict PO
     * @throws DomainException PROJECT_CLOSED | PAYABLE_REQUIRES_MATERIAL_PURCHASE_ORDER | PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED | GOODS_RECEIPT_LINE_OUT_OF_SCOPE | PURCHASE_ORDER_NOT_ISSUED | PAYABLE_QUANTITY_INVALID
     * @throws ModelNotFoundException Bila baris PO/PO/penerimaan/proyek asal tidak ada/terarsip
     */
    public function recordForGoodsReceiptLine(GoodsReceiptLine $line, User $actor): Payable
    {
        $purchaseOrderLine = $this->findPurchaseOrderLine((int) $line->purchase_order_line_id);
        $purchaseOrder = $this->findPurchaseOrder((int) $purchaseOrderLine->purchase_order_id);
        $goodsReceipt = $this->findGoodsReceipt((int) $line->goods_receipt_id);

        $this->assertWithinStrictScope($actor, $purchaseOrder);
        $this->assertProjectNotClosed($this->findProject((int) $purchaseOrder->project_id));

        if ($purchaseOrder->type !== PurchaseOrder::TYPE_MATERIAL) {
            throw new DomainException('PAYABLE_REQUIRES_MATERIAL_PURCHASE_ORDER');
        }

        if ($goodsReceipt->status !== GoodsReceipt::STATUS_CONFIRMED) {
            throw new DomainException('PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED');
        }

        if ((int) $goodsReceipt->purchase_order_id !== (int) $purchaseOrder->id) {
            throw new DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE');
        }

        if ($purchaseOrder->status !== PurchaseOrder::STATUS_ISSUED
            && $purchaseOrder->status !== PurchaseOrder::STATUS_COMPLETED) {
            throw new DomainException('PURCHASE_ORDER_NOT_ISSUED');
        }

        if (bccomp(bcadd((string) $line->quantity, '0', 4), '0', 4) <= 0) {
            throw new DomainException('PAYABLE_QUANTITY_INVALID');
        }

        $payableDate = $goodsReceipt->received_date instanceof DateTimeInterface
            ? $goodsReceipt->received_date->format('Y-m-d')
            : (string) $goodsReceipt->received_date;

        return Payable::create([
            'company_id' => (int) $purchaseOrder->company_id,
            'branch_id' => $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            'project_id' => (int) $purchaseOrder->project_id,
            'purchase_order_id' => (int) $purchaseOrder->id,
            'purchase_order_line_id' => (int) $purchaseOrderLine->id,
            'goods_receipt_line_id' => (int) $line->id,
            'supplier_id' => $purchaseOrder->supplier_id !== null ? (int) $purchaseOrder->supplier_id : null,
            'subcontractor_id' => null,
            'rab_item_id' => $purchaseOrderLine->rab_item_id !== null ? (int) $purchaseOrderLine->rab_item_id : null,
            'quantity' => bcadd((string) $line->quantity, '0', 4),
            'unit_price' => bcadd((string) $purchaseOrderLine->unit_price, '0', 2),
            'currency_code' => (string) $purchaseOrder->currency_code,
            'payable_date' => $payableDate,
            'status' => Payable::STATUS_OPEN,
            'notes' => null,
        ]);
    }

    /**
     * Catat sertifikasi jasa subkontraktor untuk satu baris PO:
     * naikkan `certified_quantity` baris PO dan timbulkan hutang
     * Open sebesar qty tersertifikasi x unit_price baris PO,
     * dalam satu transaksi terkunci header PO. PO yang seluruh
     * barisnya tersertifikasi penuh menjadi Completed (audit
     * manual `completed`).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict PO
     * @throws DomainException PROJECT_CLOSED | PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE | PURCHASE_ORDER_NOT_ISSUED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY
     * @throws ModelNotFoundException Bila baris PO/PO/proyek tidak ada/terarsip
     * @throws ValidationException Bila quantity/tanggal tidak valid
     */
    public function recordSubcontractorCertification(
        int $purchaseOrderLineId,
        string $certifiedQuantity,
        string $certificationDate,
        User $actor,
        ?string $notes = null,
    ): Payable {
        $purchaseOrderLine = $this->findPurchaseOrderLine($purchaseOrderLineId);
        $purchaseOrder = $this->findPurchaseOrder((int) $purchaseOrderLine->purchase_order_id);
        $this->assertWithinStrictScope($actor, $purchaseOrder);
        $project = $this->findProject((int) $purchaseOrder->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertSubcontractorPurchaseOrder($purchaseOrder);
        $this->assertCertifiableStatus($purchaseOrder);

        $quantity = $this->requirePositiveQuantity($certifiedQuantity, 'quantity');
        $payableDate = $this->parseStrictDate($certificationDate, 'certification_date', true);

        // Gerbang periode SEBELUM tulis apa pun (C-7): tanggal
        // sertifikasi wajib berada pada periode Open.
        $this->periodLockService->ensureOpen(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            (int) $purchaseOrder->project_id,
            new DateTimeImmutable((string) $payableDate),
        );

        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedNotes = $this->normalizeNullableText($notes);

        return $this->companyContext->runWith(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            $actorId,
            function () use ($purchaseOrderLineId, $purchaseOrder, $actor, $actorId, $quantity, $payableDate, $normalizedNotes): Payable {
                return DB::transaction(function () use ($purchaseOrderLineId, $purchaseOrder, $actor, $actorId, $quantity, $payableDate, $normalizedNotes): Payable {
                    // Keputusan otoritatif pada instance terkunci:
                    // header PO dikunci lebih dulu, lalu seluruh
                    // baris PO — urutan kunci yang sama dengan
                    // confirm penerimaan agar tidak deadlock.
                    $lockedPurchaseOrder = $this->lockPurchaseOrder((int) $purchaseOrder->id);
                    $lockedLines = $this->lockPurchaseOrderLines((int) $lockedPurchaseOrder->id);
                    $lockedLine = $lockedLines[$purchaseOrderLineId] ?? $this->lockPurchaseOrderLine($purchaseOrderLineId);

                    $this->assertWithinStrictScope($actor, $lockedPurchaseOrder);
                    $this->assertProjectNotClosed($this->findProject((int) $lockedPurchaseOrder->project_id));
                    $this->assertSubcontractorPurchaseOrder($lockedPurchaseOrder);
                    $this->assertCertifiableStatus($lockedPurchaseOrder);

                    // Pemeriksaan ulang periode di dalam kunci
                    // (pola dua-kali): periode yang tertutup di
                    // jendela sesudah fail-fast pra-transaksi
                    // menolak di sini, sebelum penjumlahan
                    // kumulatif dan tulisan apa pun.
                    $this->periodLockService->ensureOpen(
                        (int) $lockedPurchaseOrder->company_id,
                        $lockedPurchaseOrder->branch_id !== null ? (int) $lockedPurchaseOrder->branch_id : null,
                        (int) $lockedPurchaseOrder->project_id,
                        new DateTimeImmutable((string) $payableDate),
                    );

                    $cumulative = bcadd((string) $lockedLine->certified_quantity, $quantity, 4);

                    if (bccomp($cumulative, bcadd((string) $lockedLine->quantity, '0', 4), 4) > 0) {
                        throw new DomainException('SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY');
                    }

                    // certified_quantity adalah progres sertifikasi
                    // yang ditulis transaksi ini; audit generik
                    // baris ditekan (pembuatan Payable di bawah
                    // adalah audit perubahannya, pola confirm).
                    $lockedLine->certified_quantity = $cumulative;
                    $lockedLine->suppressNextAuditLog();
                    $lockedLine->save();
                    $lockedLines[(int) $lockedLine->id] = $lockedLine;

                    $payable = Payable::create([
                        'company_id' => (int) $lockedPurchaseOrder->company_id,
                        'branch_id' => $lockedPurchaseOrder->branch_id !== null ? (int) $lockedPurchaseOrder->branch_id : null,
                        'project_id' => (int) $lockedPurchaseOrder->project_id,
                        'purchase_order_id' => (int) $lockedPurchaseOrder->id,
                        'purchase_order_line_id' => (int) $lockedLine->id,
                        'goods_receipt_line_id' => null,
                        'supplier_id' => null,
                        'subcontractor_id' => $lockedPurchaseOrder->subcontractor_id !== null ? (int) $lockedPurchaseOrder->subcontractor_id : null,
                        'rab_item_id' => $lockedLine->rab_item_id !== null ? (int) $lockedLine->rab_item_id : null,
                        'quantity' => $quantity,
                        'unit_price' => bcadd((string) $lockedLine->unit_price, '0', 2),
                        'currency_code' => (string) $lockedPurchaseOrder->currency_code,
                        'payable_date' => (string) $payableDate,
                        'status' => Payable::STATUS_OPEN,
                        'notes' => $normalizedNotes,
                    ]);

                    $this->completePurchaseOrderIfFullyCertified($lockedPurchaseOrder, $lockedLines, $actorId);

                    return $payable;
                });
            },
        );
    }

    /**
     * Sisa hutang pada satu proyek per mata uang payable:
     * jumlah bcadd 2dp atas sisa (`computedAmount()` dikurangi
     * Σ `allocation_amount` kas `payable_payment` tertaut,
     * bcsub 2dp) seluruh Payable berstatus Open|PartiallyPaid
     * milik proyek, terfilter pihak bila diberikan (tepat satu
     * filter pihak boleh terisi). Payable Paid menyumbang nol
     * dan dikeluarkan (statusnya); sisa tidak pernah negatif
     * karena plafon pembayaran Task 5. Sebelum ada pembayaran,
     * sisa sama dengan nominal penuh (perilaku Tahap 4 utuh).
     * Baca murni tanpa scope aktor — histori proyek Closed tetap
     * dapat dibaca; tanpa pemeriksaan Closed. Key hasil
     * terurut currency_code.
     *
     * @return array<string, string> mis. ['IDR' => '6000000.00']
     *
     * @throws InvalidArgumentException Bila supplierId dan subcontractorId sama-sama terisi
     */
    public function outstandingByCurrency(int $projectId, ?int $supplierId = null, ?int $subcontractorId = null): array
    {
        if ($supplierId !== null && $subcontractorId !== null) {
            throw new InvalidArgumentException('Filter pihak outstandingByCurrency hanya boleh satu: supplier atau subcontractor, bukan keduanya.');
        }

        $query = Payable::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->whereIn('status', [Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID]);

        if ($supplierId !== null) {
            $query->where('supplier_id', $supplierId);
        }

        if ($subcontractorId !== null) {
            $query->where('subcontractor_id', $subcontractorId);
        }

        $totals = [];

        foreach ($query->get() as $payable) {
            $remaining = bcsub(
                bcadd($payable->computedAmount(), '0', 2),
                $this->paidAmountForPayable((int) $payable->id),
                2,
            );

            if (bccomp($remaining, '0', 2) <= 0) {
                continue;
            }

            $currency = (string) $payable->currency_code;
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', $remaining, 2);
        }

        ksort($totals);

        $normalized = [];

        foreach ($totals as $currency => $total) {
            $normalized[$currency] = bcadd($total, '0', 2);
        }

        return $normalized;
    }

    /**
     * Kumulatif terbayar satu payable: Σ `allocation_amount`
     * kas berkategori `payable_payment` tertaut, bcadd 2dp
     * (`0.00` bila belum ada pembayaran).
     */
    private function paidAmountForPayable(int $payableId): string
    {
        $total = '0.00';
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('payable_id', $payableId)
            ->where('category', FinancialTransaction::CATEGORY_PAYABLE_PAYMENT)
            ->whereNotNull('allocation_amount')
            ->pluck('allocation_amount');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Evaluasi penyelesaian PO sesudah sertifikasi ini ditulis:
     * bila semua baris PO `certified_quantity == quantity`
     * (bccomp skala 4 pada instance terkunci), tulis Completed +
     * satu audit manual `completed` pada PO dalam transaksi yang
     * sama. PO parsial tetap Issued. (Pola
     * GoodsReceiptService::completePurchaseOrderIfFullyReceived.)
     *
     * @param  array<int, PurchaseOrderLine>  $lockedLines
     */
    private function completePurchaseOrderIfFullyCertified(PurchaseOrder $lockedPurchaseOrder, array $lockedLines, int $actorId): void
    {
        $fullyCertified = $lockedLines !== [];

        foreach ($lockedLines as $lockedLine) {
            if (bccomp(bcadd((string) $lockedLine->certified_quantity, '0', 4), bcadd((string) $lockedLine->quantity, '0', 4), 4) !== 0) {
                $fullyCertified = false;
                break;
            }
        }

        if (! $fullyCertified) {
            return;
        }

        $beforeStatus = (string) $lockedPurchaseOrder->status;
        $lockedPurchaseOrder->status = PurchaseOrder::STATUS_COMPLETED;
        $lockedPurchaseOrder->suppressNextAuditLog();
        $lockedPurchaseOrder->save();

        $this->writePurchaseOrderAudit($lockedPurchaseOrder, 'completed', ['status' => $beforeStatus], [
            'status' => PurchaseOrder::STATUS_COMPLETED,
        ], $actorId);
    }

    /**
     * @throws DomainException PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE
     */
    private function assertSubcontractorPurchaseOrder(PurchaseOrder $purchaseOrder): void
    {
        if ($purchaseOrder->type !== PurchaseOrder::TYPE_SUBCONTRACTOR) {
            throw new DomainException('PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE');
        }
    }

    /**
     * PO Draft/Cancelled tidak dapat disertifikasi
     * (`PURCHASE_ORDER_NOT_ISSUED`). PO Completed (sesudah
     * sertifikasi penuh) lolos ke sini dan ditolak guard
     * kumulatif sisa-nol di dalam transaksi.
     *
     * @throws DomainException PURCHASE_ORDER_NOT_ISSUED
     */
    private function assertCertifiableStatus(PurchaseOrder $purchaseOrder): void
    {
        if ($purchaseOrder->status !== PurchaseOrder::STATUS_ISSUED
            && $purchaseOrder->status !== PurchaseOrder::STATUS_COMPLETED) {
            throw new DomainException('PURCHASE_ORDER_NOT_ISSUED');
        }
    }

    /**
     * Kuantitas wajib > 0 skala 4. Bentuk eksponen dan
     * non-numerik ditolak SEBELUM bcmath (pola
     * GoodsReceiptService::requirePositiveQuantity).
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
     * Normalisasi desimal ketat untuk input baru: hanya draf
     * desimal polos (`123`, `123.45`, `.5`, bertanda) sebagai
     * string, atau int/float asli. Bentuk eksponen ('1e3'),
     * pemisah ribuan, dan non-numerik ditolak ValidationException
     * per field sebelum bcmath (pola GoodsReceiptService).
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

    private function findPurchaseOrderLine(int $purchaseOrderLineId): PurchaseOrderLine
    {
        return PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($purchaseOrderLineId);
    }

    private function findPurchaseOrder(int $purchaseOrderId): PurchaseOrder
    {
        return PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($purchaseOrderId);
    }

    private function findGoodsReceipt(int $goodsReceiptId): GoodsReceipt
    {
        return GoodsReceipt::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($goodsReceiptId);
    }

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * Ambil header PO terkunci untuk sertifikasi (pola
     * GoodsReceiptService::lockPurchaseOrder). Wajib dipanggil
     * di dalam DB::transaction.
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

    /**
     * Kunci seluruh baris PO (terurut id) untuk guard kumulatif
     * dan evaluasi penyelesaian dari angka terkunci. Wajib
     * dipanggil di dalam DB::transaction sesudah header PO
     * terkunci.
     *
     * @return array<int, PurchaseOrderLine>
     */
    private function lockPurchaseOrderLines(int $purchaseOrderId): array
    {
        $lines = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('purchase_order_id', $purchaseOrderId)
            ->lockForUpdate()
            ->orderBy('id')
            ->get();

        $locked = [];

        foreach ($lines as $line) {
            $locked[(int) $line->id] = $line;
        }

        return $locked;
    }

    /**
     * Ambil satu baris PO terkunci untuk sertifikasi bila
     * barisnya tidak ikut terpetakan dari lock seluruh baris.
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockPurchaseOrderLine(int $purchaseOrderLineId): PurchaseOrderLine
    {
        /** @var PurchaseOrderLine */
        return PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($purchaseOrderLineId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch purchase order.');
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

    /**
     * Tulis satu baris audit PO yang ter-scope company/branch PO
     * dengan aktor eksplisit (pola GoodsReceiptService).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writePurchaseOrderAudit(PurchaseOrder $purchaseOrder, string $event, array $before, array $after, int $actorId): void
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
}
