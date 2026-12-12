<?php

namespace App\Domains\Engineering\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu task jadwal dalam satu proyek, opsional terikat ke satu
 * RabRevision milik proyek yang sama.
 *
 * Pasangan planned_start_date/planned_end_date (granularitas
 * tanggal Y-m-d) adalah data bar chart Tahap 2; duration_days
 * inklusif (end - start + 1 hari kalender) hanya ditulis
 * ScheduleService. Scope mengikuti proyek induknya (company/
 * branch/project adalah turunan proyek); model ini sengaja
 * tidak memakai $branchScoped (pola entitas baru Tahap 2: baca
 * lenient lewat policy/resource, tulis strict lewat service).
 */
class ScheduleTask extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_PLANNED = 'Planned';

    public const STATUS_CANCELLED = 'Cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_CANCELLED,
    ];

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
        'code',
        'name',
        'description',
        'planned_start_date',
        'planned_end_date',
        'duration_days',
        'status',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PLANNED,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'planned_start_date' => 'date',
            'planned_end_date' => 'date',
            'duration_days' => 'integer',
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
     * @return BelongsTo<RabRevision, $this>
     */
    public function rabRevision(): BelongsTo
    {
        return $this->belongsTo(RabRevision::class);
    }

    /**
     * @return HasMany<ScheduleMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(ScheduleMilestone::class);
    }

    /**
     * Dependensi di mana task ini adalah successor (dependensi
     * terhadap predecessor-predecessornya).
     *
     * @return HasMany<ScheduleTaskDependency, $this>
     */
    public function predecessorDependencies(): HasMany
    {
        return $this->hasMany(ScheduleTaskDependency::class, 'successor_task_id');
    }

    /**
     * Dependensi di mana task ini adalah predecessor (dependensi
     * successor-successornya terhadap task ini).
     *
     * @return HasMany<ScheduleTaskDependency, $this>
     */
    public function successorDependencies(): HasMany
    {
        return $this->hasMany(ScheduleTaskDependency::class, 'predecessor_task_id');
    }

    /**
     * @return HasMany<ScheduleTaskRabAllocation, $this>
     */
    public function rabAllocations(): HasMany
    {
        return $this->hasMany(ScheduleTaskRabAllocation::class);
    }
}
