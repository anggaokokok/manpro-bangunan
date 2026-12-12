<?php

namespace App\Domains\Documents\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Register agenda surat masuk/keluar berkait proyek.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form). Keputusan penomoran (spec §5.6, dinyatakan di
 * ProjectCorrespondenceService): surat keluar adalah dokumen
 * terbitan builder sendiri sehingga nomornya dari
 * DocumentNumberService tipe `correspondence`; surat masuk membawa
 * nomor agenda pengirim eksternal yang merupakan fakta di luar
 * kendali sistem, sehingga nomornya manual dan dijaga unik komposit
 * (company_id, project_id, direction, number). Pihak surat adalah
 * teks bebas (`sender_name`/`recipient_name`, preseden
 * TenderParticipant) — tidak ada kewajiban master supplier/client.
 *
 * Lifecycle hanya Registered -> Archived lewat
 * ProjectCorrespondenceService, yang menulis tepat satu baris audit
 * manual `archived` per transisi dengan suppressNextAuditLog() pada
 * perubahan yang sama. Lampiran surat adalah DocumentAttachment
 * attachable bertipe `correspondence_letter` (jalur canonical
 * attach() Task 1/2): surat terarsip tetap terbaca sebagai histori,
 * tetapi penempelan baru hanya pada surat Registered.
 *
 * Scope mengikuti semantik entitas baru Tahap 3: model sengaja
 * tidak memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat service/policy. Baca register tetap
 * lenient termasuk untuk proyek Closed (pola Task 5).
 */
class ProjectCorrespondence extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const DIRECTION_INCOMING = 'Incoming';

    public const DIRECTION_OUTGOING = 'Outgoing';

    public const STATUS_REGISTERED = 'Registered';

    public const STATUS_ARCHIVED = 'Archived';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'direction',
        'number',
        'letter_date',
        'sender_name',
        'recipient_name',
        'subject',
        'status',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_REGISTERED,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'letter_date' => 'date',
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
     * Lampiran surat yang menempel pada register ini, terbaru
     * dulu (pola relasi Task 4); histori penuh tetap dapat diquery
     * dari relasi ini termasuk sesudah surat diarsipkan.
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->where('type', 'correspondence_letter')
            ->orderByDesc('revision_number');
    }
}
