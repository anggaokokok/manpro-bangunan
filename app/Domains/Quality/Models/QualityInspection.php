<?php

namespace App\Domains\Quality\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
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
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu pemeriksaan mutu (RFI/checklist QC) atas satu RabItem,
 * opsional spesifik untuk satu ProgressEntry. Lifecycle:
 * Draft -> Recorded; hasil `Accepted`/`Rejected`/`Conditional`
 * adalah nilai yang DICATAT pemeriksa QC lewat
 * QualityInspectionService::recordResult (bukan approval chain —
 * tidak ada ApprovalService::submit untuk inspeksi, bukan gate
 * §5.3). Sesudah Recorded inspeksi beku.
 *
 * Berita acara pemeriksaan BUKAN entitas/tabel baru: ia adalah
 * DocumentAttachment bertipe `signed_minutes` (dan bukti lain
 * bertipe `other`) yang menempel pada inspeksi ini lewat jalur
 * attachment kanonis (storeFile -> attach -> submit).
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * RabItem (bukan dari form). Scope mengikuti semantik entitas
 * baru: model sengaja tidak memakai $branchScoped, sehingga
 * BranchScope strict tidak menyembunyikan baris branch-null dari
 * binding/list; filter lenient diterapkan pada query resource
 * dan keputusan per-record pada policy (withinReadScope),
 * sedangkan mutasi memeriksa withinScope strict lewat
 * QualityInspectionService/policy.
 */
class QualityInspection extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const TYPE_RFI = 'RFI';

    public const TYPE_CHECKLIST = 'Checklist';

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_RECORDED = 'Recorded';

    public const RESULT_ACCEPTED = 'Accepted';

    public const RESULT_REJECTED = 'Rejected';

    public const RESULT_CONDITIONAL = 'Conditional';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'rab_item_id',
        'progress_entry_id',
        'inspection_type',
        'inspection_date',
        'status',
        'result',
        'requested_by',
        'inspected_by',
        'inspected_at',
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
            'inspection_date' => 'date',
            'inspected_at' => 'datetime',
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
     * Entry progres spesifik yang diperiksa; null berarti
     * inspeksi berlaku umum untuk seluruh entry RabItem ini
     * (definisi covering gateResultForEntry).
     *
     * @return BelongsTo<ProgressEntry, $this>
     */
    public function progressEntry(): BelongsTo
    {
        return $this->belongsTo(ProgressEntry::class);
    }

    /**
     * Peminta inspeksi (FK `requested_by`): aktor pembuat atau
     * user terpilih yang tervalidasi service se-company proyek.
     *
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Pemeriksa yang mencatat hasil (FK `inspected_by`); terisi
     * saat recordResult.
     *
     * @return BelongsTo<User, $this>
     */
    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }

    /**
     * Berita acara (`signed_minutes`) dan bukti lain (`other`)
     * yang menempel pada inspeksi ini, terbaru dulu; histori penuh
     * termasuk status non-gate tetap dapat diquery dari relasi ini
     * (pola RabItem::technicalSpecifications()).
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->whereIn('type', ['signed_minutes', 'other'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
