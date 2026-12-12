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
 * Satu relasi dependensi antar-task dalam satu proyek: task
 * predecessor harus mendahului/bertumpang tindih dengan task
 * successor sesuai type (FS|SS|FF|SF) + lag_days (boleh negatif).
 *
 * project_id adalah denormalisasi dari proyek kedua task; guard
 * pasangan se-proyek dan se-revisi ditegakkan ScheduleService
 * sebelum tulis, sedangkan siklus jaringan adalah tanggung
 * jawab CpmService (Task 8). Model ini sengaja tidak memakai
 * $branchScoped (pola entitas baru Tahap 2: baca lenient lewat
 * policy/resource, tulis strict lewat service).
 */
class ScheduleTaskDependency extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const TYPE_FS = 'FS';

    public const TYPE_SS = 'SS';

    public const TYPE_FF = 'FF';

    public const TYPE_SF = 'SF';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_FS,
        self::TYPE_SS,
        self::TYPE_FF,
        self::TYPE_SF,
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
        'predecessor_task_id',
        'successor_task_id',
        'type',
        'lag_days',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'lag_days' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lag_days' => 'integer',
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
    public function predecessorTask(): BelongsTo
    {
        return $this->belongsTo(ScheduleTask::class, 'predecessor_task_id');
    }

    /**
     * @return BelongsTo<ScheduleTask, $this>
     */
    public function successorTask(): BelongsTo
    {
        return $this->belongsTo(ScheduleTask::class, 'successor_task_id');
    }
}
