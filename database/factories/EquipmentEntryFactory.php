<?php

namespace Database\Factories;

use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\EquipmentEntry;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EquipmentEntry>
 */
class EquipmentEntryFactory extends Factory
{
    protected $model = EquipmentEntry::class;

    /**
     * company/header/equipment tidak otomatis se-scope (pola
     * factory line existing): fixture wajib override eksplisit
     * agar ketiganya sejalan dengan header laporannya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'daily_report_id' => DailyReport::factory(),
            'equipment_id' => Equipment::factory(),
            'operating_hours' => '1.00',
            'notes' => null,
        ];
    }
}
