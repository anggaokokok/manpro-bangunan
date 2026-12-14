<?php

namespace App\Domains\Field\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris pencatatan progres per RabItem di bawah satu laporan
 * harian: volume periode yang diklaim pada `progress_date`.
 * Lifecycle: Draft -> Submitted -> Approved (Approved hanya lewat
 * finalisasi approval opname Task 5; Rejected adalah status
 * kelompok opname Task 4 yang mengembalikan entry ke Draft, jadi
 * entry Task 2 tidak pernah berstatus Rejected).
 *
 * Fondasi Task 2: pembuatan/perubahan Draft lewat
 * ProgressEntryService (revisi induk wajib Approved, volume
 * fail-closed terhadap reservasi Draft+Submitted+Approved per
 * ruling K3). `cumulative_volume` adalah snapshot kumulatif
 * Approved sesudah entry ini dan selalu null di sini — diisi
 * Task 5 saat Approved. `opname_period_id` lahir tanpa FK
 * constraint (ruling K1); Task 4 menambahkan tabel
 * opname_periods, FK penutupnya, dan relasi `opnamePeriod()` —
 * kelompok diisi OpnamePeriodService (addEntries) dan jalur
 * Task 4-5 mengisi `submitted_at` pada submit kelompok.
 * `verified_by`/`approved_at` diisi Task 5.
 *
 * Relasi bukti `attachments()` terfilter ke keempat tipe bukti
 * dan gate §7.2 di ProgressEvidenceService (Task 3) — fondasi
 * Task 2 sengaja tidak memeriksa gate shop drawing/foto apa pun
 * saat create. Relasi `opnamePeriod()` dideklarasikan Task 4
 * bersama FK penutupnya (ruling K1).
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek
 * (bukan dari form); `measured_by` adalah aktor pembuat atau
 * user terpilih yang tervalidasi se-company proyek;
 * `client_uuid` diisi hanya jalur sinkronisasi offline Task 6
 * (kolom lahir di task ini, unique global per brief Task 2).
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan
 * per-record pada policy (withinReadScope), sedangkan mutasi
 * memeriksa withinScope strict lewat ProgressEntryService/policy.
 * Pembuatan & perubahan draft menghasilkan tepat satu audit
 * generik observer per perubahan (tanpa audit manual).
 */
class ProgressEntry extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_APPROVED = 'Approved';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'daily_report_id',
        'rab_item_id',
        'opname_period_id',
        'measured_by',
        'verified_by',
        'progress_date',
        'period_volume',
        'cumulative_volume',
        'notes',
        'status',
        'client_uuid',
        'submitted_at',
        'approved_at',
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
            'progress_date' => 'date',
            'period_volume' => 'decimal:4',
            'cumulative_volume' => 'decimal:4',
            'submitted_at' => 'datetime',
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
     * @return BelongsTo<DailyReport, $this>
     */
    public function dailyReport(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class);
    }

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }

    /**
     * Kelompok opname periode pemilik entry ini (FK
     * `opname_period_id`, FK penutup Task 4 ruling K1); null
     * selama entry belum dikelompokkan.
     *
     * @return BelongsTo<OpnamePeriod, $this>
     */
    public function opnamePeriod(): BelongsTo
    {
        return $this->belongsTo(OpnamePeriod::class);
    }

    /**
     * Pengukur progres (FK `measured_by`): aktor pembuat atau
     * user terpilih yang tervalidasi service.
     *
     * @return BelongsTo<User, $this>
     */
    public function measurer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'measured_by');
    }

    /**
     * Pengesah progres (FK `verified_by`); diisi Task 5 saat
     * entry menjadi Approved.
     *
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Bukti progres yang menempel pada entry ini (backup
     * kuantitas + foto sebelum/selama/sesudah), terbaru dulu;
     * histori penuh termasuk status non-gate tetap dapat
     * dibaca dari relasi ini (pola
     * RabItem::technicalSpecifications()).
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->whereIn('type', [
                'photo_before',
                'photo_during',
                'photo_after',
                'backup_quantity',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Inspeksi mutu QC yang spesifik untuk entry ini (Task 1
     * Tahap 6, FK `progress_entry_id`); inspeksi umum tanpa entry
     * spesifik tidak muncul di relasi ini — definisi covering
     * gate-nya hidup di
     * QualityInspectionService::gateResultForEntry.
     *
     * @return HasMany<QualityInspection, $this>
     */
    public function qualityInspections(): HasMany
    {
        return $this->hasMany(QualityInspection::class, 'progress_entry_id');
    }

    /**
     * Uji lab yang spesifik untuk entry ini (Task 2 Tahap 6, FK
     * `progress_entry_id`); uji umum tanpa entry spesifik tidak
     * muncul di relasi ini — definisi covering gate-nya hidup di
     * LabTestService::gateResultForEntry.
     *
     * @return HasMany<LabTest, $this>
     */
    public function labTests(): HasMany
    {
        return $this->hasMany(LabTest::class, 'progress_entry_id');
    }

    /**
     * NCR yang spesifik untuk entry ini (Task 3 Tahap 6, FK
     * `progress_entry_id`); NCR umum tanpa entry spesifik tidak muncul
     * di relasi ini — definisi covering gate-nya hidup di
     * NonConformanceService::hasOpenForEntry (ruling C-1: blokir tanpa
     * syarat flag RabItem).
     *
     * @return HasMany<NonConformance, $this>
     */
    public function nonConformances(): HasMany
    {
        return $this->hasMany(NonConformance::class, 'progress_entry_id');
    }
}
