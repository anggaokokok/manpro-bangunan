<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Opname gudang berkala (stok gudang murni, spec §6d — bukan opname
 * pekerjaan/progress Tahap 5 dan bukan subjek ApprovalService):
 * pencatatan hitung fisik per pool proyek x material x mata uang.
 * Lifecycle: Draft -> Finalized. Finalisasi adalah satu-satunya
 * jalan opname menyentuh ledger: setiap baris bervariance != 0
 * menulis movement adjustment bertanda lewat
 * StockService::recordAdjustment di dalam transaksi finalize —
 * saldo tidak pernah ditulis langsung dari entitas ini.
 *
 * `company_id`/`branch_id` adalah denormalisasi dari proyek pemilik
 * (bukan input bebas). Tidak ada penomoran dokumen pada opname:
 * nomor P-12 hanya untuk MRQ/PO/penerimaan.
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat StockOpnameService/policy.
 * Transisi status hanya lewat service.
 */
class StockOpname extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_FINALIZED = 'Finalized';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'opname_date',
        'status',
        'finalized_by',
        'finalized_at',
        'notes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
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
            'opname_date' => 'date',
            'finalized_at' => 'datetime',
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
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Penfinalisasi opname (FK `finalized_by`, diisi saat finalize).
     *
     * @return BelongsTo<User, $this>
     */
    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    /**
     * Baris hitung fisik opname, terurut id pembuatan.
     *
     * @return HasMany<StockOpnameLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockOpnameLine::class)->orderBy('id');
    }
}
