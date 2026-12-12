<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat penerimaan barang dan transisi lifecycle-nya:
 * Draft -> Confirmed. Draft tidak menggerakkan stok,
 * `received_quantity` baris PO, maupun nomor; stok benar-benar
 * masuk hanya pada `confirm()` lewat
 * StockService::recordReceiptIn di dalam transaksinya.
 *
 * PO Issued bertipe material adalah satu-satunya sumber penerimaan
 * material: `createDraft`/`replaceLines` menolak PO subkon
 * (`GOODS_RECEIPT_REQUIRES_MATERIAL_PO`) — sertifikasi subkon
 * (Task 9, hutang) adalah jalurnya, bukan penerimaan barang.
 * Pembuatan Draft terhadap PO yang masih Draft dibolehkan
 * (disiapkan mendahului terbit), tetapi `confirm()` menolak PO
 * yang belum Issued (`PURCHASE_ORDER_NOT_ISSUED`); PO Draft/
 * Completed/Cancelled tidak dapat menerima.
 *
 * Surat jalan adalah DocumentAttachment bertipe existing
 * `delivery_note` yang menempel pada GoodsReceipt lewat jalur
 * kanonis tunggal DocumentAttachmentService (storeFile -> attach
 * dengan kode proyek -> submit lampiran, pola
 * MaterialApprovalService::attachCertificate): seluruh pemeriksaan
 * bisnis (scope strict, proyek tidak Closed, status Draft)
 * selesai SEBELUM file disimpan, dan kegagalan attach() sesudah
 * kunci kanonis lahir membersihkan kunci itu sebelum exception
 * diteruskan — tidak ada jalur upload kedua. Attach boleh
 * dipanggil berulang (beberapa surat jalan per penerimaan);
 * `delivery_note_no` hanyalah nomor eksternal supplier sebagai
 * teks bebas. Scope baca lenient, mutasi strict; platform tanpa
 * filter list (resource/policy).
 *
 * Urutan `confirm()` dikunci (Interfaces Task 7 persis):
 * 1) muat penerimaan + PO + proyek, scope strict, proyek tidak
 *    Closed, status wajib Draft (`GOODS_RECEIPT_NOT_DRAFT`);
 * 2) PO wajib type material dan berstatus Issued
 *    (`PURCHASE_ORDER_NOT_ISSUED`);
 * 3) `PeriodLockService::ensureOpen` pada `received_date` —
 *    sebelum nomor dan sebelum movement apa pun (C-7; satu-satunya
 *    gerbang periode confirm, sehingga hook hutang supplier
 *    Task 9 di dalam transaksi yang sama tidak memeriksa periode
 *    ulang);
 * 4) surat jalan wajib memenuhi gate `usableForGate` (`DELIVERY_
 *    NOTE_REQUIRED`);
 * 5) baris >= 1, qty > 0, anti over-receipt: kumulatif qty
 *    penerimaan Confirmed per baris PO + qty baris ini <= quantity
 *    PO (bccomp skala 4) else `GOODS_RECEIPT_EXCEEDS_PO_QUANTITY`;
 * 6) alokasi nomor P-12 `next(..., 'goods_receipt', at:
 *    received_date)` SEBELUM transaksi tulis dibuka — nomor yang
 *    sudah dialokasikan boleh hangus sebagai gap registry bila
 *    transaksi kemudian gagal (protokol P-12);
 * 7) satu `DB::transaction`: kunci header PO dan seluruh baris PO
 *    terkait (`lockForUpdate`, pola transmittal), ulangi scope/
 *    Closed/status/type dan anti over-receipt dari angka terkunci
 *    (dua confirm konkuren tidak dapat sama-sama lolos), tulis
 *    Confirmed + nomor + confirmed_by/at dengan satu audit manual
 *    `confirmed` (observer generik ditekan), per baris naikkan
 *    `received_quantity` (bcadd skala 4) lalu
 *    `StockService::recordReceiptIn` dengan material/harga/
 *    RabItem/currency dari baris PO dan header PO — hutang
 *    supplier (Task 9, C-8) ditulis PayableService::
 *    recordForGoodsReceiptLine persis sesudah panggilan itu,
 *    di dalam transaksi yang sama — terakhir evaluasi:
 *    bila semua baris PO `received_quantity == quantity`, PO
 *    menjadi Completed dengan satu audit manual `completed`
 *    pada PO; PO parsial tetap Issued dan penerimaan sebagian
 *    berikutnya tetap sah. Movement IN membawa audit service
 *    existing-nya sendiri (observer generik di StockService);
 *    confirm tidak menduplikat audit per baris stok.
 *
 * Audit mengikuti observer generik pada create header; audit
 * generik baris ditekan sehingga pembuatan/penggantian baris
 * adalah bagian pembuatan/perubahan Draft header (pola
 * PurchaseOrderService). Tidak ada audit manual pada edit Draft.
 */
class GoodsReceiptService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly DocumentAttachmentService $attachmentService,
        private readonly DocumentNumberService $documentNumberService,
        private readonly PayableService $payableService,
        private readonly PeriodLockService $periodLockService,
        private readonly StockService $stockService,
    ) {}

    /**
     * Buat penerimaan Draft untuk satu PO material, termasuk seluruh
     * baris awal dari `lines` (list<array{purchase_order_line_id,
     * quantity}>). `$data`: purchase_order_id, received_date,
     * delivery_note_no?, notes?, lines[]. Company/branch/proyek
     * diturunkan dari PO; PO boleh masih Draft pada pembuatan ini
     * (gate Issued ada di `confirm()`).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict PO
     * @throws DomainException PROJECT_CLOSED | GOODS_RECEIPT_REQUIRES_MATERIAL_PO | GOODS_RECEIPT_NO_LINES | GOODS_RECEIPT_LINE_OUT_OF_SCOPE
     * @throws ModelNotFoundException Bila PO tidak ada/terarsip
     * @throws ValidationException Bila received_date/quantity baris tidak valid
     */
    public function createDraft(array $data, User $actor): GoodsReceipt
    {
        $purchaseOrder = $this->resolvePurchaseOrderForCreate($data, $actor);
        $project = $this->findProject((int) $purchaseOrder->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertMaterialPurchaseOrder($purchaseOrder);

        $receivedDate = $this->parseStrictDate($data['received_date'] ?? null, 'received_date', true);
        $lines = $this->resolveLines($data['lines'] ?? null, $purchaseOrder);

        $companyId = (int) $purchaseOrder->company_id;
        $branchId = $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $purchaseOrder->project_id,
            'purchase_order_id' => (int) $purchaseOrder->id,
            'number' => null,
            'status' => GoodsReceipt::STATUS_DRAFT,
            'received_date' => $receivedDate,
            'delivery_note_no' => $this->normalizeNullableText($data['delivery_note_no'] ?? null),
            'confirmed_by' => null,
            'confirmed_at' => null,
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes, $lines): GoodsReceipt {
                return DB::transaction(static function () use ($attributes, $lines): GoodsReceipt {
                    $goodsReceipt = GoodsReceipt::create($attributes);

                    foreach ($lines as $line) {
                        static::createLine($goodsReceipt, $line);
                    }

                    return $goodsReceipt;
                });
            },
        );
    }

    /**
     * Ganti seluruh baris penerimaan Draft dari `lines`
     * (list<array{purchase_order_line_id, quantity}>). Header
     * (PO/tanggal/nomor surat jalan/catatan) tidak berubah.
     *
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws AuthorizationException Bila aktor di luar scope strict penerimaan
     * @throws DomainException PROJECT_CLOSED | GOODS_RECEIPT_NOT_DRAFT | GOODS_RECEIPT_REQUIRES_MATERIAL_PO | GOODS_RECEIPT_NO_LINES | GOODS_RECEIPT_LINE_OUT_OF_SCOPE
     * @throws ModelNotFoundException Bila penerimaan tidak ada/terarsip
     * @throws ValidationException Bila quantity baris tidak valid
     */
    public function replaceLines(int $goodsReceiptId, array $lines, User $actor): GoodsReceipt
    {
        $goodsReceipt = $this->findGoodsReceipt($goodsReceiptId);
        $this->assertWithinStrictScope($actor, $goodsReceipt);
        $project = $this->findProject((int) $goodsReceipt->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($goodsReceipt);

        $purchaseOrder = $this->findPurchaseOrder((int) $goodsReceipt->purchase_order_id);
        $this->assertMaterialPurchaseOrder($purchaseOrder);
        $resolvedLines = $this->resolveLines($lines, $purchaseOrder);

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $goodsReceipt->company_id,
            $goodsReceipt->branch_id !== null ? (int) $goodsReceipt->branch_id : null,
            $actorId,
            function () use ($goodsReceiptId, $actor, $resolvedLines): GoodsReceipt {
                return DB::transaction(function () use ($goodsReceiptId, $actor, $resolvedLines): GoodsReceipt {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockGoodsReceipt($goodsReceiptId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    foreach ($locked->lines()->get() as $oldLine) {
                        // Penggantian baris adalah bagian perubahan
                        // draft header, bukan perubahan tersendiri.
                        $oldLine->suppressNextAuditLog();
                        $oldLine->delete();
                    }

                    foreach ($resolvedLines as $line) {
                        static::createLine($locked, $line);
                    }

                    return $locked;
                });
            },
        );
    }

    /**
     * Tempelkan surat jalan baru (`delivery_note`) pada penerimaan
     * Draft: storeFile kanonis -> attach (nomor register memakai
     * kode proyek) -> submit lampiran, seluruhnya dalam
     * runWith(scope penerimaan, aktor). Mengembalikan lampiran
     * berstatus Submitted. Boleh dipanggil berulang.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict penerimaan
     * @throws DomainException PROJECT_CLOSED | GOODS_RECEIPT_NOT_DRAFT
     * @throws ModelNotFoundException Bila penerimaan tidak ada/terarsip
     */
    public function attachDeliveryNote(int $goodsReceiptId, UploadedFile $file, User $actor): DocumentAttachment
    {
        $goodsReceipt = $this->findGoodsReceipt($goodsReceiptId);
        $this->assertWithinStrictScope($actor, $goodsReceipt);
        $project = $this->findProject((int) $goodsReceipt->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($goodsReceipt);

        $companyId = (int) $goodsReceipt->company_id;
        $branchId = $goodsReceipt->branch_id !== null ? (int) $goodsReceipt->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($goodsReceipt, $file, $actorId, $project, $branchId): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, (int) $goodsReceipt->company_id);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan,
                // agar tidak ada objek yatim (pola attachCertificate).
                // Kegagalan sesudah attach() sukses (submit lampiran)
                // tidak masuk cakupan ini: baris lampiran yang lahir
                // dari attach() masih Draft sampai submit sukses,
                // jadi ia dipertahankan sebagai Draft dan belum
                // memenuhi gate surat jalan sampai submit sukses.
                try {
                    $attachment = $this->attachmentService->attach(
                        GoodsReceipt::class,
                        (int) $goodsReceipt->id,
                        'delivery_note',
                        $filePath,
                        $actorId,
                        null,
                        (string) $project->code,
                        $branchId,
                        (int) $goodsReceipt->project_id,
                    );
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }

                $submitted = $this->attachmentService->submit((int) $attachment->id, $actorId);

                return $submitted->fresh() ?? $submitted;
            },
        );
    }

    /**
     * Konfirmasi penerimaan Draft: urutan dikunci Interfaces —
     * scope/Closed/Draft, PO material Issued, ensureOpen pada
     * received_date, gate surat jalan, anti over-receipt, alokasi
     * nomor, lalu satu transaksi terkunci menulis Confirmed +
     * audit, menaikkan received_quantity, stock-in per baris
     * lewat StockService::recordReceiptIn, dan menyelesaikan PO
     * menjadi Completed bila seluruh baris sudah diterima penuh.
     * Lihat docblock class untuk urutan lengkap dan titik hook
     * hutang supplier Task 9.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict penerimaan
     * @throws DomainException PROJECT_CLOSED | GOODS_RECEIPT_NOT_DRAFT | GOODS_RECEIPT_REQUIRES_MATERIAL_PO | PURCHASE_ORDER_NOT_ISSUED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | DELIVERY_NOTE_REQUIRED | GOODS_RECEIPT_NO_LINES | GOODS_RECEIPT_LINE_OUT_OF_SCOPE | GOODS_RECEIPT_EXCEEDS_PO_QUANTITY
     * @throws ModelNotFoundException Bila penerimaan/PO tidak ada/terarsip
     * @throws ValidationException Bila quantity baris tersimpan tidak valid
     */
    public function confirm(int $goodsReceiptId, User $actor): GoodsReceipt
    {
        $goodsReceipt = $this->findGoodsReceipt($goodsReceiptId);
        $this->assertWithinStrictScope($actor, $goodsReceipt);
        $project = $this->findProject((int) $goodsReceipt->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($goodsReceipt);

        $purchaseOrder = $this->findPurchaseOrder((int) $goodsReceipt->purchase_order_id);
        $this->assertMaterialPurchaseOrder($purchaseOrder);
        $this->assertIssued($purchaseOrder);

        $receivedDate = $this->parseStrictDate($goodsReceipt->received_date, 'received_date', true);
        $at = new DateTimeImmutable((string) $receivedDate);

        // Gerbang periode SEBELUM nomor dan movement (C-7).
        $this->periodLockService->ensureOpen(
            (int) $purchaseOrder->company_id,
            $purchaseOrder->branch_id !== null ? (int) $purchaseOrder->branch_id : null,
            (int) $purchaseOrder->project_id,
            $at,
        );

        $this->assertDeliveryNoteSatisfiesGate($goodsReceiptId);

        $lines = $goodsReceipt->lines()->get();
        $this->assertConfirmableLines($lines, $goodsReceiptId, (int) $purchaseOrder->id);

        $companyId = (int) $goodsReceipt->company_id;
        $branchId = $goodsReceipt->branch_id !== null ? (int) $goodsReceipt->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Nomor dialokasikan SEBELUM transaksi tulis dibuka (P-12);
        // seluruh pemeriksaan di atas selesai lebih dulu sehingga
        // penolakan bisnis sekuensial tidak membakar nomor. Nomor
        // yang hangus sesudah alokasi (mis. kalah balapan kunci di
        // dalam transaksi) adalah gap registry yang diterima P-12.
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'goods_receipt',
                at: $at,
            ),
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($goodsReceiptId, $actor, $actorId, $number, $receivedDate, $purchaseOrder): GoodsReceipt {
                return DB::transaction(function () use ($goodsReceiptId, $actor, $actorId, $number, $receivedDate, $purchaseOrder): GoodsReceipt {
                    // Keputusan otoritatif pada instance terkunci:
                    // header PO dikunci lebih dulu, lalu seluruh
                    // baris PO, lalu penerimaan — urutan kunci yang
                    // sama untuk setiap confirm agar dua confirm
                    // konkuren terserialisasi pada header PO dan
                    // tidak dapat sama-sama lolos over-receipt.
                    $lockedPurchaseOrder = $this->lockPurchaseOrder((int) $purchaseOrder->id);
                    $lockedPoLines = $this->lockPurchaseOrderLines((int) $lockedPurchaseOrder->id);
                    $locked = $this->lockGoodsReceipt($goodsReceiptId);

                    $this->assertWithinStrictScope($actor, $locked);
                    $lockedProject = $this->findProject((int) $lockedPurchaseOrder->project_id);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertDraft($locked);
                    $this->assertMaterialPurchaseOrder($lockedPurchaseOrder);
                    $this->assertIssued($lockedPurchaseOrder);

                    $lockedLines = $locked->lines()->get();
                    $this->assertConfirmableLines($lockedLines, $goodsReceiptId, (int) $lockedPurchaseOrder->id, $lockedPoLines);

                    $locked->status = GoodsReceipt::STATUS_CONFIRMED;
                    $locked->number = $number;
                    $locked->confirmed_by = $actorId;
                    $locked->confirmed_at = now();
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeGoodsReceiptAudit($locked, 'confirmed', ['status' => GoodsReceipt::STATUS_DRAFT], [
                        'status' => GoodsReceipt::STATUS_CONFIRMED,
                        'number' => $number,
                        'confirmed_by' => $actorId,
                        'confirmed_at' => $locked->confirmed_at->format('Y-m-d H:i:s'),
                    ], $actorId);

                    foreach ($lockedLines as $grLine) {
                        $poLine = $lockedPoLines[(int) $grLine->purchase_order_line_id];
                        $quantity = bcadd((string) $grLine->quantity, '0', 4);

                        // received_quantity adalah progres penerimaan
                        // yang ditulis confirm ini; audit generik
                        // baris PO ditekan (satu audit receipt di
                        // atas adalah audit perubahannya).
                        $poLine->received_quantity = bcadd((string) $poLine->received_quantity, $quantity, 4);
                        $poLine->suppressNextAuditLog();
                        $poLine->save();

                        $this->stockService->recordReceiptIn(
                            (int) $lockedPurchaseOrder->project_id,
                            (int) $poLine->material_id,
                            $poLine->rab_item_id !== null ? (int) $poLine->rab_item_id : null,
                            $quantity,
                            (string) $poLine->unit_price,
                            (string) $lockedPurchaseOrder->currency_code,
                            (string) $receivedDate,
                            (int) $poLine->id,
                            (int) $grLine->id,
                            (int) $locked->id,
                            $actor,
                        );

                        // Task 9 (C-8): hutang supplier timbul
                        // persis di sini — sesudah stock-in per
                        // baris, di dalam transaksi confirm yang
                        // sama, tanpa ensureOpen kedua (periode
                        // sudah diperiksa pada received_date di
                        // langkah 3). Kegagalan sesudah titik ini
                        // me-rollback penerimaan, stok, dan hutang
                        // bersama-sama.
                        $this->payableService->recordForGoodsReceiptLine($grLine, $actor);
                    }

                    $this->completePurchaseOrderIfFullyReceived($lockedPurchaseOrder, $lockedPoLines, $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * Evaluasi penyelesaian PO sesudah seluruh baris penerimaan
     * ditulis: bila semua baris PO `received_quantity == quantity`
     * (bccomp skala 4 pada instance terkunci), tulis Completed +
     * satu audit manual `completed` pada PO dalam transaksi yang
     * sama. PO parsial tetap Issued.
     *
     * @param  array<int, PurchaseOrderLine>  $lockedPoLines
     */
    private function completePurchaseOrderIfFullyReceived(PurchaseOrder $lockedPurchaseOrder, array $lockedPoLines, int $actorId): void
    {
        $fullyReceived = $lockedPoLines !== [];

        foreach ($lockedPoLines as $poLine) {
            if (bccomp(bcadd((string) $poLine->received_quantity, '0', 4), bcadd((string) $poLine->quantity, '0', 4), 4) !== 0) {
                $fullyReceived = false;
                break;
            }
        }

        if (! $fullyReceived) {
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
     * Validasi baris untuk confirm (dipakai sebelum nomor dan
     * diulang pada instance terkunci): >= 1 baris, qty tersimpan
     * > 0 pola field baris, setiap baris menunjuk baris PO pada PO
     * ini, dan kumulatif Confirmed + qty baris ini tidak melampaui
     * quantity PO. Bila $lockedPoLines diberikan, batas dan
     * keberadaan baris PO dibaca dari instance terkunci itu.
     *
     * @param  Collection<int, GoodsReceiptLine>  $lines
     * @param  array<int, PurchaseOrderLine>|null  $lockedPoLines
     *
     * @throws DomainException GOODS_RECEIPT_NO_LINES | GOODS_RECEIPT_LINE_OUT_OF_SCOPE | GOODS_RECEIPT_EXCEEDS_PO_QUANTITY
     * @throws ValidationException Bila quantity baris tersimpan tidak > 0
     */
    private function assertConfirmableLines(Collection $lines, int $excludeGoodsReceiptId, int $purchaseOrderId, ?array $lockedPoLines = null): void
    {
        if ($lines->isEmpty()) {
            throw new DomainException('GOODS_RECEIPT_NO_LINES');
        }

        $seenPurchaseOrderLineIds = [];

        foreach (array_values($lines->all()) as $index => $line) {
            $quantity = $this->requirePositiveQuantity($line->quantity, "lines.{$index}.quantity");
            $purchaseOrderLineId = (int) $line->purchase_order_line_id;

            if (isset($seenPurchaseOrderLineIds[$purchaseOrderLineId])) {
                throw new DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE');
            }
            $seenPurchaseOrderLineIds[$purchaseOrderLineId] = true;

            $poLine = $lockedPoLines !== null
                ? ($lockedPoLines[$purchaseOrderLineId] ?? null)
                : $this->findPurchaseOrderLineForReceipt($purchaseOrderLineId, $purchaseOrderId);

            if ($poLine === null) {
                throw new DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE');
            }

            $cumulative = bcadd(
                $this->confirmedReceivedQuantity($purchaseOrderLineId, $excludeGoodsReceiptId),
                $quantity,
                4,
            );

            if (bccomp($cumulative, bcadd((string) $poLine->quantity, '0', 4), 4) > 0) {
                throw new DomainException('GOODS_RECEIPT_EXCEEDS_PO_QUANTITY');
            }
        }
    }

    /**
     * Kumulatif qty penerimaan Confirmed untuk satu baris PO
     * (selain penerimaan yang sedang dikonfirmasi): jumlah bcadd
     * skala 4 atas baris penerimaan berstatus Confirmed yang
     * menunjuk baris PO itu.
     */
    private function confirmedReceivedQuantity(int $purchaseOrderLineId, int $excludeGoodsReceiptId): string
    {
        $rows = GoodsReceiptLine::query()
            ->withoutGlobalScopes()
            ->whereNull('goods_receipt_lines.deleted_at')
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_lines.goods_receipt_id')
            ->whereNull('goods_receipts.deleted_at')
            ->where('goods_receipts.status', GoodsReceipt::STATUS_CONFIRMED)
            ->where('goods_receipts.id', '!=', $excludeGoodsReceiptId)
            ->where('goods_receipt_lines.purchase_order_line_id', $purchaseOrderLineId)
            ->get(['goods_receipt_lines.quantity']);

        $total = '0.0000';

        foreach ($rows as $row) {
            $total = bcadd($total, bcadd((string) $row->quantity, '0', 4), 4);
        }

        return $total;
    }

    /**
     * Baris PO milik PO penerimaan ini untuk pemeriksaan confirm
     * pra-transaksi; null bila baris tidak ada/terarsip atau bukan
     * milik PO yang sama (data termanipulasi di luar service).
     */
    private function findPurchaseOrderLineForReceipt(int $purchaseOrderLineId, int $purchaseOrderId): ?PurchaseOrderLine
    {
        $line = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($purchaseOrderLineId);

        if ($line === null || (int) $line->purchase_order_id !== $purchaseOrderId) {
            return null;
        }

        return $line;
    }

    /**
     * Validasi penuh daftar baris payload tanpa menulis apa pun
     * (dipakai createDraft dan replaceLines): >= 1 baris, setiap
     * baris milik PO yang sama dan tidak duplikat dalam payload
     * (else `GOODS_RECEIPT_LINE_OUT_OF_SCOPE`), quantity skala 4
     * > 0 pola field `lines.{i}.quantity` (bentuk eksponen
     * ditolak sebelum bcmath).
     *
     * @return list<array{purchase_order_line: PurchaseOrderLine, quantity: string}>
     *
     * @throws DomainException GOODS_RECEIPT_NO_LINES | GOODS_RECEIPT_LINE_OUT_OF_SCOPE
     * @throws ValidationException Bila quantity baris tidak valid
     */
    private function resolveLines(mixed $rawLines, PurchaseOrder $purchaseOrder): array
    {
        if (! is_array($rawLines) || $rawLines === []) {
            throw new DomainException('GOODS_RECEIPT_NO_LINES');
        }

        $lines = [];
        $seenPurchaseOrderLineIds = [];

        foreach (array_values($rawLines) as $index => $rawLine) {
            if (! is_array($rawLine)) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['Baris penerimaan tidak valid.'],
                ]);
            }

            $poLine = $this->resolvePurchaseOrderLine($rawLine['purchase_order_line_id'] ?? null, $purchaseOrder);

            if (isset($seenPurchaseOrderLineIds[(int) $poLine->id])) {
                throw new DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE');
            }
            $seenPurchaseOrderLineIds[(int) $poLine->id] = true;

            $lines[] = [
                'purchase_order_line' => $poLine,
                'quantity' => $this->requirePositiveQuantity($rawLine['quantity'] ?? null, "lines.{$index}.quantity"),
            ];
        }

        return $lines;
    }

    /**
     * Baris PO rujukan payload: wajib terisi, ditemukan tanpa
     * trashed, dan milik PO penerimaan ini.
     *
     * @throws DomainException GOODS_RECEIPT_LINE_OUT_OF_SCOPE
     */
    private function resolvePurchaseOrderLine(mixed $value, PurchaseOrder $purchaseOrder): PurchaseOrderLine
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE');
        }

        $line = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($line === null || (int) $line->purchase_order_id !== (int) $purchaseOrder->id) {
            throw new DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE');
        }

        return $line;
    }

    /**
     * PO dari payload createDraft: field wajib divalidasi, PO
     * ditemukan tanpa trashed, lalu scope strict aktor terhadap PO
     * (pola PurchaseOrderService).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolvePurchaseOrderForCreate(array $data, User $actor): PurchaseOrder
    {
        if (! array_key_exists('purchase_order_id', $data) || $data['purchase_order_id'] === null || $data['purchase_order_id'] === '') {
            throw ValidationException::withMessages([
                'purchase_order_id' => ['PO wajib diisi.'],
            ]);
        }

        $purchaseOrder = $this->findPurchaseOrder((int) $data['purchase_order_id']);
        $this->assertWithinStrictScope($actor, $purchaseOrder);

        return $purchaseOrder;
    }

    /**
     * @throws DomainException GOODS_RECEIPT_REQUIRES_MATERIAL_PO
     */
    private function assertMaterialPurchaseOrder(PurchaseOrder $purchaseOrder): void
    {
        if ($purchaseOrder->type !== PurchaseOrder::TYPE_MATERIAL) {
            throw new DomainException('GOODS_RECEIPT_REQUIRES_MATERIAL_PO');
        }
    }

    /**
     * @throws DomainException PURCHASE_ORDER_NOT_ISSUED
     */
    private function assertIssued(PurchaseOrder $purchaseOrder): void
    {
        if ($purchaseOrder->status !== PurchaseOrder::STATUS_ISSUED) {
            throw new DomainException('PURCHASE_ORDER_NOT_ISSUED');
        }
    }

    /**
     * @throws DomainException GOODS_RECEIPT_NOT_DRAFT
     */
    private function assertDraft(GoodsReceipt $goodsReceipt): void
    {
        if ($goodsReceipt->status !== GoodsReceipt::STATUS_DRAFT) {
            throw new DomainException('GOODS_RECEIPT_NOT_DRAFT');
        }
    }

    /**
     * @throws DomainException DELIVERY_NOTE_REQUIRED
     */
    private function assertDeliveryNoteSatisfiesGate(int $goodsReceiptId): void
    {
        if (! $this->attachmentService->usableForGate(GoodsReceipt::class, $goodsReceiptId, 'delivery_note')) {
            throw new DomainException('DELIVERY_NOTE_REQUIRED');
        }
    }

    /**
     * Tulis satu baris penerimaan milik header; audit generik
     * baris ditekan karena kelahiran baris adalah bagian
     * pembuatan/perubahan Draft header (pola PurchaseOrderService).
     *
     * @param  array{purchase_order_line: PurchaseOrderLine, quantity: string}  $line
     */
    private static function createLine(GoodsReceipt $goodsReceipt, array $line): void
    {
        $row = new GoodsReceiptLine([
            'company_id' => (int) $goodsReceipt->company_id,
            'branch_id' => $goodsReceipt->branch_id !== null ? (int) $goodsReceipt->branch_id : null,
            'goods_receipt_id' => (int) $goodsReceipt->id,
            'purchase_order_line_id' => (int) $line['purchase_order_line']->id,
            'quantity' => $line['quantity'],
        ]);
        $row->suppressNextAuditLog();
        $row->save();
    }

    /**
     * Kuantitas wajib > 0 skala 4. Bentuk eksponen dan
     * non-numerik ditolak SEBELUM bcmath (pola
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

    private function findGoodsReceipt(int $goodsReceiptId): GoodsReceipt
    {
        return GoodsReceipt::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($goodsReceiptId);
    }

    /**
     * Ambil satu penerimaan terkunci untuk mutasi konkuren-aman.
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockGoodsReceipt(int $goodsReceiptId): GoodsReceipt
    {
        /** @var GoodsReceipt */
        return GoodsReceipt::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($goodsReceiptId);
    }

    private function findPurchaseOrder(int $purchaseOrderId): PurchaseOrder
    {
        return PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($purchaseOrderId);
    }

    /**
     * Ambil header PO terkunci untuk confirm (pola
     * PurchaseOrderService::lockPurchaseOrder). Wajib dipanggil di
     * dalam DB::transaction.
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
     * Kunci seluruh baris PO (terurut id) untuk re-check
     * anti over-receipt dan evaluasi penyelesaian dari angka
     * terkunci. Wajib dipanggil di dalam DB::transaction sesudah
     * header PO terkunci.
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

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch penerimaan barang.');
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
     * Tulis satu baris audit penerimaan yang ter-scope
     * company/branch penerimaan dengan aktor eksplisit, dalam
     * runWith scope penerimaan (pola
     * MaterialApprovalService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeGoodsReceiptAudit(GoodsReceipt $goodsReceipt, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $goodsReceipt->company_id,
            $goodsReceipt->branch_id !== null ? (int) $goodsReceipt->branch_id : null,
            $actorId,
            function () use ($goodsReceipt, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    GoodsReceipt::class,
                    (int) $goodsReceipt->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }

    /**
     * Tulis satu baris audit PO yang ter-scope company/branch PO
     * dengan aktor eksplisit (pola PurchaseOrderService::writeAudit).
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
