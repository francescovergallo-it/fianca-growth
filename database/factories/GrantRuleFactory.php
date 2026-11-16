<?php

namespace Database\Factories;

use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Enums\ValidationState;
use App\Models\GrantProgram;
use App\Models\GrantRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GrantRule>
 */
class GrantRuleFactory extends Factory
{
    protected $model = GrantRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'grant_program_id' => GrantProgram::factory(),
            'type' => GrantRuleType::MinShare,
            'scope' => ['category_codes' => ['INN']],
            'params' => ['percent' => 10],
            'message' => 'Innovazione deve pesare almeno il 10% del totale.',
            'severity' => RuleSeverity::Warning,
            'is_active' => true,
            'sort_order' => 0,
            'validation_state' => ValidationState::DaValidare,
        ];
    }
}
