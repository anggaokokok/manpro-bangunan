<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payable>
 */
class PayableFactory extends Factory
{
    protected $model = Payable::class;

    /**
     * company/project/purchase_order/purchase_order_line tidak
     * otomatis se-scope (pola factory header existing): fixture
     * wajib override eksplisit agar rujukan sejalan dengan PO dan
     * proyek asalnya. Default hutang supplier generik tanpa baris
     * penerimaan (diisi fixture yang menguji jalur penerimaan).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'purchase_order_id' => PurchaseOrder::factory(),
            'purchase_order_line_id' => PurchaseOrderLine::factory(),
            'goods_receipt_line_id' => null,
            'supplier_id' => null,
            'subcontractor_id' => null,
            'rab_item_id' => null,
            'quantity' => '1.0000',
            'unit_price' => '1000.00',
            'currency_code' => 'IDR',
            'payable_date' => '2026-03-10',
            'status' => Payable::STATUS_OPEN,
            'notes' => null,
        ];
    }
}
