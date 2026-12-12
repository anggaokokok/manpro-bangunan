<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Supplier;
use App\Domains\Procurement\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseOrder>
 */
class PurchaseOrderFactory extends Factory
{
    protected $model = PurchaseOrder::class;

    /**
     * company/project/supplier tidak otomatis se-scope (pola
     * PurchaseRequestFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek dan suppliernya.
     * `number` null mengikuti Draft; nomor hanya diisi Task 4.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'contract_id' => null,
            'type' => PurchaseOrder::TYPE_MATERIAL,
            'supplier_id' => Supplier::factory(),
            'subcontractor_id' => null,
            'number' => null,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'currency_code' => 'IDR',
            'exchange_rate_to_project' => null,
            'order_date' => '2026-03-06',
            'issued_by' => null,
            'issued_at' => null,
            'notes' => null,
        ];
    }
}
