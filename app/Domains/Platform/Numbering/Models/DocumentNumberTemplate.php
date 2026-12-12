<?php

namespace App\Domains\Platform\Numbering\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Template format nomor dokumen sebagai data konfigurasi: mengganti format
 * cukup mengubah baris ini, tanpa rombak skema. company_id/branch_id/
 * project_code null berarti kunci scope tersebut tidak membatasi (wildcard
 * dengan spesifisitas lebih rendah); company_id null adalah template global.
 * Hanya baris is_default yang dipertimbangkan DocumentNumberService.
 */
class DocumentNumberTemplate extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_code',
        'document_type',
        'template',
        'is_default',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (DocumentNumberTemplate $template): void {
            $template->document_type = strtoupper(trim((string) $template->document_type));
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
}
