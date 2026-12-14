<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectHandover>
 */
class ProjectHandoverFactory extends Factory
{
    protected $model = ProjectHandover::class;

    /**
     * Define the model's default state.
     *
     * company/project/aktor tidak otomatis se-scope (pola factory
     * header existing): fixture wajib override eksplisit agar
     * company/branch sejalan dengan proyek pemiliknya. Pencatatan
     * lewat service pemiliknya untuk jalur bisnis; factory dipakai
     * untuk fixture baca/gerbang (mis. pelepasan retensi historis dan
     * seed penyesuaian fixture Tahap 7).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'type' => ProjectHandover::TYPE_PHO,
            'handover_date' => fake()->date(),
            'notes' => fake()->sentence(),
            'recorded_by' => User::factory(),
        ];
    }
}
