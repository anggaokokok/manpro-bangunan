<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SafetyInspection>
 */
class SafetyInspectionFactory extends Factory
{
    protected $model = SafetyInspection::class;

    /**
     * Define the model's default state.
     *
     * company/project/inspector tidak otomatis se-scope (pola
     * NonConformanceFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek induknya.
     * Penyelesaian tindak lanjut hanya lewat
     * SafetyInspectionService — factory dipakai untuk fixture baca.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'inspection_date' => fake()->date(),
            'inspected_by' => User::factory(),
            'location' => fake()->word(),
            'findings' => fake()->sentence(),
            'follow_up_notes' => null,
            'follow_up_completed_at' => null,
            'follow_up_completed_by' => null,
        ];
    }
}
