<?php

namespace Database\Factories;

use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ManpowerEntry;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Worker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManpowerEntry>
 */
class ManpowerEntryFactory extends Factory
{
    protected $model = ManpowerEntry::class;

    /**
     * company/header/worker tidak otomatis se-scope (pola factory
     * line existing): fixture wajib override eksplisit agar
     * ketiganya sejalan dengan header laporannya. Default adalah
     * baris worker (headcount 1, subcontractor null).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'daily_report_id' => DailyReport::factory(),
            'worker_id' => Worker::factory(),
            'subcontractor_id' => null,
            'headcount' => 1,
            'trade' => null,
            'notes' => null,
        ];
    }
}
