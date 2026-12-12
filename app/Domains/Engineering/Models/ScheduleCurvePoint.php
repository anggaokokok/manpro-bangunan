<?php

namespace App\Domains\Engineering\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Satu titik kurva-S rencana: snapshot per RabRevision yang ditulis
 * massal oleh ScheduleCurveService::generateForRevision dari bobot
 * alokasi task atas tanggal rencana task.
 *
 * Baris snapshot menolak perubahan dari luar service kurva: listener
 * updating/deleting melempar LogicException (pola AuditLog Tahap 1) —
 * satu-satunya penghapus sah adalah regenerasi oleh
 * generateForRevision yang menghapus baris revisi itu sendiri di
 * dalam transaksinya lewat query set (yang tidak memicu event model).
 * Model ini sengaja tidak memakai $branchScoped dan tidak punya
 * factory (pola entitas baru Tahap 2: baca lenient lewat
 * policy/resource, tulis massal hanya lewat service).
 */
class ScheduleCurvePoint extends Model
{
    use HasAuditLog, HasCompanyBranch;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'rab_revision_id',
        'curve_date',
        'daily_weight_percent',
        'cumulative_weight_percent',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'curve_date' => 'date',
            'daily_weight_percent' => 'decimal:6',
            'cumulative_weight_percent' => 'decimal:6',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Kurva-S rencana adalah snapshot dan tidak dapat diubah atau dihapus secara langsung.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Kurva-S rencana adalah snapshot dan tidak dapat diubah atau dihapus secara langsung.');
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
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<RabRevision, $this>
     */
    public function rabRevision(): BelongsTo
    {
        return $this->belongsTo(RabRevision::class);
    }
}
