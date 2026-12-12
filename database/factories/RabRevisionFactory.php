<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RabRevision>
 */
class RabRevisionFactory extends Factory
{
    protected $model = RabRevision::class;

    /**
     * Define the model's default state.
     *
     * company/project/contract tidak otomatis sejalan (pola
     * ProjectFactory/ContractFactory): fixture wajib override
     * eksplisit agar company/branch/project se-scope. Nomor revisi
     * default acak-unik agar pembuatan banyak revisi factory untuk
     * proyek yang sama tidak menabrak unique per proyek; test yang
     * mengunci urutan nomor harus lewat RabRevisionService.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'contract_id' => null,
            'revision_number' => fake()->unique()->numberBetween(1, 999999),
            'title' => fake()->words(3, true),
            'status' => RabRevision::STATUS_DRAFT,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
        ];
    }
}
