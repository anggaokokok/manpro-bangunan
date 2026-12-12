<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Models\StockOpnameLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockOpnameLine>
 */
class StockOpnameLineFactory extends Factory
{
    protected $model = StockOpnameLine::class;

    /**
     * company/header/material tidak otomatis se-scope (pola factory
     * line existing): fixture wajib override eksplisit agar
     * ketiganya sejalan dengan header opname-nya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'stock_opname_id' => StockOpname::factory(),
            'material_id' => Material::factory(),
            'rab_item_id' => null,
            'currency_code' => 'IDR',
            'counted_quantity' => '0.0000',
            'system_quantity' => '0.0000',
        ];
    }
}
