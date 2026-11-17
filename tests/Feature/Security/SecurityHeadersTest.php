<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Header di sicurezza e pagine di errore.
 *
 * I test più importanti qui sono due, e difendono proprietà opposte:
 *
 * - gli header che **non possono rompere niente** devono esserci sempre;
 * - la CSP, che **può rompere tutto**, deve restare spenta finché non la si
 *   accende di proposito, e accendendola deve partire in sola segnalazione.
 *
 * Una CSP sbagliata non degrada: la pagina resta bianca. Per questo il
 * percorso è report-only prima, enforcing dopo, e i test lo presidiano.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function user(): User
    {
        return User::factory()->admin()->create(['must_change_password' => false]);
    }

    // ------------------------------------------------------------------
    // Header sempre attivi
    // ------------------------------------------------------------------

    public function test_gli_header_di_base_ci_sono_su_ogni_risposta(): void
    {
        $response = $this->actingAs($this->user())->get(route('dashboard'));

        $response->assertOk();

        // Impedisce al browser di indovinare il tipo di un file: un documento
        // caricato dal cliente non deve poter essere interpretato come HTML.
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy');
    }

    /**
     * Anche sulle pagine pubbliche: il login è la pagina più esposta.
     */
    public function test_gli_header_ci_sono_anche_sul_login(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    /**
     * `DENY` e non `SAMEORIGIN`: la piattaforma non si incorpora in nessun
     * iframe, nemmeno proprio.
     */
    public function test_la_piattaforma_non_si_incorpora_in_un_iframe(): void
    {
        $this->get(route('login'))->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_la_policy_dei_permessi_nega_fotocamera_e_microfono(): void
    {
        $header = $this->get(route('login'))->headers->get('Permissions-Policy');

        $this->assertStringContainsString('camera=()', (string) $header);
        $this->assertStringContainsString('microphone=()', (string) $header);
        $this->assertStringContainsString('geolocation=()', (string) $header);
    }

    // ------------------------------------------------------------------
    // HSTS
    // ------------------------------------------------------------------

    /**
     * HSTS non si manda su HTTP.
     *
     * Il browser lo ignorerebbe, ma mandarlo comunque sarebbe un modo di non
     * accorgersi che il sito sta rispondendo in chiaro.
     */
    public function test_hsts_non_si_manda_in_chiaro(): void
    {
        $this->get(route('login'))->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_si_manda_su_https(): void
    {
        $header = $this->get('https://localhost/login')
            ->headers->get('Strict-Transport-Security');

        $this->assertStringContainsString('max-age=31536000', (string) $header);
        $this->assertStringContainsString('includeSubDomains', (string) $header);
    }

    /**
     * `preload` è spento per default.
     *
     * Mette il dominio in un elenco compilato dentro i browser, e togliersi
     * da quell'elenco richiede mesi: non si attiva per distrazione.
     */
    public function test_il_preload_di_hsts_e_spento_per_default(): void
    {
        $header = $this->get('https://localhost/login')
            ->headers->get('Strict-Transport-Security');

        $this->assertStringNotContainsString('preload', (string) $header);
    }

    // ------------------------------------------------------------------
    // CSP
    // ------------------------------------------------------------------

    /**
     * Spenta per default.
     *
     * In sviluppo il server Vite serve moduli inline e apre un WebSocket: una
     * policy stretta renderebbe la pagina bianca.
     */
    public function test_la_csp_e_spenta_per_default(): void
    {
        $this->get(route('login'))
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    /**
     * Accesa, parte in sola segnalazione.
     *
     * Saltare questo passo significa scoprire in produzione quale risorsa
     * mancava, con la pagina bianca davanti a un cliente.
     */
    public function test_accesa_la_csp_parte_in_sola_segnalazione(): void
    {
        config(['security.csp.enabled' => true]);

        $this->get(route('login'))
            ->assertHeader('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_la_csp_diventa_vincolante_solo_quando_lo_si_chiede(): void
    {
        config([
            'security.csp.enabled' => true,
            'security.csp.report_only' => false,
        ]);

        $this->get(route('login'))
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    /**
     * La policy contiene le direttive che contano.
     */
    public function test_la_policy_chiude_quello_che_deve_chiudere(): void
    {
        config(['security.csp.enabled' => true]);

        $policy = (string) $this->get(route('login'))
            ->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString("default-src 'self'", $policy);
        // Niente plugin.
        $this->assertStringContainsString("object-src 'none'", $policy);
        // Nessun <base> dirottabile.
        $this->assertStringContainsString("base-uri 'self'", $policy);
        // Un form che esce dal sito è un furto di credenziali.
        $this->assertStringContainsString("form-action 'self'", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }

    /**
     * `script-src` usa un nonce, non `unsafe-inline`.
     *
     * `unsafe-inline` annullerebbe quasi tutto il valore della CSP: serve un
     * nonce perché `@routes` di Ziggy emette uno script inline.
     */
    public function test_gli_script_usano_un_nonce_e_non_unsafe_inline(): void
    {
        config(['security.csp.enabled' => true]);

        $policy = (string) $this->get(route('login'))
            ->headers->get('Content-Security-Policy-Report-Only');

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9]+'/", $policy);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $policy);
    }

    /**
     * Il nonce nella policy è quello nella pagina.
     *
     * Se i due non coincidessero, con la CSP vincolante lo script di Ziggy
     * verrebbe bloccato e il frontend non saprebbe generare nessun URL: ogni
     * link della piattaforma smetterebbe di funzionare.
     */
    public function test_il_nonce_della_policy_e_quello_della_pagina(): void
    {
        config(['security.csp.enabled' => true]);

        $response = $this->get(route('login'));

        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');

        preg_match("/'nonce-([A-Za-z0-9]+)'/", $policy, $matches);

        $this->assertNotEmpty($matches, 'La policy deve contenere un nonce.');

        $response->assertSee('nonce="'.$matches[1].'"', false);
    }

    /**
     * Un nonce per richiesta.
     *
     * Un nonce riusato fra due richieste non è un nonce: basta leggerlo una
     * volta per poter iniettare uno script in tutte le pagine successive.
     */
    public function test_il_nonce_cambia_a_ogni_richiesta(): void
    {
        config(['security.csp.enabled' => true]);

        $estrai = function (): string {
            $policy = (string) $this->get(route('login'))
                ->headers->get('Content-Security-Policy-Report-Only');

            preg_match("/'nonce-([A-Za-z0-9]+)'/", $policy, $matches);

            return $matches[1] ?? '';
        };

        $primo = $estrai();
        $secondo = $estrai();

        $this->assertNotSame('', $primo);
        $this->assertNotSame($primo, $secondo);
    }

    /**
     * Le origini esterne arrivano dalla configurazione, non dal codice.
     */
    public function test_le_origini_esterne_sono_configurabili(): void
    {
        config([
            'security.csp.enabled' => true,
            'security.csp.style_src_extra' => 'https://cdn.example.test',
            'security.csp.font_src_extra' => '',
        ]);

        $policy = (string) $this->get(route('login'))
            ->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString('https://cdn.example.test', $policy);
        $this->assertStringContainsString("font-src 'self' data:", $policy);
    }

    public function test_il_nonce_e_vuoto_quando_il_middleware_non_e_passato(): void
    {
        // Una vista renderizzata a mano, fuori da una richiesta HTTP, non
        // deve rompersi perché manca un nonce.
        $this->assertIsString(SecurityHeaders::nonce());
    }

    // ------------------------------------------------------------------
    // Pagine di errore
    // ------------------------------------------------------------------

    /**
     * Le pagine di errore non rivelano dettagli tecnici.
     *
     * Niente stack trace, niente nome di classe, niente percorso di file: un
     * messaggio che rivela la struttura interna aiuta chi cerca una via
     * d'ingresso e non aiuta chi sta lavorando.
     */
    public function test_la_pagina_404_non_rivela_dettagli_tecnici(): void
    {
        $response = $this->get('/pagina-che-non-esiste-davvero');

        $response->assertNotFound();
        $response->assertSee('Questa pagina non esiste');

        $html = $response->getContent();

        $this->assertStringNotContainsString('Illuminate\\', (string) $html);
        $this->assertStringNotContainsString('vendor/laravel', (string) $html);
        $this->assertStringNotContainsString('C:\\', (string) $html);
    }

    public function test_la_pagina_403_esiste_e_non_dice_cosa_ci_sarebbe_dietro(): void
    {
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        $response = $this->actingAs($viewer)->get(route('users.index'));

        $response->assertForbidden();
        $response->assertSee('Questa pagina non è per te', false);

        // Non si nomina la risorsa: confermare che esiste è già
        // un'informazione.
        $this->assertStringNotContainsString('users', strtolower(
            (string) preg_replace('/<(script|style)[\s\S]*?<\/\1>|href="[^"]*"|action="[^"]*"/', '', (string) $response->getContent())
        ));
    }

    /**
     * Le pagine di errore si rendono senza il manifest degli asset.
     *
     * Devono funzionare anche quando il server applicativo è in difficoltà o
     * il build non c'è: per questo sono HTML e CSS inline, senza Inertia.
     */
    public function test_le_pagine_di_errore_non_dipendono_dagli_asset(): void
    {
        foreach (['403', '404', '419', '429', '500', '503'] as $codice) {
            $html = view('errors.'.$codice)->render();

            $this->assertStringNotContainsString('/build/', $html);
            $this->assertStringNotContainsString('@vite', $html);
            $this->assertStringNotContainsString('data-page', $html);
            $this->assertStringContainsString('<!DOCTYPE html>', $html);
        }
    }

    /**
     * Ogni pagina di errore dice all'utente cosa fare.
     */
    public function test_ogni_pagina_di_errore_ha_un_titolo_e_una_via_d_uscita(): void
    {
        foreach (['403', '404', '419', '429', '500', '503'] as $codice) {
            $html = view('errors.'.$codice)->render();

            $this->assertStringContainsString('Torna all\'inizio', $html);
            $this->assertMatchesRegularExpression('/<h1>[^<]{10,}<\/h1>/', $html);
        }
    }
}
