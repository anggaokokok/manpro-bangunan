<?php

namespace App\Domains\Engineering\Models;

use App\Domains\Contract\Models\Contract;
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
 * Revisi RAB berversi untuk satu proyek.
 *
 * Scope baca mengikuti semantik entitas baru Tahap 2 (pola Project/
 * Contract): model ini sengaja tidak memakai $branchScoped, sehingga
 * BranchScope strict tidak menyembunyikan baris branch-null dari
 * binding/list; filter lenient diterapkan pada query resource dan
 * keputusan per-record pada policy (withinReadScope), sedangkan
 * mutasi memeriksa withinScope strict lewat RabRevisionService/
 * RabRevisionPolicy.
 *
 * company_id/branch_id/contract_id adalah turunan/snapshot proyek
 * (dan kontraknya) saat revisi dibuat, selalu ditulis
 * RabRevisionService. `revision_number` adalah urutan per proyek
 * yang dihitung service di dalam transaksi dengan proyek terkunci.
 * Transisi status beyond Draft adalah milik Task 6 (approval) —
 * model ini hanya menyimpan statusnya.
 */
class RabRevision extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    public const STATUS_SUPERSEDED = 'Superseded';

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
        'revision_number',
        'title',
        'status',
        'approved_by',
        'approved_at',
        'rejection_reason',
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
            'revision_number' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Total RAB revisi ini: jumlah amount seluruh itemnya, bcmath
     * tanpa float, dinormalisasi 2dp. Item diambil lewat query
     * relasi (bukan koleksi yang mungkin tersimpan basi di instance)
     * agar hasilnya selalu mencerminkan baris terkini.
     */
    public function totalAmount(): string
    {
        $total = '0.00';

        foreach ($this->items()->get() as $item) {
            $total = bcadd($total, $item->computedAmount(), 2);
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
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return HasMany<RabItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(RabItem::class)->orderBy('code');
    }
}
