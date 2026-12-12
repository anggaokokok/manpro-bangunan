<?php

namespace App\Domains\Master\Models;

use App\Domains\Platform\Audit\Support\HasAuditLog;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu komponen analisa harga satuan milik sebuah WorkItem.
 *
 * Entitas anak: tidak membawa company_id/branch_id sendiri — scope-nya
 * diwarisi dari WorkItem induk, mengikuti pola entitas anak lain
 * (mis. ApprovalStep). unit_price didenominasi currency_code milik
 * WorkItem induk (default IDR). Perubahan baris ini diaudit lewat
 * HasAuditLog agar perubahan komponen AHSP terekam before/after.
 */
class AhspLine extends Model
{
    use HasAuditLog, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'work_item_id',
        'name',
        'coefficient',
        'unit_id',
        'unit_price',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'coefficient' => 'decimal:4',
            'unit_price' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<WorkItem, $this>
     */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
