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
 * MRQ (Material Request): kebutuhan material proyek yang dicatat
 * sebagai dokumen bernomor dan menjadi sumber baris PO (Task 3/4
 * Tahap 4). Lifecycle: Draft -> Submitted -> Cancelled (cancel juga
 * dari Draft); tidak ada approval chain pada MRQ (gate §5.3 tidak
 * mencakup MRQ — gate material-kritis menempel pada approval
 * materialnya, bukan pada MRQ).
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form); `number` dari DocumentNumberService tipe
 * `purchase_request`. Baris kebutuhan adalah PurchaseRequestLine
 * ke material master (lihat model baris).
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat PurchaseRequestService/policy.
 * Transisi status hanya lewat service, yang menulis tepat satu
 * baris audit manual (`submitted`/`cancelled`) per transisi
 * dengan suppressNextAuditLog() pada perubahan yang sama.
 */
class PurchaseRequest extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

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
        'number',
        'status',
        'requested_by',
        'submitted_at',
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
            'submitted_at' => 'datetime',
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
     * Pemohon MRQ = aktor yang membuat MRQ (FK `requested_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Baris kebutuhan material, terurut id pembuatan.
     *
     * @return HasMany<PurchaseRequestLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseRequestLine::class)->orderBy('id');
    }
}
