<?php

namespace App\Domains\Platform\Approvals\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rantai persetujuan terkonfigurasi untuk satu subject_key pada scope
 * company x cabang; steps adalah list terurut
 * [{"role": string, "label": string}].
 *
 * branch_key adalah kolom bantu unique kanonis Task 8 (pola Task 6):
 * (string) branch_id, sentinel 'ALL' bila branch null (level company),
 * selalu dihitung ulang dari branch_id oleh hook saving sehingga
 * factory/UI pun tidak dapat membuatnya tidak sinkron. branch_key
 * sengaja tidak fillable.
 */
class ApprovalChainConfig extends Model
{
    use HasAuditLog;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'subject_key',
        'steps',
        'is_active',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (ApprovalChainConfig $config): void {
            $config->branch_key = self::branchKeyFor(
                $config->branch_id !== null ? (int) $config->branch_id : null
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
}
