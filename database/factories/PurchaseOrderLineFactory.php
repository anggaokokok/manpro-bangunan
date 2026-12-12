<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Unit;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseOrderLine>
 */
class PurchaseOrderLineFactory extends Factory
{
    protected $model = PurchaseOrderLine::class;

    /**
     * company/header/material/unit tidak otomatis se-scope (pola
     * factory line existing): fixture wajib override eksplisit
     * agar ketiganya sejalan dengan header PO-nya, termasuk unit
     * snapshot mengikuti material yang dipilih.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'purchase_order_id' => PurchaseOrder::factory(),
            'material_id' => Material::factory(),
            'rab_item_id' => null,
            'purchase_request_line_id' => null,
            'unit_id' => Unit::factory(),
            'quantity' => '1.0000',
            'unit_price' => '1000.00',
            'received_quantity' => '0.0000',
            'certified_quantity' => '0.0000',
        ];
    }
}
