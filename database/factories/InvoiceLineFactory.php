<?php

namespace Database\Factories;

use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Models\InvoiceLine;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoiceLine>
 */
class InvoiceLineFactory extends Factory
{
    protected $model = InvoiceLine::class;

    /**
     * Define the model's default state.
     *
     * company/invoice/item tidak otomatis se-scope (pola factory
     * header existing): fixture wajib override eksplisit agar
     * company/branch sejalan dengan header induknya. Baris resmi
     * lahir hanya lewat InvoiceService::createDraft — factory
     * dipakai untuk fixture baca.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'invoice_id' => Invoice::factory(),
            'rab_item_id' => RabItem::factory(),
            'cumulative_volume' => '40.0000',
            'unit_price' => '200000.00',
            'cumulative_amount' => '8000000.00',
            'prior_gross_amount' => '0.00',
            'gross_amount' => '8000000.00',
            'retention_amount' => '400000.00',
            'net_amount' => '7600000.00',
        ];
    }
}
