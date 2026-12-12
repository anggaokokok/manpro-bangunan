<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentTransmittal>
 */
class DocumentTransmittalFactory extends Factory
{
    protected $model = DocumentTransmittal::class;

    /**
     * company/project tidak otomatis se-scope (pola ContractFactory):
     * fixture wajib override eksplisit agar company/branch sejalan
     * dengan proyeknya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'number' => 'FACTORY-TRANSMITTAL-'.strtoupper(fake()->unique()->lexify('????????')),
            'sender_name' => fake()->company(),
            'recipient_name' => fake()->company(),
            'notes' => null,
            'status' => DocumentTransmittal::STATUS_DRAFT,
            'sent_at' => null,
            'received_at' => null,
            'received_by' => null,
        ];
    }
}
