<?php

namespace Database\Factories;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RabItem>
 */
class RabItemFactory extends Factory
{
    protected $model = RabItem::class;

    /**
     * Define the model's default state.
     *
     * company/project/revisi tidak otomatis sejalan (pola
     * ContractFactory): fixture wajib override eksplisit mengikuti
     * revisi induknya, termasuk code yang unik per revisi.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => Project::factory(),
            'rab_revision_id' => RabRevision::factory(),
            'work_item_id' => null,
            'code' => strtoupper(fake()->unique()->lexify('????')),
            'name' => fake()->words(2, true),
            'specification' => fake()->word(),
            'unit_id' => Unit::factory(),
            'volume' => '1.0000',
            'unit_price' => '100000.00',
            'currency_code' => 'IDR',
            'weight_percent' => '0.0000',
            'requires_shop_drawing' => false,
            'requires_lab_test' => false,
            'requires_qc_inspection' => false,
        ];
    }
}
