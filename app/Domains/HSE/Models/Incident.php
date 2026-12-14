<?php

namespace App\Domains\HSE\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu insiden keselamatan kerja atas satu proyek (Task 5 Tahap 6)
 * — record K3 terpisah dari gate mutu Task 1–4: TIDAK menyumbang
 * gate opname apa pun. `incident_type`/`severity` TEKS BEBAS wajib
 * (spec tidak mengunci enum — tanpa enum karangan). TANPA kolom
 * status: tindak lanjut selesai diturunkan dari
 * `follow_up_completed_at` non-null (penyelesaiannya hanya lewat
 * IncidentService::completeFollowUp).
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik.
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, filter lenient diterapkan pada query
 * resource dan keputusan per-record pada policy
 * (withinReadScope), sedangkan mutasi memeriksa withinScope
 * strict lewat service/policy.
 */
class Incident extends Model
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
        'incident_date',
        'reported_by',
        'incident_type',
        'severity',
        'description',
        'follow_up_notes',
        'follow_up_completed_at',
        'follow_up_completed_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'incident_date' => 'date',
            'follow_up_completed_at' => 'datetime',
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
     * Pelapor insiden (FK `reported_by`): aktor create atau rujukan
     * se-company proyek yang tervalidasi service.
     *
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /**
     * Aktor yang menyelesaikan tindak lanjut (FK
     * `follow_up_completed_by`); terisi saat completeFollowUp.
     *
     * @return BelongsTo<User, $this>
     */
    public function followUpCompleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_completed_by');
    }
}
