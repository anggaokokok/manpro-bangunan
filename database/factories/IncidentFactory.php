<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\Incident;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Incident>
 */
class IncidentFactory extends Factory
{
    protected $model = Incident::class;

    /**
     * Define the model's default state.
     *
     * company/project/reporter tidak otomatis se-scope (pola
     * NonConformanceFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek induknya.
     * Penyelesaian tindak lanjut hanya lewat IncidentService —
     * factory dipakai untuk fixture baca.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'incident_date' => fake()->date(),
            'reported_by' => User::factory(),
            'incident_type' => fake()->words(2, true),
            'severity' => 'Ringan',
            'description' => fake()->sentence(),
            'follow_up_notes' => null,
            'follow_up_completed_at' => null,
            'follow_up_completed_by' => null,
        ];
    }
}
