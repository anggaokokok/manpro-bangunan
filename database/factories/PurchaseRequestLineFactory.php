<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Unit;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseRequestLine>
 */
class PurchaseRequestLineFactory extends Factory
{
    protected $model = PurchaseRequestLine::class;

    /**
     * company/header/material/unit tidak otomatis se-scope (pola
     * factory line existing): fixture wajib override eksplisit
     * agar ketiganya sejalan dengan header MRQ-nya, termasuk
     * unit snapshot mengikuti material yang dipilih.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'purchase_request_id' => PurchaseRequest::factory(),
            'material_id' => Material::factory(),
            'rab_item_id' => null,
            'unit_id' => Unit::factory(),
            'quantity' => '1.0000',
            'required_date' => null,
            'notes' => null,
        ];
    }
}
