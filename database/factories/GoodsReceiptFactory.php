<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoodsReceipt>
 */
class GoodsReceiptFactory extends Factory
{
    protected $model = GoodsReceipt::class;

    /**
     * company/project/purchase_order tidak otomatis se-scope (pola
     * factory header existing): fixture wajib override eksplisit
     * agar ketiganya sejalan (project/purchase_order adalah proyek
     * dan PO yang sama). `number` null mengikuti Draft; nomor hanya
     * diisi saat Confirmed.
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
            'number' => null,
            'status' => GoodsReceipt::STATUS_DRAFT,
            'received_date' => '2026-03-10',
            'delivery_note_no' => null,
            'confirmed_by' => null,
            'confirmed_at' => null,
            'notes' => null,
        ];
    }
}
