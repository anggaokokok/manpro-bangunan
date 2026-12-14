<?php

namespace App\Domains\Quality\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu ketidaksesuaian mutu (NCR) yang DICATAT MANUAL oleh QC atas
 * satu RabItem, opsional spesifik untuk satu ProgressEntry dan/atau
 * menautkan satu inspeksi/lab sebagai sumber. Lifecycle: Open ->
 * Closed — TIDAK ada status InProgress/Verified. NCR TIDAK dibuat
 * otomatis dari hasil Rejected/Fail (spec §6f/§9.5 "dicatat"):
 * hasil gagal tetap memblokir langsung lewat gate
 * QualityInspection/LabTest, sehingga NCR yang lupa dicatat tidak
 * membuka gate. Sebaliknya NCR Open memblokir entry tertaut TANPA
 * syarat flag (ruling C-1) — bacaan gate hidup di
 * NonConformanceService::hasOpenForEntry yang dikonsumsi Task 4.
 *
 * Nomor `ncr` dialokasikan DocumentNumberService (P-12) pada create.
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * RabItem. Scope mengikuti semantik entitas baru: model sengaja
 * tidak memakai $branchScoped, filter lenient diterapkan pada query
 * resource dan keputusan per-record pada policy (withinReadScope),
 * sedangkan mutasi memeriksa withinScope strict lewat service/policy.
 */
class NonConformance extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_OPEN = 'Open';

    public const STATUS_CLOSED = 'Closed';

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
        'rab_item_id',
        'progress_entry_id',
        'quality_inspection_id',
        'lab_test_id',
        'reported_date',
        'description',
        'corrective_action',
        'status',
        'opened_by',
        'closed_by',
        'closed_at',
        'closed_date',
        'closure_notes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reported_date' => 'date',
            'closed_date' => 'date',
            'closed_at' => 'datetime',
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
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }

    /**
     * Entry progres spesifik yang terkait; null berarti NCR berlaku
     * umum untuk seluruh entry RabItem ini (definisi covering
     * NonConformanceService::hasOpenForEntry).
     *
     * @return BelongsTo<ProgressEntry, $this>
     */
    public function progressEntry(): BelongsTo
    {
        return $this->belongsTo(ProgressEntry::class);
    }

    /**
     * Inspeksi QC sebagai sumber (opsional).
     *
     * @return BelongsTo<QualityInspection, $this>
     */
    public function qualityInspection(): BelongsTo
    {
        return $this->belongsTo(QualityInspection::class);
    }

    /**
     * Uji lab sebagai sumber (opsional).
     *
     * @return BelongsTo<LabTest, $this>
     */
    public function labTest(): BelongsTo
    {
        return $this->belongsTo(LabTest::class);
    }

    /**
     * QC/aktor yang menerbitkan NCR (FK `opened_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * Aktor yang menutup NCR (FK `closed_by`); terisi saat close.
     *
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
