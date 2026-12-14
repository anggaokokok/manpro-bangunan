<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hutang (payable) proyek: kewajiban yang timbul pada momen
 * kontraktual — penerimaan material supplier yang Confirmed
 * (ditulis `GoodsReceiptService::confirm()` dalam transaksi yang
 * sama sesudah stock-in per baris, Task 9) atau sertifikasi jasa
 * subkontraktor (`PayableService::recordSubcontractorCertification()`).
 * Titik hutang BUKAN pembayaran kas: pelunasan adalah domain
 * keuangan Tahap 7, sehingga status baris ini lahir `Open` dan
 * transisi lunasnya (`PartiallyPaid`/`Paid`, Tahap 7 Task 5)
 * milik `FinancialTransactionService::payPayable()`; tidak ada
 * kolom pembayaran tersimpan — kumulatif terbayar adalah
 * turunan Σ `allocation_amount` kas `payable_payment` tertaut.
 *
 * Snapshot pihak mengikuti PO asal: tepat satu di antara
 * `supplier_id`/`subcontractor_id` terisi sesuai type PO;
 * `goods_receipt_line_id` wajib terisi untuk hutang supplier dan
 * null untuk hutang subkon; `rab_item_id` adalah snapshot baris
 * PO. Tidak ada kolom nominal tersimpan: `computedAmount()`
 * menurunkan `quantity x unit_price` dengan bcmath (pola
 * `RabItem::computedAmount()`). Mata uang mengikuti currency PO
 * (snapshot kurs PO adalah milik header PO, bukan baris hutang).
 *
 * Sengaja tanpa SoftDeletes dan tanpa jalur update/delete dari
 * UI: baris hutang adalah catatan peristiwa keuangan; satu-satunya
 * perubahan sesudah lahir adalah transisi status pembayaran
 * domain keuangan Tahap 7 lewat servicenya (bukan menghapus
 * baris, bukan edit UI).
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped; filter lenient diterapkan pada query
 * resource dan keputusan per-record pada policy
 * (withinReadScope). Transisi apa pun hanya lewat service.
 */
class Payable extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory;

    public const STATUS_OPEN = 'Open';

    public const STATUS_PARTIALLY_PAID = 'PartiallyPaid';

    public const STATUS_PAID = 'Paid';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'purchase_order_id',
        'purchase_order_line_id',
        'goods_receipt_line_id',
        'supplier_id',
        'subcontractor_id',
        'rab_item_id',
        'quantity',
        'unit_price',
        'currency_code',
        'payable_date',
        'status',
        'notes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'payable_date' => 'date',
        ];
    }

    /**
     * Nominal hutang turunan: `quantity x unit_price` bcmath 2dp
     * (pola `PurchaseOrderLine::computedAmount()`).
     */
    public function computedAmount(): string
    {
        return bcmul((string) ($this->quantity ?? '0'), (string) ($this->unit_price ?? '0'), 2);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<PurchaseOrderLine, $this>
     */
    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    /**
     * @return BelongsTo<GoodsReceiptLine, $this>
     */
    public function goodsReceiptLine(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptLine::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Subcontractor, $this>
     */
    public function subcontractor(): BelongsTo
    {
        return $this->belongsTo(Subcontractor::class);
    }

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }
}
