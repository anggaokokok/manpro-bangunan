<?php

namespace App\Domains\Field\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris equipment laporan harian: referensi ke equipment
 * master existing plus jam operasi hari itu
 * (`operating_hours` decimal(8,2), divalidasi ketat di
 * DailyReportService: paling banyak 2 digit desimal, > 0 dan
 * <= 24, dinormalisasi bcmath skala 2).
 *
 * Baris hanya dapat diganti selama header Draft (service
 * mengganti seluruh baris lewat updateDraft); sesudah header
 * Submitted baris membeku. Pembuatan/penggantian baris adalah
 * bagian dari pembuatan/pengubahan draft header, bukan audit
 * tersendiri — audit generik baris ditekan di
 * DailyReportService (pola PurchaseRequestLine).
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * policy/service DailyReport.
 */
class EquipmentEntry extends Model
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
        'equipment_id',
        'operating_hours',
        'notes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'operating_hours' => 'decimal:2',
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
     * @return BelongsTo<Equipment, $this>
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }
}
