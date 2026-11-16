<?php

namespace Database\Factories;

use App\Enums\ValidationState;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GrantExpenseCategory>
 */
class GrantExpenseCategoryFactory extends Factory
{
    protected $model = GrantExpenseCategory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'grant_program_id' => GrantProgram::factory(),
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->words(2, true),
            'counts_toward_threshold' => false,
            'sort_order' => 0,
            'is_active' => true,
            'validation_state' => ValidationState::DaValidare,
        ];
    }
}
