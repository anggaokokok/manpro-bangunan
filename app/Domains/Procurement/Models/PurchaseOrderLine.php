<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Unit;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris pesanan PO: referensi ke material master (PO
 * material) atau item RAB (PO subkon, Task 5), kuantitas dan
 * harga satuan. `unit_id` adalah snapshot satuan sumbernya saat
 * baris dibuat (`Material.unit_id` untuk material;
 * `RabItem.unit_id` untuk subkon), bukan input bebas.
 * `purchase_request_line_id` menunjuk baris MRQ Submitted asal
 * kebutuhan (hanya PO material) dan menjadi dasar guard
 * anti-over-order.
 *
 * Baris hanya dapat diganti selama header Draft (service mengganti
 * seluruh baris lewat updateDraftLines); sesudah header Issued
 * baris membeku. Pembuatan/penggantian baris adalah bagian dari
 * pembuatan/pengubahan Draft header, bukan audit tersendiri —
 * audit generik baris ditekan di PurchaseOrderService sehingga
 * satu pembuatan/perubahan PO tetap satu baris audit header
 * (pola DocumentTransmittalService).
 *
 * `received_quantity` adalah progres penerimaan (Task 7) dan
 * `certified_quantity` progres sertifikasi subkon (Task 9);
 * keduanya mulai dari nol saat Draft.
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * PurchaseOrderLinePolicy/service.
 */
class PurchaseOrderLine extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'purchase_order_id',
        'material_id',
        'rab_item_id',
        'purchase_request_line_id',
        'unit_id',
        'quantity',
        'unit_price',
        'received_quantity',
        'certified_quantity',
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
            'received_quantity' => 'decimal:4',
            'certified_quantity' => 'decimal:4',
        ];
    }

    /**
     * Nilai baris turunan: `quantity x unit_price` bcmath 2dp
     * (pola `RabItem::computedAmount()`).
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
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }

    /**
     * @return BelongsTo<PurchaseRequestLine, $this>
     */
    public function purchaseRequestLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequestLine::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
