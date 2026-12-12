<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContractGuarantee>
 */
class ContractGuaranteeFactory extends Factory
{
    protected $model = ContractGuarantee::class;

    /**
     * Define the model's default state.
     *
     * company/contract tidak otomatis se-scope (pola factory lain):
     * fixture wajib override eksplisit bila assertion scope penting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'contract_id' => Contract::factory(),
            'type' => ContractGuarantee::TYPE_PERFORMANCE,
            'amount' => '5000000.00',
            'currency_code' => 'IDR',
            'issuer' => fake()->company(),
            'issued_date' => '2026-01-01',
            'expires_on' => now()->addYear()->toDateString(),
        ];
    }
}
