<?php

namespace Tests\Feature\Telegram;

use App\Enums\AssistantChannel;
use App\Models\AiInteraction;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Ai\Assistant\AssistantService;
use App\Services\Ai\Assistant\ChannelPolicy;
use App\Services\Grants\GrantApplicationService;
use App\Services\Telegram\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Cosa può uscire su Telegram.
 *
 * Decisione del committente: **solo percentuali, mai euro.** «Rendicontato il
 * 60%» è l'informazione utile in mobilità; il valore in euro è il dato che non
 * si vuole in una chat che passa per i server di un terzo e non è cifrata
 * end-to-end.
 *
 * La proprietà difesa qui è **dove** avviene la rimozione: sui dati, prima che
 * il modello li veda. Un filtro sul testo finale si aggira con una
 * formattazione diversa («sessantamila»), un valore mai ricevuto no. Il
 * controllo sull'uscita resta come seconda rete, per il caso in cui il modello
 * inventi un numero — che è un problema a sé.
 */
class TelegramAnswerPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Client $client;

    private GrantApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'services.gemini.api_key' => 'chiave-di-prova',
            'services.gemini.model' => 'gemini-2.5-flash',
            'fianca.ai.provider' => 'gemini_api',
            'fianca.ai.rate_limit_per_minute' => 60,

            'telegram.enabled' => true,
            'telegram.bot_token' => 'token-di-prova',
            'telegram.webhook_secret' => 'segreto-di-prova',
        ]);

        $this->staff = User::factory()->admin()->create(['must_change_password' => false]);

        // Il secondo fattore è il presupposto del canale: senza, il codice
        // non si genera nemmeno.
        $this->staff->forceFill([
            'two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->staff->refresh();

        RateLimiter::clear('ai:'.$this->staff->id);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda A',
            'company_size' => 'micro',
        ]);

        $program = GrantProgram::factory()->create(['name' => 'Bando macchinari']);

        $this->application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'code' => 'PRA-A',
            // Importi riconoscibili: se compaiono in ciò che parte verso il
            // modello, il test lo vede.
            'planned_investment_amount' => 123456,
        ], $this->staff)->refresh();

        $this->application->forceFill([
            'granted_aid_amount' => 98765,
            'requested_aid_amount' => 98765,
        ])->save();
    }

    private function policy(): ChannelPolicy
    {
        return app(ChannelPolicy::class);
    }

    /**
     * Il modello finto: prima il piano, poi la spiegazione.
     *
     * @param  array<int, array<string, mixed>>  $calls
     */
    private function fakeModel(array $calls, string $answer = 'Ecco la risposta.'): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiBody(
                    (string) json_encode(['chiamate' => $calls], JSON_UNESCAPED_UNICODE)
                ))
                ->push($this->geminiBody($answer)),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function geminiBody(string $text): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ];
    }

    /**
     * Tutto il testo mandato a Gemini.
     */
    private function sentToModel(): string
    {
        $corpi = [];

        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), 'generativelanguage')) {
                continue;
            }

            $corpi[] = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE);
        }

        return implode("\n", $corpi);
    }

    // ------------------------------------------------------------------
    // La rimozione avviene sui dati
    // ------------------------------------------------------------------

    /**
     * Gli importi NON arrivano al modello sul canale Telegram.
     *
     * È il test centrale di tutto il canale: se il modello non vede il valore,
     * non può scriverlo — qualunque formattazione gli si chieda.
     */
    public function test_gli_importi_non_arrivano_al_modello_su_telegram(): void
    {
        $this->fakeModel(
            [['strumento' => 'stato_pratiche', 'parametri' => []]],
            'La pratica PRA-A è in valutazione.'
        );

        app(AssistantService::class)->ask(
            $this->staff,
            'a che punto è la pratica?',
            null,
            AssistantChannel::Telegram
        );

        $inviato = $this->sentToModel();

        // La pratica c'è…
        $this->assertStringContainsString('PRA-A', $inviato);
        // …ma gli importi no.
        $this->assertStringNotContainsString('123456', $inviato);
        $this->assertStringNotContainsString('98765', $inviato);
    }

    /**
     * Sul canale web gli importi arrivano, perché là escono.
     *
     * Il contrasto è il punto: la restrizione è una proprietà del canale, non
     * una mutilazione dell'assistente.
     */
    public function test_sul_canale_web_gli_importi_arrivano(): void
    {
        $this->fakeModel(
            [['strumento' => 'stato_pratiche', 'parametri' => []]],
            'La pratica PRA-A ha un contributo di 98.765 €.'
        );

        app(AssistantService::class)->ask($this->staff, 'a che punto è la pratica?');

        $this->assertStringContainsString('98765', $this->sentToModel());
    }

    /**
     * Le percentuali restano: sono il motivo per cui il canale è utile.
     */
    public function test_le_percentuali_restano(): void
    {
        $risultato = [
            'applications' => [[
                'code' => 'PRA-A',
                'granted_aid_amount' => 98765,
                'spend' => [
                    'planned' => 123456.0,
                    'confirmed' => 60000.0,
                    'spent' => 60000.0,
                    'remaining' => 63456.0,
                    'spent_percent' => 49,
                ],
            ]],
        ];

        $pulito = $this->policy()->scrub($risultato, AssistantChannel::Telegram);

        $spesa = $pulito['applications'][0]['spend'];

        $this->assertSame(49, $spesa['spent_percent']);

        foreach (['planned', 'confirmed', 'spent', 'remaining'] as $chiave) {
            $this->assertArrayNotHasKey($chiave, $spesa, 'È uscito un importo: '.$chiave);
        }

        $this->assertArrayNotHasKey('granted_aid_amount', $pulito['applications'][0]);
        // Il resto non si tocca: il codice della pratica serve a citarla.
        $this->assertSame('PRA-A', $pulito['applications'][0]['code']);
    }

    /**
     * Le ore non sono euro.
     *
     * `planned` dentro `spend` è denaro, `planned_hours` no: la pulizia guarda
     * il contenitore, non la parola. Senza questa distinzione il canale
     * perderebbe il previsto/effettivo delle ore, che è una delle domande per
     * cui esiste.
     */
    public function test_le_ore_non_vengono_rimosse(): void
    {
        $risultato = [
            'hours' => [
                'planned_hours' => 120.0,
                'actual_hours' => 97.5,
                'variance_percentage' => -19,
            ],
        ];

        $pulito = $this->policy()->scrub($risultato, AssistantChannel::Telegram);

        $this->assertSame(120.0, $pulito['hours']['planned_hours']);
        $this->assertSame(97.5, $pulito['hours']['actual_hours']);
    }

    /**
     * Sul canale web la pulizia non fa niente.
     */
    public function test_sul_canale_web_la_pulizia_non_fa_niente(): void
    {
        $risultato = ['spend' => ['spent' => 1000.0], 'granted_aid_amount' => 500];

        $this->assertSame(
            $risultato,
            $this->policy()->scrub($risultato, AssistantChannel::Web)
        );
    }

    /**
     * Spegnendo la restrizione da configurazione, gli importi tornano.
     *
     * È la decisione del committente, e sta in configurazione: se un giorno
     * cambia idea non serve toccare il codice.
     */
    public function test_la_restrizione_e_configurabile(): void
    {
        config(['telegram.answer.hide_amounts' => false]);

        $risultato = ['granted_aid_amount' => 500];

        $this->assertSame(
            $risultato,
            $this->policy()->scrub($risultato, AssistantChannel::Telegram)
        );
    }

    // ------------------------------------------------------------------
    // La seconda rete: l'uscita
    // ------------------------------------------------------------------

    /**
     * Un importo inventato dal modello non esce.
     *
     * Dopo la pulizia dei dati non dovrebbe succedere: se succede, il modello
     * l'ha inventato — e un numero inventato su una pratica è peggio di una
     * risposta mancante, perché chi lo legge lo prende per buono.
     */
    public function test_un_importo_inventato_dal_modello_non_esce(): void
    {
        $this->fakeModel(
            [['strumento' => 'stato_pratiche', 'parametri' => []]],
            'Il contributo concesso è di 98.765 € e la spesa è al 49%.'
        );

        $conversation = app(AssistantService::class)->ask(
            $this->staff,
            'quanto è il contributo?',
            null,
            AssistantChannel::Telegram
        );

        $risposta = (string) $conversation->messages()->latest('id')->value('content');

        $this->assertStringNotContainsString('98.765', $risposta);
        $this->assertStringContainsString('non escono', $risposta);
        $this->assertStringContainsString('FIANCA', $risposta);
    }

    /**
     * Il controllo in uscita cerca i segni della valuta, non «un numero
     * grande».
     *
     * Un id di pratica, un anno, un CAP e una percentuale sono numeri: un
     * controllo sulla dimensione bloccherebbe risposte legittime, e dopo due
     * volte nessuno si fiderebbe più del canale.
     */
    public function test_il_controllo_in_uscita_cerca_la_valuta_non_i_numeri(): void
    {
        $policy = $this->policy();

        foreach (['1.200 €', 'EUR 1200', '1200 euro', 'circa 50 Euro'] as $testo) {
            $this->assertTrue($policy->containsAmount($testo), 'Non rilevato: '.$testo);
        }

        foreach ([
            'La pratica 123456 è al 70%.',
            'Scade il 31/12/2026.',
            'Sede a 74100 Taranto.',
            '120 ore pianificate, 97 consuntivate.',
        ] as $testo) {
            $this->assertFalse($policy->containsAmount($testo), 'Falso positivo: '.$testo);
        }
    }

    /**
     * Una risposta lunga si accorcia su un capoverso intero.
     *
     * Telegram taglia oltre 4096 caratteri: tagliare a metà frase sembra un
     * guasto del sistema invece di un limite.
     */
    public function test_una_risposta_lunga_si_accorcia(): void
    {
        config(['telegram.answer.max_chars' => 600]);

        $lunga = implode("\n", array_fill(0, 40, 'Riga di esempio della risposta.'));

        $accorciata = $this->policy()->enforce($lunga, AssistantChannel::Telegram);

        $this->assertLessThan(mb_strlen($lunga), mb_strlen($accorciata));
        $this->assertStringContainsString('risposta accorciata', $accorciata);
        // Non spezzata a metà parola.
        $this->assertStringNotContainsString('Riga di esempio della rispo'."\n", $accorciata);
    }

    public function test_sul_web_la_risposta_non_si_accorcia(): void
    {
        $lunga = str_repeat('a', 10000);

        $this->assertSame($lunga, $this->policy()->enforce($lunga, AssistantChannel::Web));
    }

    // ------------------------------------------------------------------
    // Registro
    // ------------------------------------------------------------------

    /**
     * Il canale finisce nel registro delle interazioni AI.
     *
     * Se un giorno si deve ricostruire chi ha chiesto cosa, un canale
     * indistinguibile dal web sarebbe un buco nero.
     */
    public function test_il_canale_resta_nel_registro_delle_interazioni(): void
    {
        $this->fakeModel([['strumento' => 'stato_pratiche', 'parametri' => []]]);

        app(AssistantService::class)->ask(
            $this->staff,
            'cosa scade?',
            null,
            AssistantChannel::Telegram
        );

        $this->assertTrue(
            AiInteraction::query()->where('purpose', 'like', '%(Telegram)%')->exists()
        );
    }

    // ------------------------------------------------------------------
    // Il giro completo, dal webhook
    // ------------------------------------------------------------------

    /**
     * Una domanda dal bot riceve la risposta dell'assistente.
     *
     * Verifica il giro intero: webhook → identità → assistente → messaggio.
     */
    public function test_una_domanda_dal_bot_riceve_la_risposta(): void
    {
        $codice = app(TelegramLinkService::class)->startEnrolment($this->staff);
        app(TelegramLinkService::class)->confirm($codice, '555', '@francesco');

        $this->fakeModel(
            [['strumento' => 'stato_pratiche', 'parametri' => []]],
            'La pratica PRA-A è in valutazione preliminare.'
        );

        $this->postJson(
            route('telegram.webhook'),
            [
                'update_id' => 1,
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => 555],
                    'from' => ['id' => 555, 'username' => 'francesco'],
                    'text' => 'a che punto è la pratica?',
                ],
            ],
            ['X-Telegram-Bot-Api-Secret-Token' => 'segreto-di-prova']
        )->assertOk();

        $inviato = [];

        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                $inviato[] = (string) ($request->data()['text'] ?? '');
            }
        }

        $this->assertStringContainsString(
            'valutazione preliminare',
            implode("\n", $inviato)
        );

        // Il contatore della chat avanza: serve a vedere se il canale è usato.
        $this->assertSame(
            1,
            TelegramLink::query()->where('user_id', $this->staff->id)->firstOrFail()->messages_count
        );
    }

    /**
     * Il bot risponde solo sulle aziende che l'utente vede.
     *
     * Non è una difesa nuova: gli strumenti filtrano già su
     * `visibleClientIds()`, e `BaseTool` verifica in uscita che nessun
     * `client_id` estraneo sia finito nel risultato. Il test c'è perché quella
     * garanzia deve valere **anche** passando da un canale diverso, e questo è
     * il modo di accorgersene se un giorno smette.
     */
    public function test_il_bot_risponde_solo_sulle_aziende_visibili(): void
    {
        $altra = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'SENTINELLA-NON-VISIBILE',
            'company_size' => 'piccola',
        ]);

        $program = GrantProgram::query()->firstOrFail();

        app(GrantApplicationService::class)->create([
            'client_id' => $altra->id,
            'grant_program_id' => $program->id,
            'code' => 'PRA-NASCOSTA',
            'planned_investment_amount' => 1000,
        ], $this->staff);

        // Un editor senza assegnazioni: non vede nessuna azienda.
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        RateLimiter::clear('ai:'.$editor->id);

        $this->fakeModel([['strumento' => 'stato_pratiche', 'parametri' => []]]);

        app(AssistantService::class)->ask(
            $editor,
            'quali pratiche ci sono?',
            null,
            AssistantChannel::Telegram
        );

        $inviato = $this->sentToModel();

        $this->assertStringNotContainsString('SENTINELLA-NON-VISIBILE', $inviato);
        $this->assertStringNotContainsString('PRA-NASCOSTA', $inviato);
        $this->assertStringNotContainsString('PRA-A', $inviato);
    }
}
