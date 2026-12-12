<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderClarification;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TenderClarification>
 */
class TenderClarificationFactory extends Factory
{
    protected $model = TenderClarification::class;

    /**
     * Define the model's default state.
     *
     * company/tender tidak otomatis se-scope (pola factory lain):
     * fixture wajib override eksplisit bila assertion scope penting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'tender_id' => Tender::factory(),
            'question' => fake()->sentence().'?',
            'answer' => null,
            'clarified_at' => null,
            'status' => TenderClarification::STATUS_OPEN,
        ];
    }
}
