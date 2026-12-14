<?php

namespace App\Domains\Finance\Models;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Dokumen termin (invoice) proyek: tagihan owner yang lahir dari
 * satu OpnamePeriod Approved pemicu (fondasi Tahap 7, Task 2).
 * Snapshot keuangan header adalah jumlah baris termin yang
 * tersimpan dan tidak pernah dihitung ulang sesudah terbit;
 * `retention_percent_snapshot` dan
 * `contract_current_value_snapshot` membekukan persen retensi dan
 * nilai kini kontrak hidup saat Draft dibuat.
 *
 * Lifecycle: Draft -> Submitted -> Approved|Rejected (approval,
 * Task 3), Approved -> Paid (penerimaan tergate berkas, Task 3/4),
 * Draft -> Cancelled (hanya draft). `number` null selama Draft;
 * dialokasikan hanya saat submit oleh Task 3. Status mengikat
 * kumulatif termin adalah BINDING_STATUSES (Draft/Submitted/
 * Approved/Paid); Rejected/Cancelled tidak mengikat.
 *
 * Scope mengikuti semantik entitas baru: model tidak memakai
 * $branchScoped; baca lenient lewat policy/resource, tulis strict
 * lewat InvoiceService. `company_id`/`branch_id` selalu
 * diturunkan dari proyek. Info faktur pajak adalah data manual
 * melekat, bukan hitungan pajak dan bukan syarat gate.
 */
class Invoice extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    public const STATUS_PAID = 'Paid';

    public const STATUS_CANCELLED = 'Cancelled';

    /**
     * Status yang mengikat kumulatif termin (pola reservasi volume
     * Tahap 5): gross baris berstatus ini mengurangi eligibilitas
     * termin sesudahnya; Rejected/Cancelled tidak mengikat.
     *
     * @var list<string>
     */
    public const BINDING_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_APPROVED,
        self::STATUS_PAID,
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
        'contract_id',
        'opname_period_id',
        'number',
        'status',
        'invoice_date',
        'currency_code',
        'retention_percent_snapshot',
        'contract_current_value_snapshot',
        'gross_amount',
        'retention_amount',
        'net_amount',
        'tax_invoice_number',
        'tax_invoice_date',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'notes',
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
            'invoice_date' => 'date',
            'tax_invoice_date' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'retention_percent_snapshot' => 'decimal:2',
            'contract_current_value_snapshot' => 'decimal:2',
            'gross_amount' => 'decimal:2',
            'retention_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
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
     * Kontrak proyek pada snapshot pembuatan Draft.
     *
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * OpnamePeriod Approved pemicu termin ini.
     *
     * @return BelongsTo<OpnamePeriod, $this>
     */
    public function opnamePeriod(): BelongsTo
    {
        return $this->belongsTo(OpnamePeriod::class);
    }

    /**
     * Pengaju termin (FK `submitted_by`); diisi Task 3 saat submit.
     *
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Penyelesai approval termin (FK `approved_by`); diisi handler
     * Task 3 saat Approved.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Baris termin per RabItem, terurut id pembuatan.
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('id');
    }

    /**
     * Berkas gate termin: BA tertanda (`signed_minutes`) dan berkas
     * invoice (`invoice_document`) yang menempel pada header,
     * terbaru dulu. Histori penuh termasuk status non-gate tetap
     * terbaca dari relasi ini (pola ProgressEntry::attachments()).
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function gateDocuments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->whereIn('type', ['signed_minutes', 'invoice_document'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
