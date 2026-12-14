<?php

namespace App\Domains\Contract\Models;

use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Proyek sebagai entitas penuh Tahap 2.
 *
 * Scope baca mengikuti semantik entitas baru Tahap 2: baca lenient
 * (baris branch-null terlihat se-company), putus strict. Model ini
 * sengaja tidak memakai $branchScoped, sehingga BranchScope strict
 * tidak menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan eksplisit pada query resource dan keputusan
 * per-record pada policy (withinReadScope), sedangkan mutasi
 * memeriksa withinScope strict lewat ProjectService/ProjectPolicy.
 *
 * Dua kunci proyek hidup dari entitas yang sama dengan konvensi yang
 * berbeda secara sengaja: numbering memakai kode proyek (sentinel
 * PRJ bila pemanggil memberi null) dan periode memakai (string) id
 * proyek (sentinel ALL). Keduanya tidak disalin silang.
 *
 * Relasi contract() (Task 3) adalah sisi terbalik FK kanonis tunggal
 * contracts.project_id UNIQUE; tidak ada kolom projects.contract_id.
 */
class Project extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_ACTIVE = 'Active';

    public const STATUS_CLOSED = 'Closed';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'code',
        'name',
        'client_id',
        'project_manager_id',
        'estimated_value',
        'currency_code',
        'start_date',
        'end_date',
        'status',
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
            'estimated_value' => 'decimal:2',
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (Project $project): void {
            if ($project->currency_code === null || trim((string) $project->currency_code) === '') {
                $project->currency_code = app(CurrencyService::class)->defaultCurrency();
            } else {
                $project->currency_code = strtoupper(trim((string) $project->currency_code));
            }
        });

        static::saving(static function (Project $project): void {
            if ($project->currency_code !== null && trim((string) $project->currency_code) !== '') {
                $project->currency_code = strtoupper(trim((string) $project->currency_code));
            }
        });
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
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function projectManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'project_manager_id');
    }

    /**
     * @return HasOne<Contract, $this>
     */
    public function contract(): HasOne
    {
        return $this->hasOne(Contract::class);
    }

    /**
     * Baris ledger kas proyek (Task 1 Tahap 7), terurut id
     * pembuatan.
     *
     * @return HasMany<FinancialTransaction, $this>
     */
    public function financialTransactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class)->orderBy('id');
    }

    /**
     * Dokumen termin (invoice) proyek (Task 2 Tahap 7), terurut id
     * pembuatan.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }

    /**
     * Catatan serah terima proyek (Task 7 Tahap 8): maksimal satu
     * PHO dan satu FHO per proyek (unique `(project_id, type)`).
     *
     * @return HasMany<ProjectHandover, $this>
     */
    public function handovers(): HasMany
    {
        return $this->hasMany(ProjectHandover::class);
    }
}
