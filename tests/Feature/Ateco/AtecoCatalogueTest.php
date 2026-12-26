<?php

namespace Tests\Feature\Ateco;

use App\Models\User;
use App\Services\Ateco\AtecoCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AtecoCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_i_codici_hanno_il_nome_della_loro_classificazione(): void
    {
        $ateco = app(AtecoCatalogue::class);

        $this->assertSame('Produzione di prodotti alimentari', $ateco->title('10'));
        $this->assertSame('Industrie alimentari', $ateco->title('10', AtecoCatalogue::V2022));
        $this->assertSame(['2025'], $ateco->versionsOf('62.10.00'));
        $this->assertSame(['2022'], $ateco->versionsOf('62.01.00'));
        $this->assertFalse($ateco->exists('10.99.99'));
        $this->assertSame('62.01', $ateco->normalize('6201'));
    }

    public function test_si_riconosce_quale_classificazione_usa_un_elenco(): void
    {
        $ateco = app(AtecoCatalogue::class);

        $this->assertSame('2025', $ateco->versionOf(['10', '43.50.00']));
        $this->assertSame('2022', $ateco->versionOf(['10', '62.01']));
        $this->assertSame('2025', $ateco->versionOf(['10'], '10 Produzione di prodotti alimentari'));
        $this->assertSame('2022', $ateco->versionOf(['10'], '10 INDUSTRIE ALIMENTARI'));
        $this->assertNull($ateco->versionOf(['10'], 'Imprese del settore 10'), 'Il numero da solo non basta.');
    }

    public function test_si_passa_da_una_classificazione_all_altra(): void
    {
        $ateco = app(AtecoCatalogue::class);

        $this->assertContains('62.10.00', $ateco->linked('62.01.00'));
        $this->assertContains('62.01.00', $ateco->linked('62.10.00'));
    }

    public function test_si_cerca_per_codice_e_per_attivita(): void
    {
        $ateco = app(AtecoCatalogue::class);

        $this->assertSame(['62.10', '62.10.0', '62.10.00'], array_column($ateco->search('6210')['results'], 'code'));
        $this->assertContains('10.71.10', array_column($ateco->search('produzione di pane')['results'], 'code'));
        $this->assertSame([], $ateco->search('zzzz')['results']);
        $this->assertStringContainsString('software', (string) $ateco->search('62.10.00')['results'][0]['notes']);
    }

    public function test_la_pagina_e_dello_studio_e_non_dei_clienti(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'viewer']))->get(route('ateco.index', ['q' => 'pane']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Ateco/Index')->where('query', 'pane')->has('results.0.code'));
        $this->actingAs(User::factory()->create(['role' => 'client']))->get(route('ateco.index'))->assertForbidden();
    }
}
