<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectCorrespondence>
 */
class ProjectCorrespondenceFactory extends Factory
{
    protected $model = ProjectCorrespondence::class;

    /**
     * company/project tidak otomatis se-scope (pola
     * DocumentTransmittalFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyeknya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'direction' => ProjectCorrespondence::DIRECTION_INCOMING,
            'number' => 'FACTORY-CORRESPONDENCE-'.strtoupper(fake()->unique()->lexify('????????')),
            'letter_date' => fake()->date(),
            'sender_name' => fake()->company(),
            'recipient_name' => null,
            'subject' => fake()->sentence(4),
            'status' => ProjectCorrespondence::STATUS_REGISTERED,
        ];
    }
}
