<?php

namespace Tests\Feature\Grants;

use App\Enums\RuleSeverity;
use App\Models\ToleranceRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La soglia di tolleranza in euro si scrive all'italiana: «1.800,25» è
 * milleottocento virgola venticinque, non 1,80025.
 */
class ToleranceImportiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    }

    public function test_la_soglia_in_euro_all_italiana_si_salva_giusta(): void
    {
        $this->actingAs($this->admin)
            ->post(route('taxonomy.tolerances.store'), [
                'comparison' => ToleranceRule::COMPARISON_AMOUNT,
                'amount_threshold' => '1.800,25',
                'severity' => RuleSeverity::Warning->value,
                'note' => 'Soglia decisa in riunione del 20/12.',
            ])
            ->assertSessionHasNoErrors();

        $rule = ToleranceRule::query()->latest('id')->firstOrFail();

        $this->assertSame(ToleranceRule::COMPARISON_AMOUNT, $rule->comparison);
        $this->assertEqualsWithDelta(1800.25, (float) $rule->amount_threshold, 0.001);
    }
}
