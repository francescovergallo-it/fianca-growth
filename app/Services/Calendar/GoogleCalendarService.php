<?php

namespace App\Services\Calendar;

use App\Models\ClientOnboarding;
use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * L'appuntamento di onboarding sul calendario dello studio.
 *
 * Perché serve l'API e non il feed iCal
 * -------------------------------------
 * L'indirizzo `.../public/basic.ics` di un calendario Google è un **feed in
 * sola lettura**: serve a *leggere* gli eventi in un altro programma, non a
 * crearne. Per scrivere serve l'API Calendar con l'id del calendario, che
 * dentro quell'URL c'è:
 *
 *     .../ical/c_6395...e6350%40group.calendar.google.com/public/basic.ics
 *            └──────────────── id, con %40 al posto di @ ───────────────┘
 *
 * Il passaggio che non si può fare da codice
 * ------------------------------------------
 * Il service account va autorizzato **sul calendario**: in Google Calendar,
 * «Impostazioni e condivisione» → «Condividi con persone specifiche» → il suo
 * indirizzo con permesso «Apportare modifiche agli eventi». Senza, l'API
 * risponde «calendario non trovato» anche con l'id giusto — ed è l'errore che
 * sembra un bug e non lo è, quindi il messaggio lo dice.
 *
 * Gli errori non si propagano
 * ---------------------------
 * Un appuntamento confermato in FIANCA resta confermato anche se l'evento non
 * si crea: il dato vero è a database, il calendario è una comodità. Far
 * fallire la conferma perché Google non risponde significherebbe perdere la
 * cosa che conta per la cosa che aiuta.
 */
class GoogleCalendarService
{
    private ?Calendar $calendar = null;

    private ?GoogleClient $client = null;

    /**
     * Sostituisce il client di Google.
     *
     * Esiste per i test, e il perche' vale la pena scriverlo: il client di
     * Google usa Guzzle **direttamente**, quindi `Http::fake()` di Laravel non
     * lo intercetta. Senza questo innesto la verifica si fermerebbe a «il
     * metodo e' stato chiamato» e non controllerebbe cio' che conta — titolo,
     * durata, link, e se si crea o si aggiorna.
     *
     * Si sostituisce il client intero e non solo il trasporto perche' il
     * passaggio di autenticazione firma un JWT con la chiave privata del
     * service account: un test che volesse arrivare all'HTTP dovrebbe
     * generare una chiave RSA vera, e quella generazione dipende dalla
     * configurazione di OpenSSL della macchina. Un test che passa o fallisce
     * secondo la macchina non prova niente.
     */
    public function usingGoogleClient(GoogleClient $client): self
    {
        $this->client = $client;
        $this->calendar = null;

        return $this;
    }

    public function isConfigured(): bool
    {
        return $this->calendarId() !== null
            && $this->credentialsPath() !== null
            && class_exists(Calendar::class);
    }

    /**
     * L'id del calendario.
     *
     * Accetta anche l'URL del feed iCal: è quello che si ha sotto mano
     * copiandolo da Google, e pretendere l'id estratto a mano produrrebbe
     * soltanto configurazioni sbagliate.
     */
    public function calendarId(): ?string
    {
        $valore = config('services.google_calendar.calendar_id');

        if (! is_string($valore) || trim($valore) === '') {
            return null;
        }

        $valore = trim($valore);

        // Dall'URL del feed: la parte fra `/ical/` e `/public`.
        if (preg_match('#/ical/([^/]+)/#', $valore, $corrispondenze) === 1) {
            $valore = urldecode($corrispondenze[1]);
        }

        return $valore;
    }

    /**
     * Crea o aggiorna l'evento dell'appuntamento.
     *
     * Restituisce l'id dell'evento, o null se non si è potuto creare. **Non
     * solleva**: il chiamante è la conferma di un appuntamento, e non deve
     * fallire per il calendario.
     */
    public function upsertOnboardingEvent(ClientOnboarding $onboarding): ?string
    {
        if (! $this->isConfigured() || $onboarding->appointment_at === null) {
            return null;
        }

        try {
            $evento = $this->buildEvent($onboarding);
            $calendarId = (string) $this->calendarId();

            $esistente = $onboarding->google_calendar_event_id;

            $salvato = is_string($esistente) && $esistente !== ''
                ? $this->calendar()->events->update($calendarId, $esistente, $evento)
                : $this->calendar()->events->insert($calendarId, $evento);

            return (string) ($salvato->id ?? '') ?: null;
        } catch (Throwable $exception) {
            Log::warning('[Calendar] Evento non creato.', [
                'onboarding' => $onboarding->id,
                'motivo' => $this->readableError($exception),
            ]);

            return null;
        }
    }

    /**
     * Elimina l'evento, se c'è.
     *
     * Serve quando un appuntamento viene disdetto: lasciare l'evento sul
     * calendario significherebbe che qualcuno si presenta.
     */
    public function deleteEvent(string $eventId): bool
    {
        if (! $this->isConfigured() || $eventId === '') {
            return false;
        }

        try {
            $this->calendar()->events->delete((string) $this->calendarId(), $eventId);

            return true;
        } catch (Throwable $exception) {
            Log::warning('[Calendar] Evento non eliminato.', [
                'motivo' => $this->readableError($exception),
            ]);

            return false;
        }
    }

    /**
     * Prova la connessione e i permessi.
     *
     * Si interroga **`events`, non `calendars`**.
     *
     * `calendars.get` sta fuori dallo scope concesso al client
     * (`calendar.events`): Google risponde 403 anche con il calendario
     * condiviso a dovere, e il 403 dello scope sbagliato è indistinguibile da
     * quello della condivisione mancante. La prova diceva «al service account
     * serve Apportare modifiche agli eventi» su un calendario in cui quel
     * permesso c'era già — mandando a cambiare un'impostazione giusta.
     *
     * E si prova a **scrivere**, non solo a leggere: questo servizio esiste per
     * creare eventi, e un calendario condiviso in sola lettura si legge
     * benissimo. Un «raggiungibile» che non dice niente sulla scrittura è la
     * risposta che fa scoprire il problema al primo appuntamento vero.
     *
     * La prova di scrittura crea un evento di un minuto, due anni nel passato,
     * senza invitati, e lo elimina. Se l'eliminazione non riesce lo dice con
     * l'id: un residuo silenzioso sul calendario dello studio è peggio di un
     * residuo annunciato.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(): array
    {
        if ($this->calendarId() === null) {
            return ['ok' => false, 'message' => 'Nessun calendario configurato (GOOGLE_CALENDAR_ID).'];
        }

        if ($this->credentialsPath() === null) {
            return ['ok' => false, 'message' => 'Credenziali del service account non trovate.'];
        }

        $calendarId = (string) $this->calendarId();

        try {
            $this->calendar()->events->listEvents($calendarId, ['maxResults' => 1]);
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => $this->readableError($exception)];
        }

        return $this->probeWrite($calendarId);
    }

    /**
     * Crea e rimuove un evento di prova.
     *
     * @return array{ok: bool, message: string}
     */
    private function probeWrite(string $calendarId): array
    {
        $inizio = now()->subYears(2)->startOfHour();

        $prova = new Event([
            'summary' => 'FIANCA — prova di scrittura (si elimina da sé)',
            'description' => 'Evento creato da fianca:calendar-check per verificare i permessi. '
                .'Se lo stai leggendo, l\'eliminazione automatica non è riuscita: puoi cancellarlo.',
            'start' => new EventDateTime([
                'dateTime' => $inizio->toRfc3339String(),
                'timeZone' => config('app.timezone'),
            ]),
            'end' => new EventDateTime([
                'dateTime' => $inizio->copy()->addMinute()->toRfc3339String(),
                'timeZone' => config('app.timezone'),
            ]),
        ]);

        try {
            $creato = $this->calendar()->events->insert($calendarId, $prova);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'message' => 'Il calendario si legge ma non si scrive. '.$this->readableError($exception),
            ];
        }

        $eventId = (string) ($creato->id ?? '');

        if ($eventId !== '' && ! $this->deleteEvent($eventId)) {
            return [
                'ok' => true,
                'message' => sprintf(
                    'Calendario scrivibile, ma l\'evento di prova non si è eliminato: '
                    .'cancellalo a mano (id %s).',
                    $eventId
                ),
            ];
        }

        return [
            'ok' => true,
            'message' => 'Calendario raggiungibile e scrivibile: evento di prova creato ed eliminato.',
        ];
    }

    /**
     * L'evento, con i dati che servono a chi lo legge sul telefono.
     *
     * Nel titolo c'è la ragione sociale, perché è quello che si vede
     * nell'elenco della giornata senza aprire l'evento. Nella descrizione il
     * link a FIANCA: il calendario non è il posto dove tenere i dettagli, è il
     * posto da cui raggiungerli.
     */
    private function buildEvent(ClientOnboarding $onboarding): Event
    {
        $onboarding->loadMissing('client:id,company_name,contact_name,contact_phone');

        $azienda = (string) ($onboarding->client->company_name ?? 'Azienda');
        $inizio = $onboarding->appointment_at;
        $durata = max(15, (int) config('services.google_calendar.appointment_minutes', 60));

        $descrizione = array_filter([
            'Primo incontro di onboarding.',
            $onboarding->client->contact_name !== null
                ? 'Referente: '.$onboarding->client->contact_name
                : null,
            $onboarding->client->contact_phone !== null
                ? 'Telefono: '.$onboarding->client->contact_phone
                : null,
            filled($onboarding->appointment_proposal_note)
                ? 'Nota del cliente: '.$onboarding->appointment_proposal_note
                : null,
            '',
            'Scheda in FIANCA Growth: '.route('clients.show', $onboarding->client_id),
        ]);

        $evento = new Event;
        $evento->setSummary(sprintf('Onboarding — %s', $azienda));
        $evento->setDescription(implode("\n", $descrizione));

        $da = new EventDateTime;
        $da->setDateTime($inizio->toRfc3339String());
        $da->setTimeZone(config('app.timezone', 'Europe/Rome'));
        $evento->setStart($da);

        $a = new EventDateTime;
        $a->setDateTime($inizio->copy()->addMinutes($durata)->toRfc3339String());
        $a->setTimeZone(config('app.timezone', 'Europe/Rome'));
        $evento->setEnd($a);

        return $evento;
    }

    private function calendar(): Calendar
    {
        if ($this->calendar !== null) {
            return $this->calendar;
        }

        if ($this->client !== null) {
            return $this->calendar = new Calendar($this->client);
        }

        $path = $this->credentialsPath();

        if ($path === null) {
            throw new RuntimeException('Credenziali del service account non trovate.');
        }

        $client = new GoogleClient;
        $client->setAuthConfig($path);
        $client->setScopes([Calendar::CALENDAR_EVENTS]);
        $client->setHttpClient(new GuzzleClient(
            TlsVerification::guzzleOptions('google_workspace')
        ));

        /*
         * Nessuna impersonazione.
         *
         * Il service account scrive sul calendario **come sé stesso**, perché
         * gli è stato condiviso. Impersonare un utente richiederebbe la delega
         * a livello di dominio e legherebbe gli appuntamenti all'account di
         * una persona — lo stesso problema che il Drive condiviso risolve.
         */
        return $this->calendar = new Calendar($client);
    }

    private function credentialsPath(): ?string
    {
        $credentials = config('services.google_calendar.credentials')
            ?: config('services.google_drive.service_account_credentials');

        if (! is_string($credentials) || trim($credentials) === '') {
            return null;
        }

        $credentials = trim($credentials);

        $path = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        return file_exists($path) ? $path : null;
    }

    /**
     * Traduce l'errore di Google in qualcosa su cui si può agire.
     */
    private function readableError(Throwable $exception): string
    {
        $messaggio = $exception->getMessage();

        /*
         * «API non abilitata» va distinto PRIMA del 403 generico.
         *
         * È lo stesso codice di risposta di un permesso mancante, ma
         * l'intervento è in un altro posto: la console Google, non la
         * condivisione del calendario. Tradotto male manda a ricontrollare una
         * condivisione che è già giusta - ed è successo davvero con Drive.
         */
        if (str_contains($messaggio, 'accessNotConfigured')
            || str_contains($messaggio, 'SERVICE_DISABLED')
            || str_contains($messaggio, 'has not been used in project')) {
            return 'L\'API Google Calendar non è abilitata nel progetto Google del '
                .'service account. Non è un problema di condivisione: va accesa dalla '
                .'console Google (API e servizi → Abilita API → Google Calendar API), '
                .'poi passano un paio di minuti prima che valga.';
        }

        if (str_contains($messaggio, '404') || str_contains($messaggio, 'notFound')) {
            return 'Calendario non trovato. Il service account è stato autorizzato sul '
                .'calendario? In Google Calendar: «Impostazioni e condivisione» → '
                .'«Condividi con persone specifiche» → il suo indirizzo con permesso '
                .'«Apportare modifiche agli eventi». Senza, l\'id giusto non basta.';
        }

        if (str_contains($messaggio, '403') || str_contains($messaggio, 'forbidden')) {
            return 'Permesso insufficiente: al service account serve «Apportare modifiche '
                .'agli eventi», non «Visualizzare tutti i dettagli».';
        }

        return SecretSanitizer::sanitize($messaggio);
    }
}
