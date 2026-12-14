<?php

namespace App\Domains\Engineering\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Models\QualityPlan;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris item RAB di dalam RabRevision berversi.
 *
 * Nilai name/specification/unit/unit_price adalah salinan beku dari
 * template AHSP (bila berasal dari WorkItem) atau input manual saat
 * item dibuat/diubah; perubahan template sesudahnya tidak mengubah
 * baris ini. `work_item_id` hanya referensi asal, bukan sumber nilai
 * terkini.
 *
 * Tidak ada kolom nominal tersimpan: amount selalu diturunkan dari
 * volume x unit_price lewat computedAmount() (bcmath, 2dp).
 * `weight_percent` hanya ditulis RabRevisionService (recalculate).
 * Scope mengikuti revisi induknya (company/branch/project adalah
 * denormalisasi dari revisi); model ini sengaja tidak memakai
 * $branchScoped (pola entitas baru Tahap 2: baca lenient lewat
 * policy/resource induk, tulis strict lewat service).
 */
class RabItem extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'rab_revision_id',
        'work_item_id',
        'code',
        'name',
        'specification',
        'unit_id',
        'volume',
        'unit_price',
        'currency_code',
        'weight_percent',
        'requires_shop_drawing',
        'requires_lab_test',
        'requires_qc_inspection',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'weight_percent' => '0.0000',
        'requires_shop_drawing' => false,
        'requires_lab_test' => false,
        'requires_qc_inspection' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'volume' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'weight_percent' => 'decimal:4',
            'requires_shop_drawing' => 'boolean',
            'requires_qc_inspection' => 'boolean',
            'requires_lab_test' => 'boolean',
        ];
    }

    /**
     * Nominal baris ini: volume x harga satuan, bcmath tanpa float
     * pada skala 2 (pola CurrencyService::convert).
     */
    public function computedAmount(): string
    {
        return bcmul((string) ($this->volume ?? '0'), (string) ($this->unit_price ?? '0'), 2);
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
     * @return BelongsTo<RabRevision, $this>
     */
    public function rabRevision(): BelongsTo
    {
        return $this->belongsTo(RabRevision::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<WorkItem, $this>
     */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /**
     * @return HasMany<ScheduleTaskRabAllocation, $this>
     */
    public function scheduleAllocations(): HasMany
    {
        return $this->hasMany(ScheduleTaskRabAllocation::class);
    }

    /**
     * Rencana mutu yang spesifik untuk item ini (Task 1 Tahap 6);
     * rencana level proyek tanpa item tidak muncul di relasi ini.
     *
     * @return HasMany<QualityPlan, $this>
     */
    public function qualityPlans(): HasMany
    {
        return $this->hasMany(QualityPlan::class);
    }

    /**
     * Inspeksi mutu QC atas item ini (Task 1 Tahap 6), termasuk
     * yang spesifik untuk satu ProgressEntry dan yang umum.
     *
     * @return HasMany<QualityInspection, $this>
     */
    public function qualityInspections(): HasMany
    {
        return $this->hasMany(QualityInspection::class);
    }

    /**
     * Uji lab atas item ini (Task 2 Tahap 6), termasuk yang
     * spesifik untuk satu ProgressEntry dan yang umum. Sampel
     * boleh dicatat untuk item tanpa flag requires_lab_test;
     * kewajiban gate dibaca Task 4.
     *
     * @return HasMany<LabTest, $this>
     */
    public function labTests(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }

    /**
     * NCR manual QC atas item ini (Task 3 Tahap 6), termasuk yang
     * spesifik untuk satu ProgressEntry dan yang umum. NCR Open
     * memblokir entry tertaut tanpa syarat flag (ruling C-1);
     * definisi covering-nya hidup di
     * NonConformanceService::hasOpenForEntry.
     *
     * @return HasMany<NonConformance, $this>
     */
    public function nonConformances(): HasMany
    {
        return $this->hasMany(NonConformance::class);
    }

    /**
     * Lampiran bukti yang menempel pada item ini (termasuk shop
     * drawing bertipe `shop_drawing` yang diajukan
     * ShopDrawingService; keputusan statusnya hanya lewat
     * ApprovalService).
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function documentAttachments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable');
    }

    /**
     * Spesifikasi teknis berversi yang menempel pada item ini,
     * terbaru dulu; histori penuh (termasuk Superseded) tetap
     * dapat diquery dari relasi ini.
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function technicalSpecifications(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->where('type', 'technical_specification')
            ->orderByDesc('revision_number');
    }
}
