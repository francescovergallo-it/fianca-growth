<?php

namespace Tests\Feature\Security;

use App\Enums\AuditAction;
use App\Models\AiInteraction;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Ai\RedactionProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Il gateway è l'unico punto di uscita verso i provider AI.
 *
 * I test più importanti sono quelli che verificano che i dati personali non
 * escano dal server e che un documento intero non parta senza consenso.
 */
class AiGatewayTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Project $project;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'services.gemini.api_key' => 'chiave-di-prova',
            'services.gemini.model' => 'gemini-2.5-flash',
            'fianca.ai.provider' => 'gemini_api',
            'fianca.ai.rate_limit_per_minute' => 20,
        ]);

        RateLimiter::clear('ai:sistema');

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda AI',
            'company_size' => 'micro',
        ]);

        $this->project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa AI',
        ]);

        $this->editor = User::factory()->editor()->create();
        $this->editor->assignedClients()->attach($this->client->id);

        // Dal 20/12/2026 senza autorizzazione dell'azienda non parte niente:
        // qui c'è, e i test che provano il rifiuto la tolgono.
        $this->client->grantAiConsent($this->editor);

        RateLimiter::clear('ai:'.$this->editor->id);
    }

    private function fakeGemini(string $text = 'risposta del modello'): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => $text]]]],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 120,
                    'candidatesTokenCount' => 45,
                ],
            ]),
        ]);
    }

    public function test_il_prompt_esce_mascherato(): void
    {
        $this->fakeGemini();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Il referente è RSSMRA80A01H501U, email mario.rossi@example.com.',
            project: $this->project,
            actor: $this->editor,
        ));

        Http::assertSent(function ($request): bool {
            $body = json_encode($request->data(), JSON_THROW_ON_ERROR);

            // Quello che esce dal server non contiene i dati personali.
            $this->assertStringNotContainsString('RSSMRA80A01H501U', $body);
            $this->assertStringNotContainsString('mario.rossi@example.com', $body);
            $this->assertStringContainsString('[CF_1]', $body);
            $this->assertStringContainsString('[EMAIL_1]', $body);

            return true;
        });
    }

    public function test_registra_solo_il_prompt_mascherato(): void
    {
        $this->fakeGemini();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Codice fiscale RSSMRA80A01H501U.',
            project: $this->project,
            actor: $this->editor,
        ));

        $interaction = AiInteraction::withoutTenancy()->firstOrFail();

        $this->assertStringNotContainsString('RSSMRA80A01H501U', $interaction->prompt_sent);
        $this->assertStringContainsString('[CF_1]', $interaction->prompt_sent);
        $this->assertTrue($interaction->was_redacted);
        $this->assertSame(1, $interaction->redaction_summary['CF']);
        $this->assertSame('prova', $interaction->purpose);
        $this->assertSame('gemini_api', $interaction->provider);
        $this->assertSame('ok', $interaction->status);
        $this->assertSame($this->editor->id, $interaction->user_id);
        $this->assertSame($this->client->id, $interaction->client_id);
        $this->assertSame(120, $interaction->tokens_input);
        $this->assertSame(45, $interaction->tokens_output);
    }

    public function test_la_risposta_torna_con_i_valori_reali(): void
    {
        // Il modello cita il segnaposto: il gateway lo riporta al valore vero.
        $this->fakeGemini('Il titolare è [CF_1] e si scrive a [EMAIL_1].');

        $response = app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Titolare RSSMRA80A01H501U, email mario.rossi@example.com.',
            project: $this->project,
            actor: $this->editor,
        ));

        $this->assertStringContainsString('RSSMRA80A01H501U', $response->text);
        $this->assertStringContainsString('mario.rossi@example.com', $response->text);
        $this->assertStringNotContainsString('[CF_1]', $response->text);
    }

    public function test_un_documento_senza_consenso_non_parte(): void
    {
        $this->fakeGemini();
        $this->client->revokeAiConsent($this->editor);

        $this->expectException(AiGatewayException::class);

        try {
            app(AiGateway::class)->generate(new AiRequest(
                purpose: 'estrazione_visura',
                prompt: 'Estrai i dati.',
                documents: [['mime_type' => 'application/pdf', 'content' => 'contenuto-pdf']],
                project: $this->project,
                actor: $this->editor,
            ));
        } finally {
            // Nessuna chiamata deve essere partita.
            Http::assertNothingSent();
        }
    }

    public function test_senza_autorizzazione_non_parte_nemmeno_un_testo(): void
    {
        $this->fakeGemini();
        $this->client->revokeAiConsent($this->editor);

        try {
            app(AiGateway::class)->generate(new AiRequest(
                purpose: 'pianificazione_contratto',
                prompt: 'Riassumi il contratto.',
                project: $this->project->fresh(),
                actor: $this->editor,
            ));
            $this->fail('Atteso il rifiuto per consenso mancante.');
        } catch (AiGatewayException $exception) {
            $this->assertSame('consent_missing', $exception->reason());
        }

        Http::assertNothingSent();
    }

    public function test_una_richiesta_senza_azienda_non_chiede_autorizzazioni(): void
    {
        $this->fakeGemini('scheda');

        $risposta = app(AiGateway::class)->generate(new AiRequest(
            purpose: 'radar_scheda_bando',
            prompt: 'Riassumi il bando.',
            actor: $this->editor,
        ));

        $this->assertSame('scheda', $risposta->text);
    }

    public function test_un_documento_con_consenso_parte(): void
    {
        $this->fakeGemini();
        $this->client->grantAiConsent($this->editor);

        $response = app(AiGateway::class)->generate(new AiRequest(
            purpose: 'estrazione_visura',
            prompt: 'Estrai i dati.',
            documents: [['mime_type' => 'application/pdf', 'content' => 'contenuto-pdf']],
            project: $this->project->fresh(),
            actor: $this->editor,
        ));

        $this->assertSame('risposta del modello', $response->text);

        $interaction = AiInteraction::withoutTenancy()->firstOrFail();
        $this->assertSame(1, $interaction->redaction_summary['documenti_allegati']);
    }

    public function test_il_contenuto_del_documento_non_viene_salvato(): void
    {
        $this->fakeGemini();
        $this->client->grantAiConsent($this->editor);

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'estrazione_visura',
            prompt: 'Estrai i dati.',
            documents: [['mime_type' => 'application/pdf', 'content' => 'CONTENUTO-RISERVATO-DEL-PDF']],
            project: $this->project->fresh(),
            actor: $this->editor,
        ));

        $interaction = AiInteraction::withoutTenancy()->firstOrFail();
        $serialized = json_encode($interaction->toArray(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('CONTENUTO-RISERVATO-DEL-PDF', $serialized);
    }

    public function test_il_ruolo_client_non_puo_lanciare_elaborazioni_ai(): void
    {
        $this->fakeGemini();
        $clientUser = User::factory()->clientUser($this->client->id)->create();

        $this->expectException(AiGatewayException::class);
        $this->expectExceptionMessage('ruolo client');

        try {
            app(AiGateway::class)->generate(new AiRequest(
                purpose: 'prova',
                prompt: 'Analizza.',
                project: $this->project,
                actor: $clientUser,
            ));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_senza_chiave_api_non_si_chiama_il_provider(): void
    {
        $this->fakeGemini();
        config(['services.gemini.api_key' => null]);

        $this->expectException(AiGatewayException::class);

        try {
            app(AiGateway::class)->generate(new AiRequest(
                purpose: 'prova',
                prompt: 'Analizza.',
                actor: $this->editor,
            ));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_il_provider_non_implementato_da_errore_chiaro(): void
    {
        config(['fianca.ai.provider' => 'vertex_ai']);

        $this->expectException(AiGatewayException::class);

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Analizza.',
            actor: $this->editor,
        ));
    }

    public function test_il_limite_di_frequenza_per_utente(): void
    {
        $this->fakeGemini();
        config(['fianca.ai.rate_limit_per_minute' => 3]);

        $gateway = app(AiGateway::class);

        for ($i = 0; $i < 3; $i++) {
            $gateway->generate(new AiRequest(
                purpose: 'prova',
                prompt: 'Richiesta '.$i,
                actor: $this->editor,
            ));
        }

        $this->expectException(AiGatewayException::class);

        $gateway->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Una di troppo',
            actor: $this->editor,
        ));
    }

    public function test_un_errore_del_provider_viene_registrato(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'quota'], 429),
        ]);

        try {
            app(AiGateway::class)->generate(new AiRequest(
                purpose: 'prova',
                prompt: 'Analizza.',
                project: $this->project,
                actor: $this->editor,
            ));
            $this->fail('Attesa un\'eccezione dal provider.');
        } catch (AiGatewayException $exception) {
            $this->assertSame('provider_error', $exception->reason());
        }

        $interaction = AiInteraction::withoutTenancy()->firstOrFail();

        $this->assertSame('errore', $interaction->status);
        $this->assertNotNull($interaction->error_message);
        $this->assertNull($interaction->response_received);
    }

    public function test_try_generate_non_solleva_eccezioni(): void
    {
        $this->fakeGemini();
        config(['services.gemini.api_key' => null]);

        $this->assertNull(app(AiGateway::class)->tryGenerate(new AiRequest(
            purpose: 'prova',
            prompt: 'Analizza.',
            actor: $this->editor,
        )));
    }

    public function test_la_richiesta_ai_viene_tracciata_nel_registro(): void
    {
        $this->fakeGemini();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova_audit',
            prompt: 'Email mario.rossi@example.com',
            project: $this->project,
            actor: $this->editor,
        ));

        $log = AuditLog::query()->where('action', AuditAction::AiRequestSent->value)->firstOrFail();

        $this->assertSame('prova_audit', $log->meta['purpose']);
        $this->assertSame(1, $log->meta['mascherati']);
        $this->assertSame($this->client->id, $log->client_id);

        // Nemmeno il registro contiene il dato personale.
        $this->assertStringNotContainsString(
            'mario.rossi@example.com',
            json_encode($log->toArray(), JSON_THROW_ON_ERROR)
        );
    }

    public function test_il_profilo_di_mascheratura_viene_rispettato(): void
    {
        $this->fakeGemini();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Il processo è di Mario Rossi.',
            project: $this->project,
            actor: $this->editor,
            redaction: RedactionProfile::withoutNames(['Mario Rossi']),
        ));

        Http::assertSent(function ($request): bool {
            $body = json_encode($request->data(), JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('Mario Rossi', $body);

            return true;
        });
    }

    public function test_anche_l_istruzione_di_sistema_viene_mascherata(): void
    {
        $this->fakeGemini();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Analizza i dati del referente.',
            project: $this->project,
            actor: $this->editor,
            systemPrompt: 'Il referente è mario.rossi@example.com, rispondi in italiano.',
        ));

        Http::assertSent(function ($request): bool {
            $body = json_encode($request->data(), JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('mario.rossi@example.com', $body);
            $this->assertStringContainsString('systemInstruction', $body);

            return true;
        });
    }

    public function test_nessun_service_chiama_il_provider_direttamente(): void
    {
        // Se qualcuno reintroduce una chiamata HTTP sparsa verso un provider
        // AI, salterebbe mascheratura, consenso, limite e registrazione.
        $consentiti = [
            'app/Services/Ai/Providers/GeminiProvider.php',
            // Verifica della chiave dall'Area Configurazioni: elenco modelli,
            // nessun contenuto generato.
            'app/Http/Controllers/SettingsController.php',
        ];

        $violazioni = [];

        foreach ($this->phpFilesIn(app_path()) as $file) {
            $relative = str_replace('\\', '/', mb_substr($file, mb_strlen(base_path()) + 1));

            if (in_array($relative, $consentiti, true)) {
                continue;
            }

            $source = (string) file_get_contents($file);

            if (str_contains($source, 'generativelanguage.googleapis.com')
                || str_contains($source, 'api.anthropic.com')) {
                $violazioni[] = $relative;
            }
        }

        $this->assertSame(
            [],
            $violazioni,
            "Questi file chiamano un provider AI senza passare da AiGateway:\n- "
            .implode("\n- ", $violazioni)
        );
    }

    /**
     * @return array<int, string>
     */
    private function phpFilesIn(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
