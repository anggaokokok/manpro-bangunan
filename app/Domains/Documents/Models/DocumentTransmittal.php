<?php

namespace App\Domains\Documents\Models;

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
 * Transmittal: surat pengantar resmi pengiriman kumpulan attachment
 * existing antar pihak proyek, dengan lifecycle
 * Draft -> Sent -> Received (keputusan builder plan dari spec yang
 * diam mengenai transmittal).
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form); `number` dari DocumentNumberService tipe
 * `transmittal`. Baris dokumen yang dikirim adalah referensi ke
 * DocumentAttachment existing (lihat DocumentTransmittalLine) —
 * berkas tidak disalin/diunggah ulang oleh entitas ini.
 *
 * Scope mengikuti semantik entitas baru Tahap 2/3: model sengaja
 * tidak memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat DocumentTransmittalService/policy.
 * Transisi status hanya lewat service, yang menulis tepat satu
 * baris audit manual (`sent`/`received`) per transisi dengan
 * suppressNextAuditLog() pada perubahan yang sama.
 */
class DocumentTransmittal extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SENT = 'Sent';

    public const STATUS_RECEIVED = 'Received';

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
        'sender_name',
        'recipient_name',
        'notes',
        'status',
        'sent_at',
        'received_at',
        'received_by',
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
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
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
     * Baris dokumen yang dikirim, terurut id pembuatan.
     *
     * @return HasMany<DocumentTransmittalLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentTransmittalLine::class)->orderBy('id');
    }

    /**
     * Aktor penerima yang menekan konfirmasi penerimaan (FK
     * `received_by`); penandatanganan resmi pihak luar di luar
     * scope Tahap 3.
     *
     * @return BelongsTo<User, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
