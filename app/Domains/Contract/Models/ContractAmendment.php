<?php

namespace App\Domains\Contract\Models;

use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Adendum kontrak hasil VO (variation order).
 *
 * VO tidak pernah mengedit revisi RAB Approved yang sudah ada:
 * amendment menautkan revisi sumber yang Approved
 * (`source_rab_revision_id`) ke revisi salinan Draft hasil VO
 * (`rab_revision_id`) yang dibuat ContractAmendmentService lewat
 * RabRevisionService::copyDraftFrom dan diajukan lewat satu-satunya
 * approval chain `rab_revision`. Status amendment adalah MIRROR
 * hasil approval revisi salinan: Approved dengan `change_amount`
 * dihitung ulang saat approve (total revisi hasil - total revisi
 * sumber), atau Rejected. `contracts.value` asal tidak pernah
 * ditulis ulang oleh VO; Contract::currentValue() menurunkan nilai
 * kini dari nilai asal + amendment Approved.
 *
 * Scope mengikuti semantik entitas baru Tahap 2 (pola Contract):
 * model ini sengaja tidak memakai $branchScoped, sehingga
 * BranchScope strict tidak menyembunyikan baris branch-null dari
 * binding/list; filter lenient diterapkan pada query resource dan
 * keputusan per-record pada policy (withinReadScope terhadap
 * kontrak induk), sedangkan mutasi memeriksa withinScope strict
 * lewat ContractAmendmentService/ContractAmendmentPolicy.
 * company_id/branch_id adalah turunan kontrak, selalu ditulis
 * service.
 */
class ContractAmendment extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'contract_id',
        'source_rab_revision_id',
        'rab_revision_id',
        'number',
        'title',
        'reason',
        'effective_date',
        'change_amount',
        'status',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'change_amount' => '0.00',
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
            'change_amount' => 'decimal:2',
            'effective_date' => 'date',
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
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * Revisi sumber VO (Approved saat amendment dibuat).
     *
     * @return BelongsTo<RabRevision, $this>
     */
    public function sourceRabRevision(): BelongsTo
    {
        return $this->belongsTo(RabRevision::class, 'source_rab_revision_id');
    }

    /**
     * Revisi hasil VO (salinan yang diajukan untuk approval).
     *
     * @return BelongsTo<RabRevision, $this>
     */
    public function rabRevision(): BelongsTo
    {
        return $this->belongsTo(RabRevision::class, 'rab_revision_id');
    }
}
