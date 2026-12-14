<?php

namespace App\Domains\FieldHR\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu entri upah manual per periode (Task 8 Tahap 6): rekap
 * KEWAJIBAN kepada satu worker atau satu subkon untuk satu
 * rentang periode — BUKAN transaksi kas dan BUKAN Payable
 * (pembayaran upah adalah domain keuangan Tahap 7). Tidak ada
 * kolom status dan tidak ada FK pembayaran pada tahap ini.
 *
 * `amount` adalah nilai manual per entri apa adanya: master
 * Worker/Subcontractor tidak membawa field tarif, sehingga
 * sistem tidak menghitung tarif x hari dan tidak pernah
 * menurunkan angka dari Attendance (keputusan builder-check
 * Tahap 1 + ruling C-7). `currency_code` adalah snapshot mata
 * uang proyek saat create. Duplikat (orang, periode)
 * diperbolehkan sebagai baris kewajiban terpisah — pencegahan
 * sistem adalah angka dari rumus karangan, bukan jumlah baris
 * manual. Koreksi rekap kewajiban lewat entri baru (tidak ada
 * update payroll).
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek
 * pemilik. Scope mengikuti semantik entitas baru: model
 * sengaja tidak memakai $branchScoped, filter lenient
 * diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan pembuatan
 * memeriksa withinScope strict lewat service.
 */
class PayrollEntry extends Model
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
        'number',
        'worker_id',
        'subcontractor_id',
        'rab_item_id',
        'period_start',
        'period_end',
        'amount',
        'currency_code',
        'notes',
        'recorded_by',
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
            'amount' => 'decimal:2',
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

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }

    /**
     * Pencatat payroll (FK `recorded_by`): aktor create.
     *
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
