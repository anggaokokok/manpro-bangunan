<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TenderParticipant>
 */
class TenderParticipantFactory extends Factory
{
    protected $model = TenderParticipant::class;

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
            'participant_name' => fake()->company(),
            'contact_name' => fake()->name(),
            'contact_phone' => fake()->phoneNumber(),
            'contact_email' => fake()->safeEmail(),
            'notes' => null,
        ];
    }
}
