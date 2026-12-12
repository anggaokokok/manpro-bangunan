<?php

namespace App\Domains\Platform\Periods\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periode akuntansi proyek per company x cabang x proyek x tahun/bulan.
 *
 * status hanya bergerak Open -> Closed lewat PeriodLockService::lock()
 * (tidak ada jalur unlock); locked_at/locked_by diisi pada transisi itu.
 * branch_key/project_key adalah kolom bantu NOT NULL untuk unique scope:
 * PostgreSQL menganggap NULL berbeda, jadi null dinormalisasi hook model
 * menjadi sentinel 'ALL' dan id menjadi string id — pola Task 6,
 * berbeda dari Task 5 yang memakai kode branch dengan sentinel HQ/PRJ.
 * Kolom bantu itu diturunkan selalu dari branch_id/project_id pada
 * saving, sehingga factory pun tidak dapat membuatnya tidak sinkron.
 */
class ProjectPeriod extends Model
{
    use HasAuditLog, HasFactory;

    public const STATUS_OPEN = 'Open';

    public const STATUS_CLOSED = 'Closed';

    /**
     * The attributes that are mass assignable.
     *
     * branch_key/project_key sengaja tidak fillable: kolom turunan yang
     * selalu dihitung ulang dari branch_id/project_id oleh hook saving.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'year',
        'month',
        'status',
        'locked_at',
        'locked_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'locked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (ProjectPeriod $period): void {
            $period->branch_key = self::branchKeyFor(
                $period->branch_id !== null ? (int) $period->branch_id : null
            );
            $period->project_key = self::projectKeyFor(
                $period->project_id !== null ? (int) $period->project_id : null
            );
        });
    }

    /**
     * Kunci scope cabang untuk unique dan lookup: (string) id, sentinel
     * 'ALL' untuk level company (branch null).
     */
    public static function branchKeyFor(?int $branchId): string
    {
        return $branchId === null ? 'ALL' : (string) $branchId;
    }

    /**
     * Kunci scope proyek untuk unique dan lookup: (string) id, sentinel
     * 'ALL' untuk level company (project null).
     */
    public static function projectKeyFor(?int $projectId): string
    {
        return $projectId === null ? 'ALL' : (string) $projectId;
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
     * @return BelongsTo<User, $this>
     */
    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
