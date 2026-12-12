<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contract>
 */
class ContractFactory extends Factory
{
    protected $model = Contract::class;

    /**
     * Define the model's default state.
     *
     * company/project tidak otomatis se-scope (pola ProjectFactory):
     * fixture wajib override eksplisit agar company/branch/currency
     * sejalan dengan proyeknya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'number' => 'FACTORY-CONTRACT-'.strtoupper(fake()->unique()->lexify('????????')),
            'value' => '100000000.00',
            'currency_code' => 'IDR',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'retention_percent' => '5.00',
            'retention_release_schedule' => null,
            'payment_term_days' => 30,
            'payment_term_description' => null,
            'status' => Contract::STATUS_DRAFT,
        ];
    }
}
