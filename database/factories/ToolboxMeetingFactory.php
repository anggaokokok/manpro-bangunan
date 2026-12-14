<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ToolboxMeeting>
 */
class ToolboxMeetingFactory extends Factory
{
    protected $model = ToolboxMeeting::class;

    /**
     * Define the model's default state.
     *
     * company/project/leader tidak otomatis se-scope (pola
     * SafetyInspectionFactory): fixture wajib override
     * eksplisit agar company/branch sejalan dengan proyek
     * induknya. Pembuatan record hanya lewat
     * ToolboxMeetingService — factory dipakai untuk fixture
     * baca.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'meeting_date' => fake()->date(),
            'led_by' => User::factory(),
            'topic' => fake()->sentence(4),
            'notes' => null,
            'ppe_check_notes' => fake()->sentence(),
            'attendees_notes' => null,
        ];
    }
}
