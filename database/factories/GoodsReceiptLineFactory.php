<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoodsReceiptLine>
 */
class GoodsReceiptLineFactory extends Factory
{
    protected $model = GoodsReceiptLine::class;

    /**
     * company/header/baris PO tidak otomatis se-scope (pola factory
     * line existing): fixture wajib override eksplisit agar
     * ketiganya sejalan dengan header penerimaannya, termasuk
     * purchase_order_line_id milik PO header tersebut.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'goods_receipt_id' => GoodsReceipt::factory(),
            'purchase_order_line_id' => PurchaseOrderLine::factory(),
            'quantity' => '1.0000',
        ];
    }
}
