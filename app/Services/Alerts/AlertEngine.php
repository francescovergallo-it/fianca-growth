<?php

namespace App\Services\Alerts;

use App\Enums\AlertType;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\RuleSeverity;
use App\Enums\UserRole;
use App\Jobs\SyncToNotion;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientPerson;
use App\Models\DocumentIntake;
use App\Models\DocumentIntakeFile;
use App\Models\DocumentRequest;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantProgram;
use App\Models\IntegrationRequest;
use App\Models\IntegrationRequestItem;
use App\Models\NotionSyncLink;
use App\Models\Procurement;
use App\Models\User;
use App\Services\Documents\DocumentValidity;
use App\Services\Grants\CompanyProfileService;
use App\Services\Grants\CompanyStructureService;
use App\Services\Grants\CompassService;
use App\Services\Grants\GrantPhaseService;
use App\Services\Grants\InvoiceCodeCheck;
use App\Services\Grants\Sources\GrantSourceReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Generazione e gestione degli avvisi.
 *
 * Tre scelte che determinano se la pagina degli avvisi resterà utile o verrà
 * ignorata dopo una settimana.
 *
 * 1. **Deduplica per `dedupe_key`.** Un comando giornaliero senza deduplica
 *    riempirebbe la pagina di copie dello stesso avviso, e nessuno la
 *    guarderebbe più. La chiave è unica fra gli avvisi APERTI: un avviso
 *    risolto e poi ripresentatosi deve poter rinascere, altrimenti un
 *    documento scaduto di nuovo non verrebbe segnalato.
 *
 * 2. **Chiusura automatica degli avvisi rientrati.** Se la condizione che ha
 *    generato l'avviso non c'è più, l'avviso si chiude da sé. Lasciarlo
 *    aperto obbligherebbe a chiuderne a mano decine ogni settimana, e il
 *    primo che si smette di chiudere rende sospetta tutta la lista.
 *
 * 3. **Il cliente vede solo ciò che ha un messaggio per lui.** Girare
 *    «pratica ferma da 50 giorni» al cliente produce ansia senza dargli nulla
 *    da fare.
 *
 * Le soglie — giorni di preavviso, giorni di stallo — stanno in
 * `config/finanza.php`.
 */
class AlertEngine
{
    public function __construct(
        private readonly CompassService $compass,
        private readonly CompanyProfileService $profile,
        private readonly GrantSourceReview $sources,
        private readonly GrantPhaseService $phases,
        private readonly DocumentValidity $validity,
        private readonly InvoiceCodeCheck $invoiceCodes,
    ) {}

    /**
     * Crea o aggiorna un avviso.
     *
     * Idempotente sulla `dedupe_key`: chiamarlo due volte con la stessa
     * chiave aggiorna l'avviso esistente invece di crearne un altro.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function raise(
        AlertType $type,
        string $dedupeKey,
        ?int $clientId,
        string $staffMessage,
        array $attributes = [],
    ): Alert {
        $alert = DB::transaction(function () use ($type, $dedupeKey, $clientId, $staffMessage, $attributes): Alert {
            $existing = Alert::query()
                ->where('dedupe_key', $dedupeKey)
                ->open()
                ->first();

            if ($existing !== null) {
                // Il messaggio si aggiorna: «mancano 8.000 euro» diventa
                // «mancano 3.000 euro» mano a mano che la situazione cambia.
                // Lo stato e l'assegnazione NON si toccano: il lavoro già
                // fatto su quell'avviso non va perso.
                $existing->update([
                    'staff_message' => $staffMessage,
                    'client_message' => $attributes['client_message'] ?? $existing->client_message,
                    'severity' => $attributes['severity'] ?? $existing->severity,
                    'due_date' => $attributes['due_date'] ?? $existing->due_date,
                    'context' => $attributes['context'] ?? $existing->context,
                ]);

                SyncToNotion::queueFor(NotionSyncLink::TARGET_DEADLINES, $existing->id);

                return $existing->refresh();
            }

            return Alert::query()->create([
                'tenant_id' => $attributes['tenant_id'] ?? 'default',
                'client_id' => $clientId,
                'grant_application_id' => $attributes['grant_application_id'] ?? null,
                'grant_program_id' => $attributes['grant_program_id'] ?? null,
                'type' => $type,
                'severity' => $attributes['severity'] ?? $type->defaultSeverity(),
                'staff_message' => $staffMessage,
                'client_message' => $attributes['client_message'] ?? null,
                'due_date' => $attributes['due_date'] ?? null,
                'status' => Alert::STATUS_OPEN,
                'assigned_to' => $attributes['assigned_to'] ?? null,
                'dedupe_key' => $dedupeKey,
                'context' => $attributes['context'] ?? null,
            ]);
        });

        /*
         * La sincronizzazione si accoda DOPO la transazione.
         *
         * Dentro, un job accodato su una transazione che poi fallisce
         * resterebbe in coda e cercherebbe un avviso che non esiste.
         */
        SyncToNotion::queueFor(NotionSyncLink::TARGET_DEADLINES, $alert->id);

        return $alert;
    }

    /**
     * Quante richieste del cliente sono ancora aperte.
     *
     * Serve all'Area Cliente per non lasciare che la stessa persona apra
     * dieci richieste sullo stesso tema: diventerebbero dieci avvisi che
     * nessuno riesce a lavorare, e il cliente concluderebbe che non lo
     * ascoltiamo.
     */
    public function openClientRequestsFor(int $clientId): int
    {
        return Alert::query()
            ->where('client_id', $clientId)
            ->where('type', AlertType::ClientRequest->value)
            ->open()
            ->count();
    }

    /**
     * Chiude gli avvisi la cui condizione è rientrata.
     *
     * Si passano le chiavi ANCORA valide: tutto il resto, fra gli avvisi
     * schedulati aperti, si chiude. È il meccanismo che tiene la lista
     * credibile senza lavoro manuale.
     *
     * @param  array<int, string>  $stillValidKeys
     * @return int numero di avvisi chiusi
     */
    public function closeResolved(array $stillValidKeys, ?int $clientId = null): int
    {
        $scheduledTypes = array_map(
            fn (AlertType $type): string => $type->value,
            AlertType::scheduled()
        );

        return Alert::query()
            ->open()
            ->whereIn('type', $scheduledTypes)
            ->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))
            ->when($stillValidKeys !== [], fn ($query) => $query->whereNotIn('dedupe_key', $stillValidKeys))
            ->update([
                'status' => Alert::STATUS_RESOLVED,
                'resolution_note' => 'Condizione rientrata: chiuso automaticamente.',
                'resolved_at' => Carbon::now(),
            ]);
    }

    /**
     * Ricalcola tutti gli avvisi schedulati.
     *
     * @return array{raised: int, closed: int}
     */
    public function refreshAll(): array
    {
        $validKeys = [];
        $raised = 0;

        foreach (Client::query()->cursor() as $client) {
            foreach ($this->forClient($client) as $key) {
                $validKeys[] = $key;
                $raised++;
            }
        }

        // Gli sportelli in chiusura non dipendono da un cliente: si valutano
        // una volta, sui bandi.
        foreach ($this->forPrograms() as $key) {
            $validKeys[] = $key;
            $raised++;
        }

        foreach (DocumentIntake::query()->distinct()->pluck('tenant_id') as $tenantId) {
            foreach ($this->syncDocumentsToRecognize((string) $tenantId) as $key) {
                $validKeys[] = $key;
                $raised++;
            }
        }

        $closed = $this->closeResolved($validKeys);

        return ['raised' => $raised, 'closed' => $closed];
    }

    /**
     * Avvisi schedulati per un cliente.
     *
     * @return array<int, string> le chiavi di deduplica generate
     */
    public function forClient(Client $client): array
    {
        $keys = [];

        foreach ($this->documentAlerts($client) as $key) {
            $keys[] = $key;
        }

        foreach ($this->identityDocumentAlerts($client) as $key) {
            $keys[] = $key;
        }

        foreach ($this->paperIdentityCardAlerts($client) as $key) {
            $keys[] = $key;
        }

        foreach ($this->documentRequestAlerts($client) as $key) {
            $keys[] = $key;
        }

        foreach ($this->deMinimisAlerts($client) as $key) {
            $keys[] = $key;
        }

        $applications = GrantApplication::query()
            ->where('client_id', $client->id)
            ->with(['program', 'documents', 'owner'])
            ->get();

        foreach ($applications as $application) {
            foreach ($this->applicationAlerts($application) as $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Documenti in scadenza e scaduti.
     *
     * Un avviso per documento, ma un promemoria al cliente per ogni intervallo
     * scelto in Configurazioni. Niente per le versioni superate, per i file
     * rifiutati e per chi ha solo pratiche concluse.
     *
     * @return array<int, string>
     */
    private function documentAlerts(Client $client): array
    {
        $keys = [];
        $open = array_column(GrantApplicationStatus::open(), 'value');
        $applications = GrantApplication::query()->where('client_id', $client->id)->get(['id', 'status']);

        // Tutto concluso: non c'è più niente da aggiornare.
        if ($applications->isNotEmpty() && $applications->every(fn (GrantApplication $a): bool => ! $a->status->isOpen())) {
            return [];
        }

        $uses = GrantApplicationDocument::query()
            ->required()
            ->whereNotNull('client_document_id')
            ->whereIn('grant_application_id', $applications->modelKeys())
            ->with(['application', 'requirement'])
            ->get()
            ->groupBy('client_document_id');

        $documents = ClientDocument::query()
            ->where('client_id', $client->id)
            ->current()
            ->where('verification_status', '!=', ClientDocument::VERIFICATION_REJECTED)
            ->with('documentType')
            ->get();

        foreach ($documents as $document) {
            $rows = $uses->get($document->id) ?? collect();
            $active = $rows->filter(fn (GrantApplicationDocument $row): bool => in_array($row->application?->status->value, $open, true)
                && $this->phases->frozenReason($row->application, $row->phase, $row->phase_number) === null);

            // Serviva solo a pratiche concluse o a fasi già presentate, e nessun'altra può riusarlo.
            if ($rows->isNotEmpty() && $active->isEmpty() && $document->documentType?->is_base_document !== true) {
                continue;
            }

            // Vince il bando più severo fra quelli che lo stanno usando.
            $strictest = $active
                ->filter(fn (GrantApplicationDocument $row): bool => $row->maxAgeDays() !== null)
                ->sortBy(fn (GrantApplicationDocument $row): int => (int) $row->maxAgeDays())
                ->first();
            $until = $document->validUntil($strictest?->maxAgeDays());

            if ($until === null) {
                continue;
            }

            $days = (int) Carbon::today()->diffInDays($until->copy()->startOfDay(), false);
            $step = $days < 0 ? 0 : $this->validity->reminderFor($days);

            if ($step === null) {
                continue;
            }

            $expired = $days < 0;
            $date = $until->format('d/m/Y');
            $stricter = $strictest !== null && ($document->expires_at === null || $until->lessThan($document->expires_at))
                ? sprintf(' per la pratica %s, che lo vuole di non più di %d giorni', $strictest->application->code ?? '#'.$strictest->grant_application_id, $strictest->maxAgeDays())
                : '';
            $key = ($expired ? 'document_expired:' : 'document_expiring:').$document->id;

            $this->raise(
                $expired ? AlertType::DocumentExpired : AlertType::DocumentExpiring,
                $key,
                (int) $client->id,
                $expired
                    ? sprintf('%s è scaduto il %s%s: i requisiti che lo usano non sono più soddisfatti.', $document->title, $date, $stricter)
                    : sprintf('%s scade il %s (fra %d giorni)%s.', $document->title, $date, $days, $stricter),
                [
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'due_date' => $until,
                    // Il cliente deve agire: un testo per lui ci va.
                    'client_message' => $expired
                        ? sprintf('Il documento «%s» è scaduto. Ci serve una versione aggiornata.', $document->title)
                        : sprintf('Il documento «%s» scade il %s: caricate la nuova versione appena l\'avete.', $document->title, $date),
                    'context' => [
                        'client_document_id' => $document->id,
                        'days' => $days,
                        'reminder_key' => sprintf('document-expiry:%d:%s:%d', $document->id, $until->toDateString(), $step),
                        'reminder_first' => $expired || $step === $this->validity->reminderDays()[0],
                    ],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Documenti chiesti al cliente e non arrivati.
     *
     * Divisione del lavoro, perche' qui si rischiano due meccanismi che fanno
     * la stessa cosa: **il motore rende visibile**, il comando
     * `fianca:send-document-reminders` **sollecita**. L'avviso compare appena
     * la scadenza passa; il sollecito parte a intervalli, e il conteggio dei
     * solleciti finisce nel testo dell'avviso.
     *
     * Il messaggio porta la data della richiesta, non solo il nome del
     * documento: «manca la visura» si discute, «la visura ve l'abbiamo
     * chiesta il 3 marzo e risollecitata due volte» no.
     *
     * @return array<int, string>
     */
    private function documentRequestAlerts(Client $client): array
    {
        $keys = [];

        $richieste = DocumentRequest::query()
            ->where('client_id', $client->id)
            ->overdue()
            ->stillNeeded()
            ->with('documentType:id,name')
            ->get();

        foreach ($richieste as $richiesta) {
            $key = "document_request_overdue:{$richiesta->id}";
            $giorni = $richiesta->daysOverdue() ?? 0;

            $solleciti = $richiesta->reminder_count > 0
                ? sprintf(', sollecitato %d volt%s', $richiesta->reminder_count, $richiesta->reminder_count === 1 ? 'a' : 'e')
                : '';

            $this->raise(
                AlertType::DocumentRequestOverdue,
                $key,
                (int) $client->id,
                sprintf(
                    '%s: chiesto il %s%s, scaduto da %d giorn%s.',
                    $richiesta->title,
                    $richiesta->requested_at?->format('d/m/Y') ?? 'data non registrata',
                    $solleciti,
                    $giorni,
                    $giorni === 1 ? 'o' : 'i'
                ),
                [
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'due_date' => $richiesta->due_at,

                    /*
                     * Al cliente si scrive cosa serve e da quando.
                     *
                     * Senza la data, il messaggio e' un promemoria fra tanti;
                     * con la data diventa il motivo per cui una pratica e'
                     * ferma, e si capisce da soli.
                     */
                    'client_message' => sprintf(
                        'Ci serve ancora: %s. Ve l\'abbiamo chiesto il %s.',
                        $richiesta->title,
                        $richiesta->requested_at?->format('d/m/Y') ?? ''
                    ),
                    'context' => ['document_request_id' => $richiesta->id],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Documenti d'identita' di amministratori e soci.
     *
     * Separati dai documenti dell'azienda per una ragione pratica: il
     * messaggio deve dire **di chi** e' il documento. «Carta d'identita'
     * scaduta» su un'azienda con quattro soci non dice a chi telefonare, e
     * l'avviso resta li' finche' qualcuno apre la scheda.
     *
     * Non si segnala chi NON ha una scadenza registrata: sarebbe un avviso su
     * un'assenza di dato, che si moltiplica per ogni anagrafica incompleta e
     * insegna a ignorare la campanella. Quel buco si vede sulla scheda.
     *
     * @return array<int, string>
     */
    private function identityDocumentAlerts(Client $client): array
    {
        $keys = [];
        $leadDays = (int) config(
            'finanza.alerts.lead_days.identity_document_expiry',
            CompanyStructureService::IDENTITY_WARNING_DAYS
        );

        $persone = ClientPerson::query()
            ->where('client_id', $client->id)
            ->requiringIdentityDocument()
            ->identityExpiringWithin($leadDays)
            ->get();

        foreach ($persone as $persona) {
            $scadenza = $persona->identity_document_expires_at;

            if ($scadenza === null) {
                continue;
            }

            $scaduto = $persona->identityDocumentExpired();
            $key = sprintf('%s:%d', $scaduto ? 'identity_expired' : 'identity_expiring', $persona->id);

            $this->raise(
                $scaduto ? AlertType::IdentityDocumentExpired : AlertType::IdentityDocumentExpiring,
                $key,
                (int) $client->id,
                sprintf(
                    'Il documento d\'identita\' di %s (%s) %s il %s.',
                    $persona->full_name,
                    mb_strtolower($persona->rolesLabel()),
                    $scaduto ? 'e\' scaduto' : 'scade',
                    $scadenza->format('d/m/Y')
                ),
                [
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'due_date' => $scadenza,

                    /*
                     * Al cliente si scrive solo quando e' gia' scaduto.
                     *
                     * Prima della scadenza e' lavoro nostro ricordarlo; dopo,
                     * serve che il documento arrivi, e chiederlo e' l'unico
                     * modo di sbloccare la domanda.
                     */
                    'client_message' => $scaduto
                        ? sprintf(
                            'Il documento d\'identita\' di %s e\' scaduto: ci serve una copia aggiornata.',
                            $persona->full_name
                        )
                        : null,
                    'context' => ['client_person_id' => $persona->id],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Le carte d'identità cartacee e la finestra che si chiude.
     *
     * Non è una scadenza del documento: la carta può essere valida ancora per
     * anni. È una data oltre la quale quel **formato** non vale verso la
     * pubblica amministrazione — 31/01/2027, DL 108/2026 art. 11 — e nessun
     * controllo di scadenza la vedeva, perché il documento alla verifica
     * risulta in regola.
     *
     * Una domanda presentata dopo quella data con quel documento è una domanda
     * da rifare, e il tempo per ottenere una CIE in Comune non è immediato:
     * per questo l'avviso parte 90 giorni prima.
     *
     * @return array<int, string>
     */
    private function paperIdentityCardAlerts(Client $client): array
    {
        $scadenza = (string) config('finanza.documents.paper_identity_card_deadline', '');

        /*
         * Vuoto = nessun avviso.
         *
         * Se la finestra viene prorogata o abolita si cambia la
         * configurazione: un avviso che continua a comparire dopo una proroga
         * insegna a ignorare gli avvisi.
         */
        if ($scadenza === '') {
            return [];
        }

        $limite = Carbon::parse($scadenza)->startOfDay();
        $preavviso = (int) config('finanza.documents.paper_identity_card_lead_days', 90);
        $giorni = (int) Carbon::today()->diffInDays($limite, false);

        if ($giorni > $preavviso) {
            return [];
        }

        $keys = [];

        $persone = ClientPerson::query()
            ->where('client_id', $client->id)
            ->where('identity_document_type', ClientPerson::DOCUMENT_TYPE_PAPER_ID)
            ->get();

        foreach ($persone as $persona) {
            $key = sprintf('paper_id_card:%d', $persona->id);

            $this->raise(
                AlertType::PaperIdentityCardDeadline,
                $key,
                (int) $client->id,
                $giorni < 0
                    ? sprintf(
                        'La carta d\'identità cartacea di %s non è più utilizzabile verso '
                        .'la pubblica amministrazione dal %s: serve una CIE o un '
                        .'passaporto prima di presentare altre domande.',
                        $persona->full_name,
                        $limite->format('d/m/Y')
                    )
                    : sprintf(
                        'La carta d\'identità cartacea di %s resta utilizzabile verso la '
                        .'pubblica amministrazione solo fino al %s (fra %d giorni): '
                        .'conviene richiedere la CIE adesso.',
                        $persona->full_name,
                        $limite->format('d/m/Y'),
                        $giorni
                    ),
                [
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'due_date' => $limite,

                    // Al cliente si scrive: la CIE la richiede lui in Comune,
                    // e nessuno può farlo al suo posto.
                    'client_message' => sprintf(
                        'La carta d\'identità cartacea di %s non sarà più utilizzabile '
                        .'per le domande pubbliche dopo il %s: conviene richiedere la '
                        .'carta d\'identità elettronica in Comune.',
                        $persona->full_name,
                        $limite->format('d/m/Y')
                    ),
                    'context' => [
                        'client_person_id' => $persona->id,
                        'deadline' => $limite->toDateString(),
                    ],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Il titolo sulla sede copre il vincolo del bando?
     *
     * Il controllo che nessuna verifica di scadenza poteva fare: il titolo di
     * disponibilità è valido **alla data della domanda** e insufficiente per
     * la misura, perché il contratto scade prima della fine del vincolo. Il
     * documento è in regola, il requisito risulta soddisfatto, e il buco salta
     * fuori al controllo dopo l'erogazione — su un'azienda che non ha più
     * titolo sulla sede finanziata, quando cambiare contratto non serve più a
     * sanare il passato.
     *
     * Tre dati e tutti e tre necessari: la **scadenza del titolo**, la **fine
     * dell'investimento** e la **durata del vincolo** del bando. Se ne manca
     * uno il confronto non si fa, e non si fa in silenzio: un avviso calcolato
     * su una durata inventata sarebbe peggio del controllo che non c'era.
     *
     * @return array<int, string>
     */
    /**
     * Richieste d'integrazione in scadenza.
     *
     * Le soglie sono piu' strette delle altre, di proposito: il termine di una
     * richiesta d'integrazione e' di giorni, non di mesi, e un preavviso di 30
     * giorni su un termine di 15 non arriverebbe mai.
     *
     * Una richiesta SENZA termine genera comunque un avviso, e non per
     * eccesso di zelo: una richiesta di cui non sappiamo la scadenza e' piu'
     * rischiosa di una con il termine fra un mese, perche' il termine c'e'
     * comunque - sta nella PEC che nessuno ha ancora letto fino in fondo.
     *
     * @return array<int, string>
     */
    private function integrationRequestAlerts(GrantApplication $application): array
    {
        $keys = [];

        /** @var array<int, int> $soglie */
        $soglie = (array) config('finanza.alerts.integration_request_steps', [10, 5, 2]);
        $primaSoglia = $soglie === [] ? 10 : max($soglie);

        $richieste = IntegrationRequest::query()
            ->where('grant_application_id', $application->id)
            ->openRequests()
            ->with('items')
            ->get();

        foreach ($richieste as $richiesta) {
            $giorni = $richiesta->daysLeft();

            if ($giorni !== null && $giorni > $primaSoglia) {
                continue;
            }

            $mancanti = $richiesta->items
                ->where('status', IntegrationRequestItem::STATUS_REQUESTED);

            $key = "integration_request:{$richiesta->id}";

            $this->raise(
                AlertType::IntegrationRequestDue,
                $key,
                (int) $application->client_id,
                $giorni === null
                    ? sprintf(
                        "Richiesta d'integrazione ricevuta il %s SENZA termine registrato: "
                        .'il termine sta nella PEC e va letto. Mancano %d element%s.',
                        $richiesta->received_at->format('d/m/Y'),
                        $mancanti->count(),
                        $mancanti->count() === 1 ? 'o' : 'i'
                    )
                    : sprintf(
                        "Richiesta d'integrazione da inviare entro il %s%s. Mancano %d "
                        .'element%s: %s.',
                        $richiesta->due_date?->format('d/m/Y') ?? '—',
                        $giorni < 0 ? " — IL TERMINE E' PASSATO" : sprintf(' (fra %d giorni)', $giorni),
                        $mancanti->count(),
                        $mancanti->count() === 1 ? 'o' : 'i',
                        $mancanti->take(3)->pluck('description')->implode('; ')
                    ),
                [
                    'tenant_id' => $application->tenant_id ?? 'default',
                    'grant_application_id' => $application->id,
                    'due_date' => $richiesta->due_date,
                    'assigned_to' => $application->owner_user_id,
                    'severity' => $giorni !== null && $giorni < 0
                        ? RuleSeverity::Blocking
                        : RuleSeverity::Warning,

                    /*
                     * Al cliente si scrive solo quello che deve fornire lui.
                     *
                     * Se non manca niente di suo, non si scrive: un
                     * sollecito su un ritardo non suo lo manda a cercare una
                     * cosa che non ha.
                     */
                    'client_message' => $richiesta->clientItems()->isEmpty()
                        ? null
                        : sprintf(
                            "La Regione ha chiesto un'integrazione sulla pratica%s. Da te "
                            .'servono: %s.',
                            $richiesta->due_date === null
                                ? ''
                                : ' entro il '.$richiesta->due_date->format('d/m/Y'),
                            $richiesta->clientItems()->pluck('description')->implode('; ')
                        ),

                    'context' => [
                        'integration_request_id' => $richiesta->id,
                        'items_pending' => $mancanti->count(),
                    ],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Le comunicazioni con un termine per rispondere. Solo per lo studio.
     *
     * @return array<int, string>
     */
    private function communicationReplyAlerts(GrantApplication $application): array
    {
        $keys = [];
        $steps = (array) config('finanza.alerts.integration_request_steps', [10, 5, 2]);

        foreach ($application->communications()->awaitingReply()->where('reply_due_at', '<=', today()->addDays(max([...$steps, 0])))->get() as $row) {
            $due = $row->reply_due_at;

            if ($due === null) {
                continue;
            }

            $late = $due->isBefore(today());

            $this->raise(
                AlertType::CommunicationReplyDue,
                $keys[] = "communication_reply:{$row->id}",
                (int) $application->client_id,
                sprintf('%s il %s: «%s».', $late ? 'Risposta non ancora data, il termine era' : 'Risposta da dare entro', $due->format('d/m/Y'), $row->subject),
                [
                    'tenant_id' => $application->tenant_id ?? 'default',
                    'grant_application_id' => $application->id,
                    'due_date' => $due,
                    'assigned_to' => $application->owner_user_id,
                    'severity' => $late ? RuleSeverity::Blocking : RuleSeverity::Warning,
                ]
            );
        }

        return $keys;
    }

    /**
     * Pagamenti sospesi su un acquisto, e il termine entro cui pagarli.
     *
     * Non è «la fattura non è pagata»: è «questo acquisto ha un residuo e il
     * termine si avvicina». La differenza conta perché il termine ultimo è la
     * **fine del periodo di realizzazione** — dopo, il bonifico non si può più
     * fare e la spesa non si rendiconta. È un avviso che serve *prima*, non
     * una constatazione dopo.
     *
     * Per questo l'avviso parte 90 giorni prima e non a scadenza: l'impresa
     * deve avere il tempo di liberare la liquidità.
     *
     * @return array<int, string>
     */
    private function suspendedPaymentAlerts(GrantApplication $application): array
    {
        $termine = $application->investment_end_date;

        /*
         * Senza il termine l'avviso non si dà.
         *
         * Un promemoria «entro il —» non dice niente, e un termine inventato
         * farebbe correre l'impresa su una data che non esiste.
         */
        if ($termine === null) {
            return [];
        }

        $giorni = (int) Carbon::today()->diffInDays($termine, false);
        $preavviso = (int) config('finanza.alerts.lead_days.suspended_payments', 90);

        if ($giorni > $preavviso) {
            return [];
        }

        $keys = [];

        $acquisti = Procurement::query()
            ->where('grant_application_id', $application->id)
            ->get();

        foreach ($acquisti as $acquisto) {
            $daPagare = $acquisto->remainingToPay();
            $daFatturare = $acquisto->remainingToInvoice();

            $residuo = $daPagare + max(0.0, (float) ($daFatturare ?? 0));

            if ($residuo <= 0.009) {
                continue;
            }

            $key = "suspended_payments:{$acquisto->id}";

            $this->raise(
                AlertType::SuspendedPayments,
                $key,
                (int) $application->client_id,
                sprintf(
                    'Acquisto «%s»: pagati %s €, restano %s € da pagare%s. Il termine per i '
                    .'pagamenti è il %s%s.',
                    $acquisto->description,
                    number_format($acquisto->paidAmount(), 0, ',', '.'),
                    number_format($daPagare, 0, ',', '.'),
                    $daFatturare !== null && $daFatturare > 0.009
                        ? sprintf(' e %s € ancora da fatturare', number_format($daFatturare, 0, ',', '.'))
                        : '',
                    $termine->format('d/m/Y'),
                    $giorni < 0 ? ' — È GIÀ PASSATO' : sprintf(' (fra %d giorni)', $giorni)
                ),
                [
                    'tenant_id' => $application->tenant_id ?? 'default',
                    'grant_application_id' => $application->id,
                    'due_date' => $termine,
                    'assigned_to' => $application->owner_user_id,
                    'severity' => $giorni < 0 ? RuleSeverity::Blocking : RuleSeverity::Warning,

                    /*
                     * Al cliente si scrive, perché il bonifico lo fa lui.
                     *
                     * Un promemoria solo interno non muove il pagamento: è
                     * l'impresa che deve disporre il bonifico, e il tempo che
                     * le serve è suo.
                     */
                    'client_message' => sprintf(
                        'Sull\'acquisto «%s» restano %s € da pagare entro il %s.',
                        $acquisto->description,
                        number_format($daPagare, 0, ',', '.'),
                        $termine->format('d/m/Y')
                    ),
                    'context' => [
                        'procurement_id' => $acquisto->id,
                        'remaining_to_pay' => $daPagare,
                        'remaining_to_invoice' => $daFatturare,
                    ],
                ]
            );

            $keys[] = $key;

            // --- I canoni di leasing scaduti ---
            foreach ($acquisto->leaseInstalments as $rata) {
                if (! $rata->isOverdue()) {
                    continue;
                }

                $chiaveRata = "lease_overdue:{$rata->id}";

                $this->raise(
                    AlertType::LeaseInstalmentOverdue,
                    $chiaveRata,
                    (int) $application->client_id,
                    sprintf(
                        'Canone %d del leasing «%s»: %s € scaduti il %s e non pagati.',
                        $rata->number,
                        $acquisto->description,
                        number_format((float) $rata->amount, 2, ',', '.'),
                        $rata->due_date?->format('d/m/Y') ?? '—'
                    ),
                    [
                        'tenant_id' => $application->tenant_id ?? 'default',
                        'grant_application_id' => $application->id,
                        'due_date' => $rata->due_date,
                        'assigned_to' => $application->owner_user_id,
                        'context' => ['lease_instalment_id' => $rata->id],
                    ]
                );

                $keys[] = $chiaveRata;
            }
        }

        return $keys;
    }

    private function retentionCoverageAlerts(GrantApplication $application): array
    {
        $mesi = $application->program?->retention_months;
        $fineInvestimento = $application->investment_end_date;

        if ($mesi === null || $mesi <= 0 || $fineInvestimento === null) {
            return [];
        }

        $titolo = ClientDocument::query()
            ->where('client_id', $application->client_id)
            ->whereHas('documentType', fn (Builder $query): Builder => $query
                ->where('code', 'titolo_disponibilita_sede'))
            ->whereNotNull('expires_at')
            ->orderByDesc('expires_at')
            ->first();

        /*
         * Nessun titolo con scadenza: non è questo l'avviso giusto.
         *
         * Un titolo mancante lo segnala già l'avviso sui documenti
         * obbligatori; uno senza scadenza è stato dichiarato senza termine
         * (proprietà, durata indeterminata) e copre qualunque vincolo.
         */
        if ($titolo === null) {
            return [];
        }

        $fineVincolo = $fineInvestimento->copy()->addMonths((int) $mesi);

        if ($titolo->expires_at->greaterThanOrEqualTo($fineVincolo)) {
            return [];
        }

        $key = "site_title_retention:{$application->id}";

        $this->raise(
            AlertType::SiteTitleShorterThanRetention,
            $key,
            (int) $application->client_id,
            sprintf(
                'Il titolo di disponibilità della sede scade il %s, ma il vincolo della '
                .'pratica %s dura fino al %s (%d mesi dalla fine dell\'investimento): '
                .'mancano %d giorni di copertura. Serve una proroga o un contratto nuovo.',
                $titolo->expires_at->format('d/m/Y'),
                $application->code ?? ('#'.$application->id),
                $fineVincolo->format('d/m/Y'),
                (int) $mesi,
                (int) $titolo->expires_at->diffInDays($fineVincolo)
            ),
            [
                'tenant_id' => $application->tenant_id ?? 'default',
                'grant_application_id' => $application->id,
                'due_date' => $titolo->expires_at,
                'assigned_to' => $application->owner_user_id,
                'context' => [
                    'client_document_id' => $titolo->id,
                    'retention_months' => (int) $mesi,
                    'retention_ends_at' => $fineVincolo->toDateString(),
                ],
            ]
        );

        return [$key];
    }

    /**
     * Plafond de minimis.
     *
     * @return array<int, string>
     */
    private function deMinimisAlerts(Client $client): array
    {
        $keys = [];

        foreach ($this->profile->deMinimisStatus($client) as $sector => $status) {
            if ($status['exceeded']) {
                $key = "de_minimis_exceeded:{$client->id}:{$sector}";

                $this->raise(
                    AlertType::DeMinimisExceeded,
                    $key,
                    (int) $client->id,
                    sprintf(
                        'Plafond de minimis %s superato: %s EUR su un massimale di %s EUR '
                        .'negli ultimi %d mesi. Verifica il registro degli aiuti.',
                        $status['sector_label'],
                        number_format($status['used'], 0, ',', '.'),
                        number_format($status['ceiling'], 0, ',', '.'),
                        $status['period_months']
                    ),
                    [
                        'tenant_id' => $client->tenant_id ?? 'default',
                        'context' => $status,
                    ]
                );

                $keys[] = $key;

                continue;
            }

            if ($status['near_ceiling']) {
                $key = "de_minimis_near:{$client->id}:{$sector}";

                $this->raise(
                    AlertType::DeMinimisNearCeiling,
                    $key,
                    (int) $client->id,
                    sprintf(
                        'Plafond de minimis %s al %s%%: restano circa %s EUR.',
                        $status['sector_label'],
                        number_format($status['used_percent'], 1, ',', '.'),
                        number_format($status['remaining'], 0, ',', '.')
                    ),
                    [
                        'tenant_id' => $client->tenant_id ?? 'default',
                        'context' => $status,
                    ]
                );

                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Avvisi su una pratica.
     *
     * @return array<int, string>
     */
    public function applicationAlerts(GrantApplication $application): array
    {
        $keys = [];
        $clientId = (int) $application->client_id;
        $tenantId = $application->tenant_id ?? 'default';
        $code = $application->code ?? ('#'.$application->id);

        // Le pratiche chiuse non generano avvisi: non c'è niente da fare.
        if ($application->status->isTerminal()) {
            return [];
        }

        // --- Scadenze della pratica ---
        $leadDays = (int) config('finanza.alerts.lead_days.application_deadline', 30);

        $deadlines = [
            'interim_report_due_date' => 'Scadenza SAL',
            'final_reporting_due_date' => 'Rendicontazione finale',
            'investment_end_date' => 'Fine investimento',
        ];

        foreach ($deadlines as $field => $label) {
            $date = $application->{$field};

            if ($date === null) {
                continue;
            }

            $days = (int) Carbon::today()->diffInDays($date, false);

            if ($days > $leadDays) {
                continue;
            }

            $key = "application_deadline:{$application->id}:{$field}";

            $this->raise(
                AlertType::ApplicationDeadline,
                $key,
                $clientId,
                $days < 0
                    ? sprintf('%s della pratica %s è passata il %s.', $label, $code, $date->format('d/m/Y'))
                    : sprintf('%s della pratica %s: %s (fra %d giorni).', $label, $code, $date->format('d/m/Y'), $days),
                [
                    'tenant_id' => $tenantId,
                    'grant_application_id' => $application->id,
                    'due_date' => $date,
                    'assigned_to' => $application->owner_user_id,
                    'severity' => $days < 0 ? RuleSeverity::Blocking : RuleSeverity::Warning,
                    'context' => ['field' => $field, 'days' => $days],
                ]
            );

            $keys[] = $key;
        }

        // --- La sede copre il vincolo? ---
        $keys = array_merge($keys, $this->retentionCoverageAlerts($application));

        // --- Pagamenti sospesi e canoni scaduti ---
        $keys = array_merge($keys, $this->suspendedPaymentAlerts($application));

        // --- Richieste d'integrazione in scadenza ---
        $keys = array_merge($keys, $this->integrationRequestAlerts($application), $this->communicationReplyAlerts($application));

        // --- Pratica ferma ---
        $staleDays = (int) config('finanza.alerts.stale_application_days', 45);
        $daysInStatus = $application->daysInCurrentStatus();

        if ($daysInStatus >= $staleDays) {
            $key = "stale_application:{$application->id}";

            $this->raise(
                AlertType::StaleApplication,
                $key,
                $clientId,
                sprintf(
                    'La pratica %s è nello stato «%s» da %d giorni.',
                    $code,
                    $application->status->label(),
                    $daysInStatus
                ),
                [
                    'tenant_id' => $tenantId,
                    'grant_application_id' => $application->id,
                    'assigned_to' => $application->owner_user_id,
                    // NESSUN messaggio cliente: «la vostra pratica è ferma da
                    // 50 giorni» produce ansia senza dare nulla da fare, e il
                    // motivo spesso è l'ente, non lo studio.
                    'context' => ['days' => $daysInStatus, 'status' => $application->status->value],
                ]
            );

            $keys[] = $key;
        }

        // --- Documenti obbligatori mancanti nella fase corrente ---
        $phase = $application->status->documentPhase();

        if ($phase !== null) {
            // Solo fasi aperte: il testo dell'avviso arriva anche al cliente.
            $missing = $application->openDocuments()->with(['documentType', 'requirement.documentType'])->get()
                ->filter(fn (GrantApplicationDocument $document): bool => $document->phase->current() === $phase)
                ->where('is_mandatory', true)
                ->filter(fn (GrantApplicationDocument $document): bool => ! $document->isSatisfied());

            if ($missing->isNotEmpty()) {
                $key = "missing_documents:{$application->id}:{$phase->value}";

                $titles = $missing->map(
                    fn (GrantApplicationDocument $document): string => $document->displayTitle()
                )->all();

                $this->raise(
                    AlertType::MissingMandatoryDocuments,
                    $key,
                    $clientId,
                    sprintf(
                        'Pratica %s, fase %s: mancano %s.',
                        $code,
                        $phase->label(),
                        implode(', ', $titles)
                    ),
                    [
                        'tenant_id' => $tenantId,
                        'grant_application_id' => $application->id,
                        'assigned_to' => $application->owner_user_id,
                        // Qui il cliente può agire: i documenti li ha lui.
                        'client_message' => sprintf(
                            'Per procedere ci servono questi documenti: %s.',
                            implode(', ', $titles)
                        ),
                        'context' => ['phase' => $phase->value, 'documents' => $titles],
                    ]
                );

                $keys[] = $key;
            }
        }

        // --- CUP e CIG in fattura ---
        $asksCodes = $application->program?->requires_cup_in_invoice === true || $application->program?->requires_cig === true;

        foreach ($asksCodes ? $application->expenses()->with('supplier')->get() : [] as $expense) {
            $problems = $this->invoiceCodes->problems($expense, $application);

            if ($problems === []) {
                continue;
            }

            $key = "invoice_codes:{$expense->id}";

            // Senza messaggio per il cliente: se e come avvisarlo lo decide una persona.
            $this->raise(
                AlertType::InvoiceCodes,
                $key,
                $clientId,
                sprintf(
                    'Pratica %s, fattura %s%s: %s',
                    $code,
                    $expense->invoice_number ?? '(senza numero)',
                    $expense->supplier === null ? '' : ' di '.$expense->supplier->name,
                    implode(' ', array_column($problems, 'text'))
                ),
                [
                    'tenant_id' => $tenantId,
                    'grant_application_id' => $application->id,
                    'assigned_to' => $application->owner_user_id,
                    'context' => ['expense_id' => $expense->id, 'codes' => array_column($problems, 'code')],
                ]
            );

            $keys[] = $key;
        }

        // --- Regole del bando, spese e pagamenti ---
        // Solo da quando l'ente ha concesso: prima il piano è un'ipotesi, e
        // segnalare una quota non rispettata su un'ipotesi è rumore.
        if ($application->status->isGranted()) {
            foreach ($this->compassAlerts($application, $clientId, $tenantId, $code) as $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Avvisi che derivano dalla bussola.
     *
     * @return array<int, string>
     */
    private function compassAlerts(
        GrantApplication $application,
        int $clientId,
        string $tenantId,
        string $code,
    ): array {
        $keys = [];
        $compass = $this->compass->forApplication($application);

        foreach ($compass['rules'] as $rule) {
            if ($rule['satisfied']) {
                continue;
            }

            $key = "grant_rule:{$application->id}:{$rule['rule_id']}";

            $this->raise(
                AlertType::GrantRuleViolated,
                $key,
                $clientId,
                sprintf('Pratica %s: %s %s', $code, $rule['message'], (string) $rule['detail']),
                [
                    'tenant_id' => $tenantId,
                    'grant_application_id' => $application->id,
                    'assigned_to' => $application->owner_user_id,
                    'severity' => $rule['blocks_progress'] ? RuleSeverity::Blocking : RuleSeverity::Warning,
                    'context' => $rule,
                ]
            );

            $keys[] = $key;
        }

        foreach ($compass['payments']['unpaid'] as $unpaid) {
            $key = "unpaid_invoice:{$unpaid['expense_id']}";

            $this->raise(
                AlertType::UnpaidInvoice,
                $key,
                $clientId,
                sprintf(
                    'Pratica %s: la fattura %s non risulta saldata (mancano %s EUR). '
                    .'Una fattura non pagata non si rendiconta.',
                    $code,
                    $unpaid['invoice_number'] ?? '(senza numero)',
                    number_format($unpaid['missing_amount'], 2, ',', '.')
                ),
                [
                    'tenant_id' => $tenantId,
                    'grant_application_id' => $application->id,
                    'assigned_to' => $application->owner_user_id,
                    'context' => $unpaid,
                ]
            );

            $keys[] = $key;
        }

        // Spese senza capitolo: non entrano nella bussola, e restare senza è
        // il modo più silenzioso di perdere un importo ammissibile.
        $unclassified = $application->expenses()
            ->whereNull('grant_expense_category_id')
            ->whereNot('status', ExpenseStatus::Scartata->value)
            ->count();

        if ($unclassified > 0) {
            $key = "expense_without_category:{$application->id}";

            $this->raise(
                AlertType::ExpenseWithoutCategory,
                $key,
                $clientId,
                sprintf(
                    'Pratica %s: %d spese senza capitolo. Non entrano nei totali della bussola.',
                    $code,
                    $unclassified
                ),
                [
                    'tenant_id' => $tenantId,
                    'grant_application_id' => $application->id,
                    'assigned_to' => $application->owner_user_id,
                    'context' => ['count' => $unclassified],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Sportelli in chiusura.
     *
     * Non dipendono da un cliente: l'avviso serve allo studio per decidere se
     * presentare domande prima della scadenza. Si attacca comunque a un
     * client_id perché la tabella lo richiede, quindi si genera per i clienti
     * con opportunità aperte su quel bando — in questa fase, per nessuno: le
     * opportunità arrivano con §3.9.
     *
     * @return array<int, string>
     */
    private function forPrograms(): array
    {
        $leadDays = (int) config('finanza.alerts.lead_days.program_window_closing', 15);
        $keys = [];

        foreach (GrantProgram::query()->deadlineToCheck()->cursor() as $program) {
            $key = $this->syncProgramDeadline($program);

            if ($key !== null) {
                $keys[] = $key;
            }
        }

        $withPhases = GrantProgram::query()
            ->with('documentRequirements')
            ->whereIn('id', GrantApplication::query()->whereHas('phases')->select('grant_program_id'));

        foreach ($withPhases->cursor() as $program) {
            $keys = [...$keys, ...$this->syncProgramPhases($program)];
        }

        foreach (GrantProgram::query()->whereHas('sources')->cursor() as $program) {
            array_push($keys, ...$this->syncProgramSources($program));
        }

        foreach (GrantProgram::query()->toValidate()->distinct()->pluck('tenant_id') as $tenantId) {
            $key = $this->syncProgramsToValidate((string) $tenantId);

            if ($key !== null) {
                $keys[] = $key;
            }
        }

        $closing = GrantProgram::query()
            ->where('is_active', true)
            ->withEffectiveStatus(GrantProgramStatus::Open)
            ->whereNotNull('window_closes_at')
            ->whereBetween('window_closes_at', [
                Carbon::today()->toDateString(),
                Carbon::today()->addDays($leadDays)->toDateString(),
            ])
            ->get();

        foreach ($closing as $program) {
            // Le pratiche non ancora presentate su quel bando: sono quelle
            // che rischiano di perdere la finestra.
            $applications = GrantApplication::query()
                ->where('grant_program_id', $program->id)
                ->whereIn('status', [
                    GrantApplicationStatus::Richiesta->value,
                    GrantApplicationStatus::ValutazionePreliminare->value,
                    GrantApplicationStatus::InPreparazione->value,
                ])
                ->get();

            foreach ($applications as $application) {
                $key = "program_window:{$application->id}";

                $this->raise(
                    AlertType::ProgramWindowClosing,
                    $key,
                    (int) $application->client_id,
                    sprintf(
                        'Lo sportello del bando %s chiude il %s e la pratica %s non è ancora presentata.',
                        $program->name,
                        $program->window_closes_at?->format('d/m/Y') ?? '',
                        $application->code ?? ('#'.$application->id)
                    ),
                    [
                        'tenant_id' => $application->tenant_id ?? 'default',
                        'grant_application_id' => $application->id,
                        'due_date' => $program->window_closes_at,
                        'assigned_to' => $application->owner_user_id,
                        'severity' => RuleSeverity::Blocking,
                        'context' => ['grant_program_id' => $program->id],
                    ]
                );

                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * «I documenti di questa fase sono da configurare»: uno per bando e fase.
     *
     * Nasce con la prima pratica che entra in una fase vuota e va a chi ha
     * lavorato per ultimo sul bando. Si chiude da solo appena la fase è pronta.
     *
     * @return array<int, string> le chiavi degli avvisi aperti
     */
    public function syncProgramPhases(GrantProgram $program): array
    {
        $keys = [];

        foreach ($program->documentPhases() as $phase) {
            $key = "program_phase:{$program->id}:{$phase->value}";
            $alerts = Alert::query()->where('dedupe_key', $key);

            $waiting = $phase === GrantPhase::Application || $program->isPhaseConfigured($phase) ? 0 : GrantApplication::query()
                ->where('grant_program_id', $program->id)
                ->whereNotIn('status', array_map(fn (GrantApplicationStatus $s): string => $s->value, GrantApplicationStatus::terminal()))
                ->whereHas('phases', fn ($query) => $query->where('phase', $phase->value))
                ->count();

            if ($waiting === 0) {
                $alerts->open()->update([
                    'status' => Alert::STATUS_RESOLVED,
                    'resolution_note' => 'Condizione rientrata: chiuso automaticamente.',
                    'resolved_at' => Carbon::now(),
                ]);

                continue;
            }

            $last = $alerts->latest('id')->first();

            // Chiuso da una persona: non rinasce ogni mattina.
            if ($last !== null && ! $last->isOpen() && $last->resolved_by !== null) {
                continue;
            }

            $this->raise(
                AlertType::ProgramPhaseToConfigure,
                $key,
                null,
                sprintf(
                    'Bando %s: i documenti della fase «%s» sono da configurare. %s.',
                    $program->name,
                    $phase->label(),
                    $waiting === 1 ? 'Una pratica li aspetta' : $waiting.' pratiche li aspettano'
                ),
                [
                    'tenant_id' => $program->tenant_id,
                    'grant_program_id' => $program->id,
                    'assigned_to' => $program->updated_by ?? $program->created_by,
                    'context' => ['phase' => $phase->value],
                ]
            );

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * «La scadenza di questo bando va verificata»: un avviso solo per bando.
     *
     * Interno e senza cliente. Se una persona l'ha già chiuso non rinasce ogni
     * mattina: il bando resta segnalato nel catalogo finché manca la data.
     *
     * @return string|null la chiave, se l'avviso è aperto
     */
    public function syncProgramDeadline(GrantProgram $program): ?string
    {
        $key = "program_deadline:{$program->id}";
        $alerts = Alert::query()->where('dedupe_key', $key);

        if (! $program->deadlineMissing()) {
            $alerts->open()->update([
                'status' => Alert::STATUS_RESOLVED,
                'resolution_note' => 'Condizione rientrata: chiuso automaticamente.',
                'resolved_at' => Carbon::now(),
            ]);

            return null;
        }

        $last = $alerts->latest('id')->first();

        if ($last !== null && ! $last->isOpen() && $last->resolved_by !== null) {
            return null;
        }

        $this->raise(
            AlertType::ProgramDeadlineUnverified,
            $key,
            null,
            sprintf('Bando %s: %s.', $program->name, match ($program->deadlineType()) {
                GrantDeadlineType::Conflicting => 'le fonti indicano scadenze diverse, va verificata quella giusta',
                default => 'non è stata trovata la scadenza, va cercata sulla fonte ufficiale',
            }),
            [
                'tenant_id' => $program->tenant_id,
                'grant_program_id' => $program->id,
            ]
        );

        return $key;
    }

    /**
     * Quello che dicono le fonti di un bando: possibile riapertura, e novità.
     *
     * Un avviso per tipo e per bando. Chiuso da una persona torna solo se le
     * fonti dicono qualcosa di nuovo: dieci letture uguali sono un avviso.
     *
     * @return array<int, string> le chiavi degli avvisi aperti
     */
    public function syncProgramSources(GrantProgram $program): array
    {
        $found = $this->sources->summary($program);
        $conflict = $found['conflict'] !== null;

        if ($program->sources_conflict !== $conflict) {
            // Diretto: non è una modifica del bando fatta da qualcuno.
            GrantProgram::query()->withoutGlobalScopes()->whereKey($program->id)->toBase()->update(['sources_conflict' => $conflict]);
            $program->sources_conflict = $conflict;
            $program->syncOriginalAttribute('sources_conflict');
        }

        $news = array_filter([
            $conflict ? 'Fonti discordanti: '.$found['conflict'] : null,
            ...$found['differences'],
            $found['changed'] === [] ? null : 'Novità su regole, dotazione, requisiti o documenti: '.implode(', ', $found['changed']),
        ]);

        return array_values(array_filter([
            $this->keepProgramAlert($program, AlertType::ProgramReopening, 'program_reopening', $found['reopenings'], $found['fingerprint']),
            $this->keepProgramAlert($program, AlertType::ProgramSourceDiffers, 'program_source', $news, $found['fingerprint']),
        ]));
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function keepProgramAlert(GrantProgram $program, AlertType $type, string $prefix, array $lines, string $fingerprint): ?string
    {
        $key = "{$prefix}:{$program->id}";
        $alerts = Alert::query()->withoutGlobalScopes()->where('dedupe_key', $key);

        if ($lines === []) {
            $alerts->open()->update([
                'status' => Alert::STATUS_RESOLVED,
                'resolution_note' => 'Condizione rientrata: chiuso automaticamente.',
                'resolved_at' => Carbon::now(),
            ]);

            return null;
        }

        $last = $alerts->latest('id')->first();

        if ($last !== null && ! $last->isOpen() && $last->resolved_by !== null
            && ($last->context['fingerprint'] ?? null) === $fingerprint) {
            return null;
        }

        $this->raise($type, $key, null, sprintf(
            '%s %s: %s.',
            $type === AlertType::ProgramReopening ? 'Possibile riapertura del bando' : 'Bando',
            $program->name,
            implode('. ', $lines)
        ), [
            'tenant_id' => $program->tenant_id,
            'grant_program_id' => $program->id,
            'context' => ['fingerprint' => $fingerprint],
        ]);

        return $key;
    }

    /**
     * «Ci sono bandi da validare»: un avviso solo per studio, non uno per bando.
     *
     * Lo vede chi ha il permesso «Valida bandi»; se non ce l'ha nessuno non
     * nasce. Chiuso da una persona, torna quando se ne aggiunge un altro.
     *
     * @return string|null la chiave, se l'avviso è aperto
     */
    public function syncProgramsToValidate(string $tenantId): ?string
    {
        $key = "programs_to_validate:{$tenantId}";
        $alerts = Alert::query()->withoutGlobalScopes()->where('dedupe_key', $key);

        $waiting = GrantProgram::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->toValidate()->orderByDesc('updated_at')->pluck('name', 'id');
        $someone = User::withoutTenancy()->where('tenant_id', $tenantId)->where('can_validate_grants', true)
            ->whereIn('role', UserRole::group('write'))->exists();

        if ($waiting->isEmpty() || ! $someone) {
            $alerts->open()->update([
                'status' => Alert::STATUS_RESOLVED,
                'resolution_note' => 'Condizione rientrata: chiuso automaticamente.',
                'resolved_at' => Carbon::now(),
            ]);

            return null;
        }

        $last = $alerts->latest('id')->first();

        if ($last !== null && ! $last->isOpen() && $last->resolved_by !== null
            && $waiting->keys()->diff($last->context['program_ids'] ?? [])->isEmpty()) {
            return null;
        }

        $names = $waiting->take(3)->map(fn (string $name): string => "«{$name}»")->implode(', ');
        $others = $waiting->count() - 3;

        $this->raise(
            AlertType::ProgramsToValidate,
            $key,
            null,
            ($waiting->count() === 1 ? 'Un bando da validare: ' : $waiting->count().' bandi da validare: ')
                .$names.($others > 0 ? ($others === 1 ? ' e un altro' : " e altri {$others}") : '').'.',
            [
                'tenant_id' => $tenantId,
                'context' => ['program_ids' => $waiting->keys()->all()],
            ]
        );

        return $key;
    }

    /**
     * «Ci sono documenti da riconoscere»: un avviso per chi ha portato i file.
     *
     * Chiuso da una persona, torna quando ne arrivano altri.
     *
     * @return list<string> le chiavi degli avvisi aperti
     */
    public function syncDocumentsToRecognize(string $tenantId): array
    {
        $waiting = DocumentIntakeFile::query()->withoutGlobalScopes()
            ->join('document_intakes', 'document_intakes.id', '=', 'document_intake_files.document_intake_id')
            ->where('document_intake_files.tenant_id', $tenantId)
            ->where('document_intake_files.status', DocumentIntakeFile::UNSURE)
            ->selectRaw('document_intakes.created_by as person, count(*) as files, max(document_intake_files.id) as last_file')
            ->groupBy('document_intakes.created_by')
            ->toBase()->get();
        $keys = [];

        foreach ($waiting as $row) {
            $key = "documents_to_recognize:{$tenantId}:".($row->person ?? 'studio');
            $last = Alert::query()->withoutGlobalScopes()->where('dedupe_key', $key)->latest('id')->first();

            if ($last !== null && ! $last->isOpen() && $last->resolved_by !== null
                && (int) $row->last_file <= (int) ($last->context['last_file'] ?? 0)) {
                continue;
            }

            $this->raise(
                AlertType::DocumentsToRecognize,
                $key,
                null,
                ((int) $row->files === 1 ? 'Un file da riconoscere' : $row->files.' file da riconoscere')
                    .': scegli azienda e tipo di documento, poi conferma.',
                ['tenant_id' => $tenantId, 'assigned_to' => $row->person, 'context' => ['last_file' => (int) $row->last_file]]
            );
            $keys[] = $key;
        }

        Alert::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', AlertType::DocumentsToRecognize->value)
            ->whereNotIn('dedupe_key', $keys)
            ->open()
            ->update([
                'status' => Alert::STATUS_RESOLVED,
                'resolution_note' => 'Condizione rientrata: chiuso automaticamente.',
                'resolved_at' => Carbon::now(),
            ]);

        return $keys;
    }

    // ------------------------------------------------------------------
    // Gestione
    // ------------------------------------------------------------------

    public function take(Alert $alert, User $actor): Alert
    {
        $alert->update([
            'status' => Alert::STATUS_TAKEN,
            'assigned_to' => $actor->id,
        ]);

        return $alert->refresh();
    }

    public function resolve(Alert $alert, User $actor, ?string $note = null): Alert
    {
        $alert->update([
            'status' => Alert::STATUS_RESOLVED,
            'resolution_note' => $note,
            'resolved_by' => $actor->id,
            'resolved_at' => Carbon::now(),
        ]);

        return $alert->refresh();
    }

    /**
     * Ignora un avviso.
     *
     * La motivazione è OBBLIGATORIA: un avviso ignorato senza spiegazione
     * ricomparirà domani con la stessa faccia, e chi lo trova non saprà che
     * era già stato valutato.
     */
    public function ignore(Alert $alert, User $actor, string $reason): Alert
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RuntimeException(
                'Indica perché l\'avviso si può ignorare: senza, chi lo ritrova non sa che è già stato valutato.'
            );
        }

        $alert->update([
            'status' => Alert::STATUS_IGNORED,
            'resolution_note' => $reason,
            'resolved_by' => $actor->id,
            'resolved_at' => Carbon::now(),
        ]);

        return $alert->refresh();
    }
}
