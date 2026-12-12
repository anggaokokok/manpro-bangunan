<?php

namespace App\Domains\Field\Models;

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
 * Laporan harian lapangan: catatan satu proyek untuk satu hari
 * kalender (unique `(project_id, report_date)`), memuat baris
 * manpower dan equipment harian. Lifecycle:
 * Draft -> Submitted -> Locked. `Locked` hanya dicapai lewat
 * finalisasi approval opname Task 5 (`lockByApprovedProgress`);
 * laporan ini sendiri tidak memiliki approval chain di Task 1.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form); `reported_by` adalah aktor create;
 * `client_uuid` diisi hanya jalur sinkronisasi offline Task 6
 * (kolom lahir di task ini, unique komposit
 * `(company_id, client_uuid)` per ruling K4).
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan
 * per-record pada policy (withinReadScope), sedangkan mutasi
 * memeriksa withinScope strict lewat DailyReportService/policy.
 * Transisi status hanya lewat service, yang menulis tepat satu
 * baris audit manual (`submitted`/`locked`) per transisi dengan
 * suppressNextAuditLog() pada perubahan yang sama.
 */
class DailyReport extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_LOCKED = 'Locked';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'report_date',
        'status',
        'reported_by',
        'weather',
        'work_summary',
        'obstacles',
        'instructions',
        'submitted_at',
        'locked_at',
        'client_uuid',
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
            'report_date' => 'date',
            'submitted_at' => 'datetime',
            'locked_at' => 'datetime',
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
     * Pelapor laporan harian = aktor yang membuat laporan
     * (FK `reported_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /**
     * Baris manpower harian, terurut id pembuatan.
     *
     * @return HasMany<ManpowerEntry, $this>
     */
    public function manpowerEntries(): HasMany
    {
        return $this->hasMany(ManpowerEntry::class)->orderBy('id');
    }

    /**
     * Baris equipment harian, terurut id pembuatan.
     *
     * @return HasMany<EquipmentEntry, $this>
     */
    public function equipmentEntries(): HasMany
    {
        return $this->hasMany(EquipmentEntry::class)->orderBy('id');
    }

    /**
     * Pencatatan progres per RabItem di bawah laporan ini
     * (Task 2 Tahap 5), terurut id pembuatan.
     *
     * @return HasMany<ProgressEntry, $this>
     */
    public function progressEntries(): HasMany
    {
        return $this->hasMany(ProgressEntry::class)->orderBy('id');
    }
}
