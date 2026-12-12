<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Tender;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tender>
 */
class TenderFactory extends Factory
{
    protected $model = Tender::class;

    /**
     * Define the model's default state.
     *
     * company/client tidak otomatis se-scope (pola ProjectFactory):
     * fixture wajib override eksplisit bila assertion scope penting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'code' => 'TND-'.strtoupper(fake()->unique()->lexify('???')),
            'title' => fake()->words(3, true),
            'client_id' => Client::factory(),
            'estimated_value' => '1000000000.00',
            'currency_code' => 'IDR',
            'submission_deadline' => now()->addMonth()->toDateString(),
            'status' => Tender::STATUS_OPEN,
            'awarded_bid_id' => null,
        ];
    }
}
