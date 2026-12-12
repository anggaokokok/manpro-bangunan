<?php

namespace Database\Seeders;

use App\Domains\Platform\Currency\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    /**
     * Buat baris IDR sebagai mata uang default fondasi. Idempoten:
     * menjalankan seeder berulang memperbarui baris yang sama, tidak
     * membuat duplikat (code unik).
     */
    public function run(): void
    {
        Currency::query()->updateOrCreate(
            ['code' => 'IDR'],
            [
                'name' => 'Indonesian Rupiah',
                'is_default' => true,
            ],
        );
    }
}
