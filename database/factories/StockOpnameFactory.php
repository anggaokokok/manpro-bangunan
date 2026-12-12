<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Company;
use App\Domains\Procurement\Models\StockOpname;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockOpname>
 */
class StockOpnameFactory extends Factory
{
    protected $model = StockOpname::class;

    /**
     * company/project tidak otomatis se-scope (pola factory header
     * existing): fixture wajib override eksplisit agar keduanya
     * sejalan (project adalah proyek pemilik opname). Status Draft
     * mengikuti lifecycle awal opname.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'opname_date' => '2026-03-15',
            'status' => StockOpname::STATUS_DRAFT,
            'finalized_by' => null,
            'finalized_at' => null,
            'notes' => null,
        ];
    }
}
