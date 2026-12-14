<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollEntry>
 */
class PayrollEntryFactory extends Factory
{
    protected $model = PayrollEntry::class;

    /**
     * Define the model's default state.
     *
     * company/project/recorder/worker tidak otomatis se-scope
     * (pola AttendanceFactory): fixture wajib override eksplisit
     * agar company/branch sejalan dengan proyek induknya.
     * Pembuatan record hanya lewat PayrollEntryService —
     * factory dipakai untuk fixture baca. Default adalah baris
     * worker dengan amount manual.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'number' => 'PAYROLL-'.fake()->unique()->numerify('#######'),
            'worker_id' => Worker::factory(),
            'subcontractor_id' => null,
            'rab_item_id' => null,
            'period_start' => fake()->date(),
            'period_end' => fake()->date(),
            'amount' => '1000000.00',
            'currency_code' => 'IDR',
            'notes' => null,
            'recorded_by' => User::factory(),
        ];
    }
}
