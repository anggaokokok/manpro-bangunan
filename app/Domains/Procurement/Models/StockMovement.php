<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris ledger stok (append-only): movement masuk dari
 * penerimaan, movement keluar manual ke pekerjaan, atau adjustment
 * bertanda dari opname. Ledger ini SATU-SATUNYA sumber kebenaran
 * stok: saldo kuantitas dan nilai proyek x material x mata uang
 * selalu diturunkan dari kumpulan movement oleh StockService —
 * tidak ada kolom saldo/baris stok tersimpan dan tidak ada jalur
 * update/delete (disengaja tanpa SoftDeletes).
 *
 * `quantity` bertanda hanya untuk `adjustment`; `in`/`out` selalu
 * > 0 (tanda keluar diterapkan StockService saat menjumlah saldo).
 * `rab_item_id` hanya jejak alokasi pemakaian ke pekerjaan: terisi
 * pada movement masuk dari baris PO ber-RabItem dan wajib pada
 * movement keluar manual; bukan dimensi pool valuasi.
 * `goods_receipt_line_id` lahir tanpa FK pada Task 6 dan ditutup
 * FK penutup Task 7 ke `goods_receipt_lines.id` (C-3) sesudah tabel
 * penerimaan lahir.
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), mutasi hanya lewat StockService.
 */
class StockMovement extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory;

    public const TYPE_IN = 'in';

    public const TYPE_OUT = 'out';

    public const TYPE_ADJUSTMENT = 'adjustment';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'material_id',
        'rab_item_id',
        'type',
        'quantity',
        'unit_cost',
        'currency_code',
        'movement_date',
        'source_type',
        'source_id',
        'purchase_order_line_id',
        'goods_receipt_line_id',
        'notes',
        'created_by',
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
            'unit_cost' => 'decimal:4',
            'movement_date' => 'date',
        ];
    }

    /**
     * Nilai movement turunan: `quantity x unit_cost` bcmath 2dp,
     * bertanda mengikuti `quantity` (pola
     * `PurchaseOrderLine::computedAmount()`).
     */
    public function computedTotal(): string
    {
        return bcmul((string) ($this->quantity ?? '0'), (string) ($this->unit_cost ?? '0'), 2);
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
     * @return BelongsTo<PurchaseOrderLine, $this>
     */
    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    /**
     * Pencatat movement (FK `created_by`, diisi service dari aktor).
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
