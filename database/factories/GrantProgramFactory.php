<?php

namespace Database\Factories;

use App\Enums\AidForm;
use App\Enums\AidScheme;
use App\Enums\GrantProgramStatus;
use App\Enums\ValidationState;
use App\Models\GrantProgram;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GrantProgram>
 */
class GrantProgramFactory extends Factory
{
    protected $model = GrantProgram::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Bando '.fake()->unique()->words(2, true);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'funding_entity' => 'Regione di prova',
            'measure' => 'Linea A',
            'territory' => 'Puglia',
            'description' => fake()->sentence(),
            'official_url' => 'https://example.test/bando',
            'aid_scheme' => AidScheme::DeMinimis,
            'aid_forms' => [AidForm::Grant->value],
            'window_opens_at' => now()->subMonth()->toDateString(),
            'window_closes_at' => now()->addMonths(3)->toDateString(),
            'status' => GrantProgramStatus::Open,
            'eligible_company_sizes' => ['micro', 'piccola', 'media'],
            'validation_state' => ValidationState::DaValidare,
            'is_active' => true,
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (): array => [
            'status' => GrantProgramStatus::Closed,
            'window_closes_at' => now()->subWeek()->toDateString(),
        ]);
    }

    public function upcoming(): static
    {
        return $this->state(fn (): array => [
            'status' => GrantProgramStatus::Upcoming,
            'window_opens_at' => now()->addMonth()->toDateString(),
        ]);
    }

    public function validated(): static
    {
        return $this->state(fn (): array => [
            'validation_state' => ValidationState::Validata,
            'validated_at' => now(),
        ]);
    }
}
