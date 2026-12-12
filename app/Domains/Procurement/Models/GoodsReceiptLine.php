<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris penerimaan: kuantitas yang diterima pada penerimaan
 * ini untuk satu baris PO. Sengaja TANPA snapshot harga/material/
 * RabItem/currency: harga, material, RabItem, dan currency selalu
 * dibaca dari baris PO (satu sumber kebenaran untuk stok-in dan
 * hutang supplier Task 9).
 *
 * Baris hanya dapat diganti selama header Draft (service mengganti
 * seluruh baris lewat replaceLines); sesudah Confirmed baris
 * membeku. Pembuatan/penggantian baris adalah bagian dari
 * pembuatan/pengubahan Draft header, bukan audit tersendiri —
 * audit generik baris ditekan di GoodsReceiptService sehingga satu
 * pembuatan/perubahan penerimaan tetap satu baris audit header
 * (pola PurchaseOrderService).
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * GoodsReceiptLinePolicy/service.
 */
class GoodsReceiptLine extends Model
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
        'goods_receipt_id',
        'purchase_order_line_id',
        'quantity',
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
        ];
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
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    /**
     * Baris PO asal penerimaan ini (sumber harga/material/currency stok-in).
     *
     * @return BelongsTo<PurchaseOrderLine, $this>
     */
    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }
}
