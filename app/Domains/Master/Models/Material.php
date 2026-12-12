<?php

namespace App\Domains\Master\Models;

use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Material extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    /**
     * Master material ter-scope company/cabang: global scope BranchScope
     * menyaring daftar sesuai CompanyContext (pola Task 9).
     *
     * Kolom is_critical sengaja TANPA nilai default pada model/migrasi:
     * klasifikasi kritis/non-kritis wajib dipilih eksplisit lewat
     * MaterialService::createMaterial (spec §6a) sebelum gate MaterialApproval
     * Tahap 4 membacanya.
     *
     */
    protected bool $branchScoped = true;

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
        'unit_id',
        'category_id',
        'specification',
        'is_active',
        'is_critical',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_critical' => 'boolean',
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
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<MaterialCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MaterialCategory::class, 'category_id');
    }
}
