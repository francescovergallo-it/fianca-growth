<?php

namespace Database\Factories;

use App\Enums\ValidationState;
use App\Models\GrantAidIntensity;
use App\Models\GrantProgram;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GrantAidIntensity>
 */
class GrantAidIntensityFactory extends Factory
{
    protected $model = GrantAidIntensity::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'grant_program_id' => GrantProgram::factory(),
            'grant_expense_category_id' => null,
            'company_size' => null,
            'percentage' => 40,
            'validation_state' => ValidationState::DaValidare,
        ];
    }
}
