<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FinancialTransaction>
 */
class FinancialTransactionFactory extends Factory
{
    protected $model = FinancialTransaction::class;

    /**
     * Define the model's default state.
     *
     * company/project/recorder tidak otomatis se-scope (pola
     * factory header existing): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek pemiliknya.
     * Pembuatan record hanya lewat FinancialTransactionService —
     * factory dipakai untuk fixture baca. Default adalah kas
     * manual direct_cost se-mata-uang proyek (rate 1.000000).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'transaction_date' => '2026-03-10',
            'amount' => '1000000.00',
            'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000',
            'amount_project_currency' => '1000000.00',
            'allocation_amount' => null,
            'allocation_currency_code' => null,
            'rab_item_id' => null,
            'purchase_order_id' => null,
            'payable_id' => null,
            'invoice_id' => null,
            'payroll_entry_id' => null,
            'contract_id' => null,
            'retention_stage' => null,
            'counterparty_name' => null,
            'reference' => null,
            'notes' => null,
            'recorded_by' => User::factory(),
        ];
    }
}
