<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Attendance>
 */
class AttendanceFactory extends Factory
{
    protected $model = Attendance::class;

    /**
     * Define the model's default state.
     *
     * company/project/recorder/worker tidak otomatis se-scope
     * (pola ToolboxMeetingFactory): fixture wajib override
     * eksplisit agar company/branch sejalan dengan proyek
     * induknya. Pembuatan record hanya lewat
     * AttendanceService — factory dipakai untuk fixture baca.
     * Default adalah baris worker Present (headcount 1).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'daily_report_id' => null,
            'worker_id' => Worker::factory(),
            'subcontractor_id' => null,
            'headcount' => 1,
            'trade' => null,
            'work_date' => fake()->date(),
            'status' => Attendance::STATUS_PRESENT,
            'notes' => null,
            'recorded_by' => User::factory(),
        ];
    }
}
