<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContractAmendment>
 */
class ContractAmendmentFactory extends Factory
{
    protected $model = ContractAmendment::class;

    /**
     * Define the model's default state.
     *
     * company/project/contract/revisions tidak otomatis sejalan
     * (pola ContractFactory/RabRevisionFactory): fixture wajib
     * override eksplisit agar company/branch se-scope dan proyek
     * kontrak = proyek revisi sumber. Test perilaku VO berjalan
     * lewat ContractAmendmentService, bukan factory ini.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'contract_id' => Contract::factory(),
            'source_rab_revision_id' => RabRevision::factory(),
            'rab_revision_id' => null,
            'number' => 'FACTORY-AMENDMENT-'.strtoupper(fake()->unique()->lexify('????????')),
            'title' => fake()->words(3, true),
            'reason' => fake()->sentence(),
            'effective_date' => null,
            'change_amount' => '0.00',
            'status' => ContractAmendment::STATUS_DRAFT,
        ];
    }
}
