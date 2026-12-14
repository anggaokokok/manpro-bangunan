<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /**
     * Define the model's default state.
     *
     * company/project/contract/opname tidak otomatis se-scope
     * (pola factory header existing): fixture wajib override
     * eksplisit agar company/branch sejalan dengan proyek
     * pemiliknya. Pembuatan record hanya lewat InvoiceService —
     * factory dipakai untuk fixture baca. Default adalah draft
     * termin tanpa nomor se-mata-uang proyek.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'contract_id' => Contract::factory(),
            'opname_period_id' => OpnamePeriod::factory(),
            'number' => null,
            'status' => Invoice::STATUS_DRAFT,
            'invoice_date' => '2026-04-05',
            'currency_code' => 'IDR',
            'retention_percent_snapshot' => '5.00',
            'contract_current_value_snapshot' => '100000000.00',
            'gross_amount' => '0.00',
            'retention_amount' => '0.00',
            'net_amount' => '0.00',
            'tax_invoice_number' => null,
            'tax_invoice_date' => null,
            'submitted_by' => null,
            'submitted_at' => null,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
            'notes' => null,
        ];
    }
}
