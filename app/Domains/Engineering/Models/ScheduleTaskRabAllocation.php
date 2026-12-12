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
 * Satu alokasi porsi bobot sebuah RabItem ke sebuah ScheduleTask:
 * jembatan bobot RAB <-> jadwal yang menjadi bahan kurva-S rencana
 * (Task 10). allocated_weight_percent adalah porsi bobot ITEM
 * (persen dari total revisi, bukan persen dari bobot item itu
 * sendiri) yang dikerjakan task ini.
 *
 * project_id/company_id/branch_id adalah denormalisasi dari task
 * (identik dengan milik item karena guard service menolak
 * pasangan lintas proyek/lintas revisi sebelum tulis). Model
 * ini sengaja tidak memakai $branchScoped (pola entitas baru
 * Tahap 2: baca lenient lewat policy/resource, tulis strict
 * lewat ScheduleCurveService).
 */
class ScheduleTaskRabAllocation extends Model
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
        'rab_item_id',
        'allocated_weight_percent',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allocated_weight_percent' => 'decimal:4',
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

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }
}
