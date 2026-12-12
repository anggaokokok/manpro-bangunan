<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris hitung fisik opname gudang: satu pool (material x
 * RabItem opsional x mata uang) per opname — keunikan ditegakkan
 * pemeriksaan manual di StockOpnameService untuk baris ber-RabItem
 * null (unique DB tidak menegakkannya di PostgreSQL, C-11).
 *
 * `counted_quantity` adalah hasil hitung fisik (>= 0).
 * `system_quantity` adalah snapshot saldo sistem pool dari ledger:
 * diisi saat baris ditulis dan diperbarui saat finalize dari saldo
 * terkini sebelum delta dihitung, sehingga movement antar-Draft
 * dan finalize tidak membuat delta basi. Selisihnya
 * (`deltaQuantity()`, bcsub skala 4) adalah kuantitas adjustment
 * bertanda yang ditulis finalize untuk baris bervariance != 0.
 *
 * Baris hanya dapat diganti selama header Draft (service mengganti
 * seluruh baris lewat replaceLines); sesudah Finalized baris
 * membeku. Pembuatan/penggantian/pembaruan snapshot baris adalah
 * bagian dari pembuatan Draft/finalisasi header, bukan audit
 * tersendiri — audit generik baris ditekan di
 * StockOpnameService (pola GoodsReceiptService).
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * StockOpnameLinePolicy/service.
 */
class StockOpnameLine extends Model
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
        'stock_opname_id',
        'material_id',
        'rab_item_id',
        'currency_code',
        'counted_quantity',
        'system_quantity',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'counted_quantity' => 'decimal:4',
            'system_quantity' => 'decimal:4',
        ];
    }

    /**
     * Selisih hitung fisik terhadap snapshot sistem: counted -
     * system, bcsub skala 4 bertanda (positif = stok fisik lebih,
     * negatif = stok fisik kurang).
     */
    public function deltaQuantity(): string
    {
        return bcsub(
            bcadd((string) $this->counted_quantity, '0', 4),
            bcadd((string) $this->system_quantity, '0', 4),
            4,
        );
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
     * @return BelongsTo<StockOpname, $this>
     */
    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * Sub-pool pekerjaan baris ini (null = pool proyek umum).
     *
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }
}
