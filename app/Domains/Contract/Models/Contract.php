<?php

namespace App\Domains\Contract\Models;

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
 * Kontrak utama proyek: induk finansial proyek (nilai, retensi, dan
 * syarat termin sebagai data; invoicing/transaksi termin adalah
 * Tahap 7).
 *
 * Scope mengikuti semantik entitas baru Tahap 2 (pola Project): model
 * ini sengaja tidak memakai $branchScoped, sehingga BranchScope strict
 * tidak menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat ContractService/ContractPolicy.
 *
 * `value` adalah nilai kontrak ASAL dan tidak pernah ditulis ulang;
 * VO (Task 12) tidak menulis kolom ini. `currentValue()` diturunkan
 * dari `value` + jumlah change_amount amendment Approved (Task 12,
 * signature sama persis dengan Task 3).
 *
 * Kontrak tidak memiliki approval chain sendiri (tidak ada di gate
 * §5.3); VO memakai chain rab_revision pada Task 12.
 */
class Contract extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_ACTIVE = 'Active';

    public const STATUS_COMPLETED = 'Completed';

    public const STATUS_TERMINATED = 'Terminated';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'tender_id',
        'number',
        'value',
        'currency_code',
        'start_date',
        'end_date',
        'retention_percent',
        'retention_release_schedule',
        'payment_term_days',
        'payment_term_description',
        'status',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'retention_percent' => '0.00',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'start_date' => 'date',
            'end_date' => 'date',
            'retention_percent' => 'decimal:2',
            'retention_release_schedule' => 'array',
            'payment_term_days' => 'integer',
        ];
    }

    /**
     * Nilai kini kontrak: nilai asal + jumlah change_amount seluruh
     * amendment Approved kontrak ini (Task 12; signature sama dengan
     * Task 3). `value` asal tidak pernah ditulis ulang oleh VO.
     * Kontrak tanpa amendment Approved berperilaku persis Task 3
     * (sama dengan nilai asal). Penjumlahan bcmath per baris tanpa
     * float pada skala 2.
     */
    public function currentValue(): string
    {
        $total = bcadd((string) ($this->value ?? '0'), '0', 2);

        foreach ($this->amendments()->where('status', ContractAmendment::STATUS_APPROVED)->get() as $amendment) {
            $total = bcadd($total, bcadd((string) $amendment->change_amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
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
     * Tender asal kontrak hasil award (Task 4); null untuk kontrak
     * yang dibuat manual lewat ContractService (Task 3).
     *
     * @return BelongsTo<Tender, $this>
     */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }

    /**
     * @return HasMany<ContractGuarantee, $this>
     */
    public function guarantees(): HasMany
    {
        return $this->hasMany(ContractGuarantee::class);
    }

    /**
     * Relasi ke amendment VO (tabel lahir pada Task 12).
     *
     * @return HasMany<ContractAmendment, $this>
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(ContractAmendment::class);
    }
}
