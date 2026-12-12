<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Models\StockMovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockMovement>
 */
class StockMovementFactory extends Factory
{
    protected $model = StockMovement::class;

    /**
     * company/project/material/created_by tidak otomatis se-scope
     * (pola factory header existing): fixture wajib override
     * eksplisit agar company/branch sejalan dengan proyek dan
     * materialnya. Default movement masuk generik tanpa sumber.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'material_id' => Material::factory(),
            'rab_item_id' => null,
            'type' => StockMovement::TYPE_IN,
            'quantity' => '1.0000',
            'unit_cost' => '1000.0000',
            'currency_code' => 'IDR',
            'movement_date' => '2026-03-12',
            'source_type' => null,
            'source_id' => null,
            'purchase_order_line_id' => null,
            'goods_receipt_line_id' => null,
            'notes' => null,
            'created_by' => User::factory(),
        ];
    }
}
