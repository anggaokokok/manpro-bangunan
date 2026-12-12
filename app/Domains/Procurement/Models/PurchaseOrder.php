<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Purchase Order (PO): pesanan resmi proyek kepada supplier
 * (material) atau subkontraktor (subkon, Task 5). PO material
 * lahir sebagai Draft dari PurchaseOrderService::createDraft
 * (Task 3 Tahap 4) dengan `number` null dan
 * `exchange_rate_to_project` null; nomor P-12 dan snapshot kurs
 * diisi hanya saat terbit (Task 4 `issue()`). Lifecycle:
 * Draft -> Issued -> Completed | Cancelled.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form). Tidak ada kolom total tersimpan:
 * `totalAmount()` menjumlahkan `computedAmount()` seluruh baris
 * dengan bcmath (pola `RabRevision::totalAmount()`).
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat PurchaseOrderService/policy.
 * Transisi status hanya lewat service.
 */
class PurchaseOrder extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const TYPE_MATERIAL = 'material';

    public const TYPE_SUBCONTRACTOR = 'subcontractor';

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_ISSUED = 'Issued';

    public const STATUS_COMPLETED = 'Completed';

    public const STATUS_CANCELLED = 'Cancelled';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'contract_id',
        'type',
        'supplier_id',
        'subcontractor_id',
        'number',
        'status',
        'currency_code',
        'exchange_rate_to_project',
        'order_date',
        'issued_by',
        'issued_at',
        'notes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => self::TYPE_MATERIAL,
        'status' => self::STATUS_DRAFT,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exchange_rate_to_project' => 'decimal:6',
            'order_date' => 'date',
            'issued_at' => 'datetime',
        ];
    }

    /**
     * Total turunan PO: jumlah bcadd `computedAmount()` seluruh
     * baris, ternormalisasi 2dp (pola `RabRevision::totalAmount()`).
     */
    public function totalAmount(): string
    {
        $total = '0.00';

        foreach ($this->lines()->get() as $line) {
            $total = bcadd($total, $line->computedAmount(), 2);
        }

        return bcadd($total, '0', 2);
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
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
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
     * Penerbit PO (FK `issued_by`, diisi saat terbit Task 4).
     *
     * @return BelongsTo<User, $this>
     */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * Baris pesanan, terurut id pembuatan.
     *
     * @return HasMany<PurchaseOrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('id');
    }
}
