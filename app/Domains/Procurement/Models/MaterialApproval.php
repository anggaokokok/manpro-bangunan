<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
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
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Submittal material: pengajuan satu material master untuk satu
 * proyek (opsional spesifik per RabItem / per baris MRQ) beserta
 * sertifikatnya, diputuskan lewat ApprovalService dengan
 * subject_key `material_approval` (handler
 * MaterialApprovalApprovalHandler). Lifecycle: Draft ->
 * Submitted -> Approved|Rejected; Rejected dapat diajukan ulang.
 *
 * Submittal Approved adalah satu-satunya penegak gerbang material
 * kritis pada penerbitan PO material (Task 4:
 * MaterialApprovalService::assertApprovedFor) — flag `is_critical`
 * material TIDAK diperiksa pada pembuatan submittal.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form). Scope mengikuti semantik entitas baru: model
 * sengaja tidak memakai $branchScoped, sehingga BranchScope strict
 * tidak menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat MaterialApprovalService/policy.
 * Transisi status hanya lewat service, yang menulis tepat satu
 * baris audit manual (`submitted`/`approved`/`rejected`) per
 * transisi dengan suppressNextAuditLog() pada perubahan yang sama.
 */
class MaterialApproval extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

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
        'purchase_request_line_id',
        'status',
        'approved_by',
        'approved_at',
        'rejection_reason',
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
            'approved_at' => 'datetime',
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
     * Penyelesaian approval = aktor yang memfinalkan submittal
     * (FK `approved_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Sertifikat material berversi yang menempel pada submittal ini,
     * terbaru dulu; histori penuh (termasuk Superseded) tetap dapat
     * diquery dari relasi ini (pola RabItem::technicalSpecifications).
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function certificates(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->where('type', 'material_certificate')
            ->orderByDesc('revision_number');
    }
}
