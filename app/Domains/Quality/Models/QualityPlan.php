<?php

namespace App\Domains\Quality\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Dokumen rencana mutu proyek yang terikat proyek (opsional
 * spesifik per RabItem): judul rencana plus catatan naratif.
 *
 * QualityPlan sengaja TANPA kolom status dan TANPA efek gate —
 * ia hanya dokumen rencana; penegakan mutu pada opname membaca
 * hasil QualityInspection (Task 4), bukan rencana ini. Lifecycle
 * pembuatan/perubahan hanya lewat QualityPlanService.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form). Scope mengikuti semantik entitas baru: model
 * sengaja tidak memakai $branchScoped, sehingga BranchScope strict
 * tidak menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat QualityPlanService/policy.
 */
class QualityPlan extends Model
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
        'rab_item_id',
        'title',
        'notes',
    ];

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
     * Item RAB spesifik rencana ini; null berarti rencana level
     * proyek berlaku umum.
     *
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }
}
