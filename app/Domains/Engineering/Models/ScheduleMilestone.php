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
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Penanda tanggal pada jadwal, opsional menempel pada satu task
 * dalam proyek yang sama.
 *
 * Milestone BUKAN node CPM pada Tahap 2: tidak memiliki durasi
 * dan tidak masuk perhitungan CpmService (Task 8). Scope
 * mengikuti proyek induknya; model ini sengaja tidak memakai
 * $branchScoped (pola entitas baru Tahap 2: baca lenient lewat
 * policy/resource, tulis strict lewat service).
 */
class ScheduleMilestone extends Model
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
        'schedule_task_id',
        'code',
        'name',
        'planned_date',
        'description',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'planned_date' => 'date',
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
     * @return BelongsTo<ScheduleTask, $this>
     */
    public function scheduleTask(): BelongsTo
    {
        return $this->belongsTo(ScheduleTask::class);
    }
}
