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
 * Satu baris kebutuhan MRQ: referensi ke material master existing
 * plus kuantitas kebutuhan. `unit_id` adalah snapshot dari
 * `Material.unit_id` saat baris dibuat (bukan input bebas), agar
 * kebutuhan tetap terbaca dalam satuan saat dicatat walau master
 * material berubah satuan sesudahnya. `rab_item_id` opsional
 * menunjuk item RAB proyek yang sama yang menjadi sumber kebutuhan.
 *
 * Baris hanya dapat diganti selama header Draft (service mengganti
 * seluruh baris lewat updateDraft); sesudah header Submitted baris
 * membeku. Pembuatan/penggantian baris adalah bagian dari
 * pembuatan/pengubahan draft header, bukan audit tersendiri —
 * audit generik baris ditekan di PurchaseRequestService sehingga
 * satu pembuatan/perubahan MRQ tetap satu baris audit header
 * (pola DocumentTransmittalService).
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * PurchaseRequestLinePolicy/service.
 */
class PurchaseRequestLine extends Model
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
        'purchase_request_id',
        'material_id',
        'rab_item_id',
        'unit_id',
        'quantity',
        'required_date',
        'notes',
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
            'required_date' => 'date',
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
     * @return BelongsTo<PurchaseRequest, $this>
     */
    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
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
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
