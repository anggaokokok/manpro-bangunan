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
 * Satu uji lab atas satu RabItem, opsional spesifik untuk satu
 * ProgressEntry. Lifecycle: Draft -> Recorded. `result_status`
 * (`Pass`/`Fail`) adalah nilai yang DICATAT aktor lab/QC lewat
 * LabTestService::recordResult — TANPA ambang otomatis, tanpa
 * perbandingan numerik terhadap `result_value` di mana pun, dan
 * tanpa approval chain (bukan gate §5.3). Flag biner
 * RabItem.requires_lab_test hanya menentukan kewajiban gate yang
 * dibaca Task 4, bukan jenis uji/ambang dan bukan syarat sampel
 * boleh dicatat. Sesudah Recorded uji lab beku.
 *
 * Hasil lab sebagai bukti gate adalah DocumentAttachment bertipe
 * `lab_result` yang menempel pada uji ini lewat jalur attachment
 * kanonis (storeFile -> attach -> submit). Ini BERBEDA dari
 * sertifikat material Procurement Tahap 4 (`material_certificate`
 * yang menempel pada MaterialApproval): dua tipe/attachable itu
 * tidak saling memenuhi gate mana pun dan file Procurement tidak
 * disentuh di sini. `external_certificate_number` adalah nomor
 * lab eksternal teks bebas, BUKAN kolom nomor sistem — LabTest
 * sengaja tidak bernomor sistem di Tahap 6.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * RabItem (bukan dari form). Scope mengikuti semantik entitas
 * baru: model sengaja tidak memakai $branchScoped, filter lenient
 * diterapkan pada query resource dan keputusan per-record pada
 * policy (withinReadScope), sedangkan mutasi memeriksa withinScope
 * strict lewat LabTestService/policy.
 */
class LabTest extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const TYPE_CONCRETE = 'Concrete';

    public const TYPE_SOIL = 'Soil';

    public const TYPE_ASPHALT = 'Asphalt';

    public const TYPE_AGGREGATE = 'Aggregate';

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_RECORDED = 'Recorded';

    public const RESULT_PASS = 'Pass';

    public const RESULT_FAIL = 'Fail';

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
        'test_type',
        'sample_date',
        'test_date',
        'status',
        'result_status',
        'result_value',
        'result_unit',
        'tested_by',
        'tested_at',
        'external_certificate_number',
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
            'sample_date' => 'date',
            'test_date' => 'date',
            'tested_at' => 'datetime',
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
     * Entry progres spesifik yang diuji; null berarti uji berlaku
     * umum untuk seluruh entry RabItem ini (definisi covering
     * LabTestService::gateResultForEntry).
     *
     * @return BelongsTo<ProgressEntry, $this>
     */
    public function progressEntry(): BelongsTo
    {
        return $this->belongsTo(ProgressEntry::class);
    }

    /**
     * Aktor/teknisi yang mencatat hasil (FK `tested_by`); terisi
     * saat recordResult.
     *
     * @return BelongsTo<User, $this>
     */
    public function tester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tested_by');
    }

    /**
     * Bukti hasil lab (`lab_result`) yang menempel pada uji ini,
     * terbaru dulu. Sertifikat material (`material_certificate`,
     * attachable MaterialApproval) sengaja tidak termasuk: dua
     * gate itu berbeda.
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->where('type', 'lab_result')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
