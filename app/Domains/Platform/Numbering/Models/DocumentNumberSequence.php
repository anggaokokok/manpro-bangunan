<?php

namespace App\Domains\Platform\Numbering\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bucket sequence penomoran per company x branch_key x project_key x
 * document_type x year. branch_key memakai kode branch dengan sentinel HQ
 * untuk pusat/company-level, project_key memakai kode proyek dengan
 * sentinel PRJ (mengikuti owning-task Task 5; bukan sentinel ALL milik
 * Task 6/8). Baris ini hanya ditulis DocumentNumberService di dalam
 * transaksi alokasi mandirinya; tidak ada jalur UI untuk mengubahnya.
 */
class DocumentNumberSequence extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_key',
        'project_key',
        'branch_id',
        'document_type',
        'year',
        'current_value',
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
            'current_value' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (DocumentNumberSequence $sequence): void {
            $sequence->document_type = strtoupper(trim((string) $sequence->document_type));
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
     * @return HasMany<IssuedDocumentNumber, $this>
     */
    public function issuedNumbers(): HasMany
    {
        return $this->hasMany(IssuedDocumentNumber::class, 'sequence_id');
    }
}
