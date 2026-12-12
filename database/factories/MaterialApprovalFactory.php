<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Procurement\Models\MaterialApproval;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaterialApproval>
 */
class MaterialApprovalFactory extends Factory
{
    protected $model = MaterialApproval::class;

    /**
     * company/project/material tidak otomatis se-scope (pola
     * PurchaseRequestFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek dan materialnya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'material_id' => Material::factory(),
            'rab_item_id' => null,
            'purchase_request_line_id' => null,
            'status' => MaterialApproval::STATUS_DRAFT,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
            'notes' => null,
        ];
    }
}
