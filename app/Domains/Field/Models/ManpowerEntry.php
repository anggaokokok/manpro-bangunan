<?php

namespace App\Domains\Field\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris manpower laporan harian: tepat satu sumber terisi
 * (`worker_id` XOR `subcontractor_id`, ditegakkan
 * DailyReportService). Baris worker selalu headcount 1; baris
 * subkon membawa headcount jumlah kru dan snapshot peran bebas
 * pada `trade`.
 *
 * Baris hanya dapat diganti selama header Draft (service
 * mengganti seluruh baris lewat updateDraft); sesudah header
 * Submitted baris membeku. Pembuatan/penggantian baris adalah
 * bagian dari pembuatan/pengubahan draft header, bukan audit
 * tersendiri — audit generik baris ditekan di
 * DailyReportService sehingga satu pembuatan/perubahan laporan
 * tetap satu baris audit header (pola PurchaseRequestLine).
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * policy/service DailyReport.
 */
class ManpowerEntry extends Model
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
        'daily_report_id',
        'worker_id',
        'subcontractor_id',
        'headcount',
        'trade',
        'notes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'headcount' => 1,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headcount' => 'integer',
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
     * @return BelongsTo<DailyReport, $this>
     */
    public function dailyReport(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class);
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /**
     * @return BelongsTo<Subcontractor, $this>
     */
    public function subcontractor(): BelongsTo
    {
        return $this->belongsTo(Subcontractor::class);
    }
}
