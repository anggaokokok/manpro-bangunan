<?php

namespace App\Domains\Platform\Currency\Models;

use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kurs historis per pasangan mata uang ber-effective_at. company_id null
 * berarti rate global; rate dengan company_id hanya berlaku untuk
 * company itu (CurrencyService tidak pernah meminjam rate company lain).
 * rate adalah string decimal(18,6) di semua boundary — tidak ada float
 * untuk uang/kurs.
 */
class ExchangeRate extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'from_currency',
        'to_currency',
        'rate',
        'effective_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate' => 'decimal:6',
            'effective_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (ExchangeRate $rate): void {
            $rate->from_currency = strtoupper(trim((string) $rate->from_currency));
            $rate->to_currency = strtoupper(trim((string) $rate->to_currency));
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
