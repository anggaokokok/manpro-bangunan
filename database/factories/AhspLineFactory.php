<?php

namespace Database\Factories;

use App\Domains\Master\Models\AhspLine;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\WorkItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AhspLine>
 */
class AhspLineFactory extends Factory
{
    protected $model = AhspLine::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'work_item_id' => WorkItem::factory(),
            'name' => fake()->word(),
            'coefficient' => number_format(fake()->randomFloat(4, 0.1, 5), 4, '.', ''),
            'unit_id' => Unit::factory(),
            'unit_price' => number_format(fake()->randomFloat(2, 1000, 100000), 2, '.', ''),
        ];
    }
}
