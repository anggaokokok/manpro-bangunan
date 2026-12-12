<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\MaterialCategory;
use App\Domains\Master\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Material>
 */
class MaterialFactory extends Factory
{
    protected $model = Material::class;

    /**
     * Define the model's default state.
     *
     * Fixture test selalu menyatakan klasifikasi secara eksplisit di
     * definisi ini (kolom NOT NULL tanpa default); pemanggil yang
     * membutuhkan nilai kritis menimpanya secara eksplisit.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'code' => 'MAT-' . strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->words(2, true),
            'unit_id' => Unit::factory(),
            'category_id' => MaterialCategory::factory(),
            'specification' => fake()->word(),
            'is_active' => true,
            'is_critical' => false,
        ];
    }
}
