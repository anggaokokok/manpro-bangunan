<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TenderBid>
 */
class TenderBidFactory extends Factory
{
    protected $model = TenderBid::class;

    /**
     * Define the model's default state.
     *
     * company/tender/participant tidak otomatis se-scope (pola factory
     * lain): fixture wajib override eksplisit bila assertion scope
     * atau kesesuaian tender penting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'tender_id' => Tender::factory(),
            'participant_id' => TenderParticipant::factory(),
            'amount' => '900000000.00',
            'currency_code' => 'IDR',
            'submitted_at' => now()->toDateString(),
            'notes' => null,
            'is_winner' => false,
        ];
    }
}
