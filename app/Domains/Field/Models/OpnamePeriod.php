<?php

namespace App\Domains\Field\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Models\Invoice;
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
 * Kelompok opname per periode proyek: header pengajuan approval
 * `opname_period` yang menghimpun ProgressEntry Draft milik satu
 * proyek dalam satu rentang tanggal `[period_start, period_end]`.
 *
 * Lifecycle: Draft -> Submitted -> Approved|Rejected. Transisi
 * Draft -> Submitted hanya lewat OpnamePeriodService::
 * submitForApproval (entry anggota ikut menjadi Submitted);
 * Approved/Rejected hanya lewat finalisasi approval Task 5 —
 * task ini sengaja tidak mendaftarkan handler subjek
 * `opname_period`, sehingga keputusan approval sebelum Task 5
 * hanya menyelesaikan ApprovalRequest tanpa memfinalisasi
 * kelompok/entry.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemilik
 * (bukan dari form); `number` adalah nomor dokumen kanonis dari
 * DocumentNumberService (jenis `opname_period`, tahun dari
 * `period_start`). `period_type` Weekly|Monthly dan rentang
 * tanggal divalidasi service; overlap antar-kelompok proyek yang
 * sama berstatus Draft/Submitted/Approved juga ditolak service
 * (Rejected tidak menghalangi).
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan
 * per-record pada policy (withinReadScope), sedangkan mutasi
 * memeriksa withinScope strict lewat OpnamePeriodService/policy.
 * Transisi submit menulis tepat satu audit manual `submitted`
 * pada kelompok dengan suppressNextAuditLog() pada perubahan
 * yang sama; entry anggota disimpan tanpa suppress sehingga
 * baris `updated` generik observer tercatat per entry.
 */
class OpnamePeriod extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const PERIOD_TYPE_WEEKLY = 'Weekly';

    public const PERIOD_TYPE_MONTHLY = 'Monthly';

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_SUBMITTED = 'Submitted';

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
        'project_id',
        'number',
        'period_type',
        'period_start',
        'period_end',
        'status',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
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
            'period_start' => 'date',
            'period_end' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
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
     * Pengaju kelompok (FK `submitted_by`); diisi service saat
     * submit.
     *
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Penyelesai approval kelompok (FK `approved_by`); diisi
     * handler Task 5 saat Approved.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Entry progres anggota kelompok ini, terurut id pembuatan.
     *
     * @return HasMany<ProgressEntry, $this>
     */
    public function progressEntries(): HasMany
    {
        return $this->hasMany(ProgressEntry::class)->orderBy('id');
    }

    /**
     * Dokumen termin (invoice) yang memakai kelompok ini sebagai
     * opname pemicu (Task 2 Tahap 7), terurut id pembuatan.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }
}
