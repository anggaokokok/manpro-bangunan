<?php

namespace App\Domains\Platform\Numbering\Models;

use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registry setiap nomor yang pernah diterbitkan, termasuk nomor yang
 * "terbakar" karena pembuatan dokumen pemanggil gagal/rollback setelah
 * alokasi. Baris registry tidak pernah diubah atau dihapus oleh service;
 * mekanisme append-only jalur aplikasi mengikuti pola AuditLog (Task 4)
 * tanpa memakai HasAuditLog agar satu alokasi menghasilkan tepat satu
 * baris audit number_allocated dari DocumentNumberService.
 */
class IssuedDocumentNumber extends Model
{
    /**
     * Nama tabel registry kanonis brief Task 5 (bukan
     * issued_document_numbers hasil tebak table bawaan model).
     */
    protected $table = 'document_numbers';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'sequence_id',
        'company_id',
        'branch_key',
        'project_key',
        'document_type',
        'year',
        'sequence',
        'issued_at',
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
            'sequence' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (IssuedDocumentNumber $issued): void {
            $issued->document_type = strtoupper(trim((string) $issued->document_type));
        });
    }

    /**
     * @return BelongsTo<DocumentNumberSequence, $this>
     */
    public function sequence(): BelongsTo
    {
        return $this->belongsTo(DocumentNumberSequence::class, 'sequence_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
