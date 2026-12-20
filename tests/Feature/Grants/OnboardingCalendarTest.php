<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\User;
use App\Services\Calendar\GoogleCalendarService;
use App\Services\Grants\OnboardingService;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * L'appuntamento di onboarding sul calendario.
 *
 * Con Google non si parla, ma **il livello HTTP si verifica davvero**: il
 * client di Google usa Guzzle direttamente, quindi `Http::fake()` di Laravel
 * non lo intercetta e ci vuole un handler di Guzzle. Fermarsi a «il metodo è
 * stato chiamato» non controllerebbe ciò che conta — titolo, durata e link
 * dell'evento che poi qualcuno legge sul telefono.
 *
 * Le tre proprietà difese qui:
 *
 * 1. **l'evento si crea alla conferma, non alla proposta.** Una proposta del
 *    cliente che finisce sul calendario farebbe comparire impegni che nessuno
 *    ha accettato;
 * 2. **un errore del calendario non perde l'appuntamento.** Il dato vero è a
 *    database; far fallire la conferma perché Google non risponde
 *    significherebbe perdere la cosa che conta per la cosa che aiuta;
 * 3. **riconfermare aggiorna, non duplica.** Due eventi per lo stesso
 *    appuntamento vogliono dire che qualcuno si presenta all'ora sbagliata.
 */
class OnboardingCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const CALENDAR_ID = 'c_6395605d681d4c992823b087b7875de2082ef8a3a60e0c10cecb639f9d4e6350@group.calendar.google.com';

    private User $admin;

    private Client $client;

    private string $credenziali;

    /** @var array<int, array<string, mixed>> */
    private array $richieste = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // «Adesso» congelato a un istante prima delle date d'appuntamento usate
        // qui: così il rifiuto di una data passata in proposeAppointment non
        // dipende dall'orologio reale e i test non scadono col passare del tempo.
        Carbon::setTestNow('2026-11-01 09:00:00');

        $this->credenziali = storage_path('framework/testing/calendar-finto.json');

        if (! is_dir(dirname($this->credenziali))) {
            mkdir(dirname($this->credenziali), 0777, true);
        }

        /*
         * Un file di credenziali che esiste, senza chiave valida.
         *
         * Il service verifica che il file ci sia; la firma del JWT non entra
         * in questi test perche' il client di Google viene sostituito con uno
         * che ha gia' il token. Generare una chiave RSA vera dipenderebbe
         * dalla configurazione di OpenSSL della macchina, e un test che passa
         * o fallisce secondo la macchina non prova niente.
         */
        file_put_contents($this->credenziali, (string) json_encode([
            'type' => 'service_account',
            'project_id' => 'progetto-di-prova',
            'client_email' => 'prova@progetto.iam.gserviceaccount.com',
        ]));

        config([
            'services.google_calendar.calendar_id' => self::CALENDAR_ID,
            'services.google_calendar.credentials' => $this->credenziali,
            'services.google_calendar.appointment_minutes' => 60,
        ]);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi S.r.l.',
            'company_size' => 'micro',
            'contact_name' => 'Mario Rossi',
            'contact_phone' => '099 1234567',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if (file_exists($this->credenziali)) {
            unlink($this->credenziali);
        }

        parent::tearDown();
    }

    /**
     * Il service con un client Google finto, registrato nel container.
     *
     * Il token è **preimpostato**: così il client non firma nessun JWT e le
     * richieste arrivano al MockHandler, dove si possono leggere metodo,
     * URL e corpo. `OnboardingService` risolve il calendario dal container,
     * quindi registrarlo qui è il modo di far passare il finto anche alla
     * conferma dell'appuntamento.
     *
     * @param  array<int, GuzzleResponse>  $risposte
     */
    private function fakeCalendar(array $risposte): GoogleCalendarService
    {
        $stack = HandlerStack::create(new MockHandler($risposte));

        $this->richieste = [];
        $stack->push(Middleware::history($this->richieste));

        $google = new GoogleClient;
        $google->setHttpClient(new GuzzleClient([
            'handler' => $stack,
            'http_errors' => false,
        ]));
        $google->setAccessToken([
            'access_token' => 'token-di-prova',
            'expires_in' => 3600,
            'created' => time(),
        ]);

        $service = (new GoogleCalendarService)->usingGoogleClient($google);

        $this->app->instance(GoogleCalendarService::class, $service);

        return $service;
    }

    /**
     * @param  array<string, mixed>  $corpo
     */
    private function risposta(array $corpo, int $stato = 200): GuzzleResponse
    {
        return new GuzzleResponse(
            $stato,
            ['Content-Type' => 'application/json'],
            (string) json_encode($corpo)
        );
    }

    private function onboarding(): OnboardingService
    {
        return app(OnboardingService::class);
    }

    /**
     * Le richieste andate al calendario (non quelle del token).
     *
     * @return array<int, RequestInterface>
     */
    private function calendarRequests(): array
    {
        $richieste = [];

        foreach ($this->richieste as $voce) {
            $richiesta = $voce['request'];

            if (str_contains((string) $richiesta->getUri(), '/calendar/v3/')) {
                $richieste[] = $richiesta;
            }
        }

        return $richieste;
    }

    /**
     * Il corpo delle richieste, con le barre non sfuggite.
     *
     * Google serializza i link con le barre sfuggite: cercare «/clients/1» in
     * quella forma non lo troverebbe, e il test fallirebbe per la
     * serializzazione invece che per il contenuto.
     */
    private function sentToCalendar(): string
    {
        $corpi = [];

        foreach ($this->calendarRequests() as $richiesta) {
            $decodificato = json_decode((string) $richiesta->getBody(), true);

            $corpi[] = is_array($decodificato)
                ? (string) json_encode($decodificato, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : (string) $richiesta->getBody();
        }

        return implode("\n", $corpi);
    }

    // ------------------------------------------------------------------
    // L'id del calendario
    // ------------------------------------------------------------------

    /**
     * L'id si estrae anche dall'URL del feed iCal.
     *
     * È quello che si ha sotto mano copiandolo da Google: pretendere l'id
     * ritagliato a mano produrrebbe soltanto configurazioni sbagliate. E il
     * feed `.../public/basic.ics` è in **sola lettura**: da lì non si creano
     * eventi, serve l'API.
     */
    public function test_l_id_si_estrae_dall_url_del_feed(): void
    {
        config([
            'services.google_calendar.calendar_id' => 'https://calendar.google.com/calendar/ical/'
                .'c_6395605d681d4c992823b087b7875de2082ef8a3a60e0c10cecb639f9d4e6350%40group.calendar.google.com'
                .'/public/basic.ics',
        ]);

        $this->assertSame(self::CALENDAR_ID, app(GoogleCalendarService::class)->calendarId());
    }

    public function test_l_id_diretto_resta_tale(): void
    {
        $this->assertSame(self::CALENDAR_ID, app(GoogleCalendarService::class)->calendarId());
    }

    public function test_senza_id_non_e_configurato(): void
    {
        config(['services.google_calendar.calendar_id' => null]);

        $this->assertFalse(app(GoogleCalendarService::class)->isConfigured());
    }

    /**
     * Un percorso di credenziali sbagliato non è «configurato».
     *
     * Verificare solo che la variabile sia piena produrrebbe un errore solo
     * alla prima conferma reale di un appuntamento.
     */
    public function test_credenziali_inesistenti_non_sono_configurate(): void
    {
        config([
            'services.google_calendar.credentials' => 'niente/di/reale.json',
            'services.google_drive.service_account_credentials' => null,
        ]);

        $this->assertFalse(app(GoogleCalendarService::class)->isConfigured());
    }

    // ------------------------------------------------------------------
    // Quando si crea l'evento
    // ------------------------------------------------------------------

    /**
     * La proposta del cliente NON crea un evento.
     *
     * Farebbe comparire sul calendario impegni che nessuno ha accettato.
     */
    public function test_la_proposta_non_crea_un_evento(): void
    {
        $this->fakeCalendar([$this->risposta(['id' => 'evento-creato'])]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $this->onboarding()->proposeAppointment(
            $onboarding,
            Carbon::parse('2026-12-01 10:00'),
            'Preferirei la mattina'
        );

        $this->assertNull($onboarding->refresh()->google_calendar_event_id);
        $this->assertSame([], $this->calendarRequests());
    }

    public function test_la_conferma_crea_l_evento(): void
    {
        $this->fakeCalendar([$this->risposta(['id' => 'evento-creato'])]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $this->onboarding()->confirmAppointment(
            $onboarding,
            $this->admin,
            Carbon::parse('2026-12-01 10:00')
        );

        $this->assertSame('evento-creato', $onboarding->refresh()->google_calendar_event_id);
        $this->assertCount(1, $this->calendarRequests());
        $this->assertSame('POST', $this->calendarRequests()[0]->getMethod());
    }

    /**
     * Il titolo porta la ragione sociale e la descrizione il link a FIANCA.
     *
     * Il titolo è quello che si vede nell'elenco della giornata senza aprire
     * l'evento; il link serve perché il calendario non è il posto dove tenere
     * i dettagli, è il posto da cui raggiungerli.
     */
    public function test_l_evento_porta_azienda_referente_e_link(): void
    {
        $this->fakeCalendar([$this->risposta(['id' => 'evento-creato'])]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $this->onboarding()->proposeAppointment(
            $onboarding,
            Carbon::parse('2026-12-01 10:00'),
            'Preferirei la mattina'
        );

        $this->onboarding()->confirmAppointment($onboarding->refresh(), $this->admin);

        $corpo = $this->sentToCalendar();

        $this->assertStringContainsString('Onboarding', $corpo);
        $this->assertStringContainsString('Rossi S.r.l.', $corpo);
        $this->assertStringContainsString('Mario Rossi', $corpo);
        $this->assertStringContainsString('099 1234567', $corpo);
        $this->assertStringContainsString('Preferirei la mattina', $corpo);
        $this->assertStringContainsString('/clients/'.$this->client->id, $corpo);
    }

    /**
     * L'evento dura quanto dice la configurazione.
     *
     * Una durata inventata nel codice occuperebbe il calendario in modo
     * sbagliato per chiunque lavori con incontri di durata diversa dalla
     * nostra.
     */
    public function test_la_durata_viene_dalla_configurazione(): void
    {
        config(['services.google_calendar.appointment_minutes' => 90]);

        $this->fakeCalendar([$this->risposta(['id' => 'evento-creato'])]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $this->onboarding()->confirmAppointment(
            $onboarding,
            $this->admin,
            Carbon::parse('2026-12-01 10:00')
        );

        $corpo = $this->sentToCalendar();

        $this->assertStringContainsString('10:00:00', $corpo);
        $this->assertStringContainsString('11:30:00', $corpo);
    }

    /**
     * Riconfermare aggiorna l'evento esistente, non ne crea un secondo.
     *
     * Due eventi per lo stesso appuntamento significano che qualcuno si
     * presenta all'ora sbagliata.
     */
    public function test_riconfermare_aggiorna_l_evento_esistente(): void
    {
        $this->fakeCalendar([
            $this->risposta(['id' => 'evento-creato']),
            $this->risposta(['id' => 'evento-creato']),
        ]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $this->onboarding()->confirmAppointment(
            $onboarding,
            $this->admin,
            Carbon::parse('2026-12-01 10:00')
        );

        $this->onboarding()->confirmAppointment(
            $onboarding->refresh(),
            $this->admin,
            Carbon::parse('2026-12-02 15:00')
        );

        $richieste = $this->calendarRequests();

        $this->assertCount(2, $richieste);
        $this->assertSame('POST', $richieste[0]->getMethod());

        // La seconda è un aggiornamento dell'evento esistente.
        $this->assertSame('PUT', $richieste[1]->getMethod());
        $this->assertStringContainsString('evento-creato', (string) $richieste[1]->getUri());

        $this->assertSame('evento-creato', $onboarding->refresh()->google_calendar_event_id);
    }

    /*
     * Non c'è un test sull'header `Authorization`.
     *
     * L'header lo aggiunge l'SDK di Google con un proprio middleware, e qui il
     * token glielo passa il test: l'asserzione proverebbe che la libreria
     * funziona, non che il nostro codice sia corretto. I test che contano
     * sono quelli sul contenuto dell'evento e su quando viene creato.
     */

    // ------------------------------------------------------------------
    // Gli errori
    // ------------------------------------------------------------------

    /**
     * Un errore del calendario non perde l'appuntamento.
     *
     * È la proprietà che conta: il dato vero è a database.
     */
    public function test_un_errore_del_calendario_non_perde_l_appuntamento(): void
    {
        $this->fakeCalendar([$this->risposta(['error' => ['code' => 404]], 404)]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $confermato = $this->onboarding()->confirmAppointment(
            $onboarding,
            $this->admin,
            Carbon::parse('2026-12-01 10:00')
        );

        // L'appuntamento c'è.
        $this->assertSame('2026-12-01 10:00:00', $confermato->appointment_at->toDateTimeString());
        // L'evento no, e non si è inventato un id.
        $this->assertNull($confermato->google_calendar_event_id);
    }

    /**
     * Senza calendario configurato la conferma funziona comunque.
     *
     * È lo stato in cui la piattaforma si trova prima che qualcuno condivida
     * il calendario con il service account: l'onboarding non deve dipenderne.
     */
    public function test_senza_calendario_la_conferma_funziona(): void
    {
        config(['services.google_calendar.calendar_id' => null]);

        $onboarding = $this->onboarding()->start($this->client, $this->admin);

        $confermato = $this->onboarding()->confirmAppointment(
            $onboarding,
            $this->admin,
            Carbon::parse('2026-12-01 10:00')
        );

        $this->assertNotNull($confermato->appointment_at);
        $this->assertNull($confermato->google_calendar_event_id);
    }

    /**
     * Il messaggio del 404 spiega la condivisione.
     *
     * «Calendario non trovato» con l'id giusto è l'errore che sembra un bug e
     * non lo è: manca la condivisione col service account. Un messaggio che
     * ripete «404» farebbe cercare nel posto sbagliato.
     */
    public function test_il_messaggio_del_404_spiega_la_condivisione(): void
    {
        $service = $this->fakeCalendar([$this->risposta(['error' => ['code' => 404]], 404)]);

        $esito = $service->testConnection();

        $this->assertFalse($esito['ok']);
        $this->assertStringContainsString('Condividi con persone specifiche', $esito['message']);
    }

    public function test_il_messaggio_del_403_parla_di_permessi(): void
    {
        $service = $this->fakeCalendar([$this->risposta(['error' => ['code' => 403]], 403)]);

        $esito = $service->testConnection();

        $this->assertFalse($esito['ok']);
        $this->assertStringContainsString('Apportare modifiche', $esito['message']);
    }

    /**
     * «API non abilitata» non manda a ricontrollare la condivisione.
     *
     * Google risponde 403 anche quando il servizio è spento nel progetto, ma
     * l'intervento è nella console e non in Calendar. Confusi, si ricontrolla
     * all'infinito una condivisione che è già giusta — ed è esattamente quello
     * che è successo con Drive il 19/11/2026.
     */
    public function test_il_messaggio_dell_api_spenta_manda_alla_console(): void
    {
        $service = $this->fakeCalendar([$this->risposta([
            'error' => [
                'code' => 403,
                'message' => 'Google Calendar API has not been used in project 1029501407831 '
                    .'before or it is disabled.',
                'status' => 'PERMISSION_DENIED',
            ],
        ], 403)]);

        $esito = $service->testConnection();

        $this->assertFalse($esito['ok']);
        $this->assertStringContainsString('non è abilitata', $esito['message']);
        $this->assertStringContainsString('console', $esito['message']);
        $this->assertStringNotContainsString('Condividi con persone specifiche', $esito['message']);
    }

    /**
     * La prova riuscita ha davvero scritto.
     *
     * Tre richieste, in quest'ordine: elenco eventi (raggiungibilita' e
     * scope), inserimento, eliminazione. Il test le conta perche' il punto
     * della prova e' proprio quello: un «raggiungibile» ottenuto leggendo non
     * dice niente su un servizio che esiste per scrivere.
     */
    public function test_la_prova_riuscita_ha_scritto_e_ripulito(): void
    {
        $service = $this->fakeCalendar([
            $this->risposta(['items' => []]),
            $this->risposta(['id' => 'evento-di-prova']),
            $this->risposta([], 204),
        ]);

        $esito = $service->testConnection();

        $this->assertTrue($esito['ok']);
        $this->assertStringContainsString('scrivibile', $esito['message']);

        $metodi = array_map(
            fn (array $voce): string => $voce['request']->getMethod(),
            $this->richieste
        );

        $this->assertSame(['GET', 'POST', 'DELETE'], $metodi);
    }

    /**
     * La prova non si interroga `calendars.get`.
     *
     * Quell'endpoint sta fuori dallo scope concesso (`calendar.events`):
     * rispondeva 403 anche con il calendario condiviso a dovere, e il
     * messaggio mandava a cambiare un'impostazione che era giusta. Il test
     * guarda l'URL perche' e' l'unico modo di impedire che ci si torni.
     */
    public function test_la_prova_non_interroga_l_endpoint_fuori_scope(): void
    {
        $service = $this->fakeCalendar([
            $this->risposta(['items' => []]),
            $this->risposta(['id' => 'evento-di-prova']),
            $this->risposta([], 204),
        ]);

        $service->testConnection();

        $primo = (string) $this->richieste[0]['request']->getUri();

        $this->assertStringContainsString('/events', $primo);
    }

    /**
     * Letto ma non scrivibile: lo dice, e non dice «raggiungibile».
     *
     * E' il caso di un calendario condiviso con «Visualizzare tutti i
     * dettagli»: si legge benissimo, e l'appuntamento non si creerebbe mai.
     */
    public function test_un_calendario_in_sola_lettura_non_passa_la_prova(): void
    {
        $service = $this->fakeCalendar([
            $this->risposta(['items' => []]),
            $this->risposta(['error' => ['code' => 403]], 403),
        ]);

        $esito = $service->testConnection();

        $this->assertFalse($esito['ok']);
        $this->assertStringContainsString('non si scrive', $esito['message']);
        $this->assertStringContainsString('Apportare modifiche', $esito['message']);
    }

    /**
     * Se l'evento di prova non si elimina, non resta un residuo silenzioso.
     */
    public function test_un_residuo_della_prova_viene_annunciato(): void
    {
        $service = $this->fakeCalendar([
            $this->risposta(['items' => []]),
            $this->risposta(['id' => 'evento-rimasto']),
            $this->risposta(['error' => ['code' => 500]], 500),
        ]);

        $esito = $service->testConnection();

        $this->assertTrue($esito['ok']);
        $this->assertStringContainsString('evento-rimasto', $esito['message']);
        $this->assertStringContainsString('a mano', $esito['message']);
    }
}
