<?php

namespace Tests\Feature\Ai;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * L'AI solo su richiesta (decisione del 29/11/2026).
 *
 * L'AI di Growth passa dall'hub FIANCA con il gettone di una persona e
 * spende il credito del cliente: nessun lavoro pianificato, che gira senza
 * nessuno davanti, deve usarla.
 */
class ScheduledAiTest extends TestCase
{
    public function test_nessun_lavoro_pianificato_usa_l_ai(): void
    {
        $comandi = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);

        $radar = $comandi->first(fn ($c) => str_contains($c, 'fianca:radar-collect'));
        $this->assertNotNull($radar);
        $this->assertStringContainsString('--without-ai', $radar);

        $this->assertNull($comandi->first(fn ($c) => str_contains($c, 'app:sync-visure-from-drive')));
    }
}
