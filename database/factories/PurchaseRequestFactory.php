<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Models\PurchaseRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseRequest>
 */
class PurchaseRequestFactory extends Factory
{
    protected $model = PurchaseRequest::class;

    /**
     * company/project/requester tidak otomatis se-scope (pola
     * DocumentTransmittalFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek dan pemohonnya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'number' => 'FACTORY-PURCHASE-REQUEST-'.strtoupper(fake()->unique()->lexify('????????')),
            'status' => PurchaseRequest::STATUS_DRAFT,
            'requested_by' => User::factory(),
            'submitted_at' => null,
            'notes' => null,
        ];
    }
}
