<?php

namespace App\Domains\Documents\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu entitas bukti terstruktur untuk semua modul (shop drawing, foto
 * progres, hasil lab, surat jalan, berita acara, berkas termin).
 *
 * Transisi status hanya lewat DocumentAttachmentService; model ini
 * memakai HasAuditLog sehingga create/update generik terekam, dan
 * transisi domain service menekan baris generik itu lewat
 * suppressNextAuditLog() (satu baris audit per perubahan bisnis).
 */
class DocumentAttachment extends Model
{
    use HasAuditLog, HasFactory;

    /**
     * Taksonomi bukti kanonis (pemetaan spec §7.1).
     *
     * @var list<string>
     */
    public const TYPES = ['photo_before', 'photo_during', 'photo_after', 'backup_quantity', 'signed_minutes', 'shop_drawing', 'material_certificate', 'delivery_note', 'lab_result', 'invoice_document', 'technical_specification', 'correspondence_letter', 'other'];

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    public const STATUS_SUPERSEDED = 'Superseded';

    /**
     * Status yang memenuhi gate progres/opname (spec §5.5, §7.2).
     *
     * @var list<string>
     */
    public const GATE_STATUSES = [self::STATUS_SUBMITTED, self::STATUS_APPROVED];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'attachable_type',
        'attachable_id',
        'type',
        'title',
        'file_path',
        'original_name',
        'mime_type',
        'file_size',
        'revision_number',
        'status',
        'issuer',
        'uploaded_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'supersedes_id',
        'register_number',
        'meta',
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
            'project_id' => 'integer',
            'attachable_id' => 'integer',
            'file_size' => 'integer',
            'revision_number' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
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
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<DocumentAttachment, $this>
     */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /**
     * @return HasMany<DocumentAttachment, $this>
     */
    public function supersededBy(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_id');
    }
}
