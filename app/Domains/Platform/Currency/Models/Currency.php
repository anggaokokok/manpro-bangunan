<?php

namespace App\Domains\Platform\Currency\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Mata uang yang dikenal fondasi, dikodekan string ISO (mis. IDR, USD).
 * Baris IDR sebagai default dibuat CurrencySeeder; model ini sengaja
 * tanpa HasFactory — factory domain ini hanya ProjectPeriod dan
 * ExchangeRate (daftar Files Task 6), baris currency dibuat seeder/test.
 */
class Currency extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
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
        static::saving(static function (Currency $currency): void {
            $currency->code = strtoupper(trim((string) $currency->code));
        });
    }
}
