<?php

namespace App\Services\Notifications;

use App\Enums\ClientNotificationType;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\DocumentRequest;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Unico punto da cui nasce una notifica per il cliente.
 *
 * Unico di proposito: la regola che conta — **il cliente non vede nulla che
 * una persona non abbia scritto per lui** — si può garantire solo se esiste un
 * solo posto in cui il testo viene composto. Sparso in sei controller, prima o
 * poi uno interpola un campo interno nel messaggio.
 *
 * Tre proprietà, tutte e tre necessarie.
 *
 * **Idempotenza.** `dedupe_key` + destinatario sono unici. Il comando degli
 * avvisi gira ogni mattina: senza la chiave, dopo un mese la campanella
 * mostrerebbe trenta volte «manca la visura» e il cliente smetterebbe di
 * aprirla.
 *
 * **Fan-out per destinatario.** Una riga per utente, non una riga per evento:
 * `read_at` è un fatto di quella persona.
 *
 * **Non solleva mai.** Una notifica che non si salva non deve far fallire la
 * transizione di una pratica o il caricamento di un documento. L'operazione
 * che il cliente o l'operatore stava facendo vale più della notifica.
 */
class ClientNotifier
{
    /**
     * Crea una notifica per tutti gli utenti dell'azienda.
     *
     * @param  array{alert_id?: int|null, application_id?: int|null, route?: string|null, parameter?: int|null, digested?: bool}  $context
     * @return int quante notifiche sono state create (0 se già esistevano)
     */
    public function notify(
        Client $client,
        ClientNotificationType $type,
        string $title,
        string $body,
        string $dedupeKey,
        array $context = [],
    ): int {
        $recipients = $this->recipients($client);

        // Chi ha disattivato gli avvisi sui bandi non ne riceve, da qualunque parte arrivino.
        if ($type === ClientNotificationType::Opportunita) {
            $recipients = $recipients->where('grant_notices_enabled', true);
        }

        if ($recipients->isEmpty()) {
            // Nessun utente cliente abilitato: non è un errore. Molte
            // aziende sono seguite senza che nessuno entri in piattaforma.
            return 0;
        }

        $created = 0;

        foreach ($recipients as $user) {
            $notification = ClientNotification::query()->firstOrCreate(
                [
                    'dedupe_key' => $dedupeKey,
                    'user_id' => $user->id,
                ],
                [
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'client_id' => $client->id,
                    'alert_id' => $context['alert_id'] ?? null,
                    'grant_application_id' => $context['application_id'] ?? null,
                    'type' => $type->value,
                    'title' => $title,
                    'body' => $body,
                    'action_route' => $context['route'] ?? null,
                    'action_parameter' => $context['parameter'] ?? null,

                    // Solo in piattaforma: come se il riepilogo email l'avesse già detto.
                    'digested_at' => ($context['digested'] ?? false) ? now() : null,
                ]
            );

            if ($notification->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Allinea le notifiche agli avvisi aperti con un messaggio per il cliente.
     *
     * Le notifiche NON sono un secondo motore di regole: le scadenze, i
     * documenti mancanti e le violazioni delle regole le calcola già
     * `AlertEngine`. Duplicare quella logica qui vorrebbe dire averne due
     * versioni che col tempo dicono cose diverse, e il cliente vedrebbe la
     * versione sbagliata.
     *
     * Chiuso l'avviso, la notifica si segna come letta: un cliente che ha
     * mandato la visura non deve trovare ancora «manca la visura».
     *
     * @return array{created: int, closed: int}
     */
    public function syncFromAlerts(?int $clientId = null): array
    {
        $alerts = Alert::query()
            ->whereNotNull('client_message')
            ->whereIn('status', [Alert::STATUS_OPEN, Alert::STATUS_TAKEN])
            ->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))
            ->with('client')
            ->get();

        $created = 0;

        foreach ($alerts as $alert) {
            if ($alert->client === null) {
                continue;
            }

            /*
             * Una scadenza si ricorda a più intervalli: una chiave per ognuno.
             *
             * La chiave è del documento e non dell'avviso, così un avviso chiuso
             * a mano e riaperto la mattina dopo non ripete il promemoria.
             */
            $reminder = $alert->context['reminder_key'] ?? null;

            // I promemoria già mandati quando ce n'era uno solo per avviso.
            if ($reminder !== null && ($alert->context['reminder_first'] ?? false)
                && ClientNotification::query()->where('dedupe_key', 'alert:'.$alert->id)->exists()) {
                continue;
            }

            $created += $this->notify(
                client: $alert->client,
                type: $alert->severity->blocksProgress()
                    ? ClientNotificationType::AzioneRichiesta
                    : ClientNotificationType::Scadenza,
                title: $alert->type->label(),
                // Il testo è quello che un operatore ha scritto per lui.
                // `staff_message` non entra qui in nessun caso.
                body: $alert->client_message,
                dedupeKey: $reminder ?? 'alert:'.$alert->id,
                context: [
                    'alert_id' => $alert->id,
                    'application_id' => $alert->grant_application_id,
                    'route' => $alert->grant_application_id === null
                        ? 'client-area.documents.index'
                        : 'client-area.applications.show',
                    'parameter' => $alert->grant_application_id,
                ],
            );
        }

        $closed = $this->closeNotificationsOfResolvedAlerts($clientId);

        return ['created' => $created, 'closed' => $closed];
    }

    /**
     * Segna come lette le notifiche il cui avviso non è più aperto.
     */
    private function closeNotificationsOfResolvedAlerts(?int $clientId = null): int
    {
        return ClientNotification::query()
            ->unread()
            ->whereNotNull('alert_id')
            ->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))
            ->whereHas(
                'alert',
                fn ($query) => $query->whereNotIn(
                    'status',
                    [Alert::STATUS_OPEN, Alert::STATUS_TAKEN]
                )
            )
            ->update(['read_at' => now()]);
    }

    /**
     * Sollecita un documento chiesto e non arrivato.
     *
     * Ogni sollecito è una notifica nuova: con la chiave dell'avviso il secondo
     * e i successivi si perdevano, e il registro contava solleciti che il
     * cliente non aveva mai ricevuto. Il primo fa eccezione se l'avviso della
     * stessa mattina gliel'ha già detto.
     */
    public function documentReminder(DocumentRequest $request): int
    {
        if ($request->client === null) {
            return 0;
        }

        $alert = Alert::query()
            ->where('dedupe_key', 'document_request_overdue:'.$request->id)
            ->whereIn('status', [Alert::STATUS_OPEN, Alert::STATUS_TAKEN])
            ->first();

        if ($request->reminder_count === 0
            && $alert !== null
            && ClientNotification::query()->where('dedupe_key', 'alert:'.$alert->id)->exists()) {
            return 0;
        }

        return $this->notify(
            client: $request->client,
            type: ClientNotificationType::AzioneRichiesta,
            title: 'Aspettiamo un documento',
            body: sprintf(
                'Ci serve ancora: %s. Ve l\'abbiamo chiesto il %s.',
                $request->title,
                $request->requested_at?->format('d/m/Y') ?? ''
            ),
            dedupeKey: sprintf('document-reminder:%d:%d', $request->id, $request->reminder_count + 1),
            context: [
                // Con l'avviso collegato, quando il documento arriva si chiude
                // anche il sollecito.
                'alert_id' => $alert?->id,
                'application_id' => $request->grant_application_id,
                'route' => $request->grant_application_id === null
                    ? 'client-area.documents.index'
                    : 'client-area.applications.show',
                'parameter' => $request->grant_application_id,
            ],
        );
    }

    /**
     * In fattura manca il CUP o il CIG, o è sbagliato: lo dice una persona, quando vuole.
     *
     * @param  list<array{code: string, problem: string, text: string}>  $problems
     */
    public function invoiceCodes(Expense $expense, Client $client, array $problems, bool $email, ?string $text = null): int
    {
        return $this->notify(
            client: $client,
            type: ClientNotificationType::AzioneRichiesta,
            title: 'Una fattura da sistemare',
            body: filled($text) ? trim($text) : $this->invoiceCodesText($expense, $problems),
            dedupeKey: sprintf('invoice-codes:%d:%s', $expense->id, substr(sha1((string) json_encode($problems)), 0, 12)),
            context: [
                'application_id' => $expense->grant_application_id,
                'route' => 'client-area.applications.show',
                'parameter' => $expense->grant_application_id,
                'digested' => ! $email,
            ],
        );
    }

    /**
     * Il testo proposto a chi avvisa: si può correggere prima di inviare.
     *
     * @param  list<array{code: string, problem: string, text: string}>  $problems
     */
    public function invoiceCodesText(Expense $expense, array $problems): string
    {
        $what = array_map(fn (array $problem): string => $problem['problem'] === 'missing'
            ? "manca il {$problem['code']}"
            : "il {$problem['code']} non è quello giusto", $problems);

        return sprintf(
            'Sulla fattura %s%s %s. Chiedete al fornitore come correggerla e fateci avere la nuova versione. Se avete dubbi, scriveteci.',
            $expense->invoice_number === null ? 'del '.$expense->invoice_date?->format('d/m/Y') : 'n. '.$expense->invoice_number,
            $expense->supplier === null ? '' : ' di '.$expense->supplier->name,
            implode(' e ', $what)
        );
    }

    /**
     * La pratica è cambiata.
     *
     * Non per ogni stato: solo per quelli che il cliente riconosce. «In
     * istruttoria» → «valutazione preliminare» è movimento interno, e
     * notificarlo insegna a ignorare le notifiche.
     */
    public function applicationStatusChanged(GrantApplication $application, bool $email = true, ?string $text = null): int
    {
        if ($application->client === null) {
            return 0;
        }

        if (! $application->status->isClientFacingMilestone()) {
            return 0;
        }

        return $this->notify(
            client: $application->client,
            type: ClientNotificationType::PraticaAggiornata,
            title: $application->status->clientLabel(),
            body: filled($text) ? trim($text) : $application->status->clientDescription(),
            dedupeKey: sprintf('application:%d:status:%s', $application->id, $application->status->value),
            context: [
                'application_id' => $application->id,
                'route' => 'client-area.applications.show',
                'parameter' => $application->id,
                'digested' => ! $email,
            ],
        );
    }

    /**
     * Un bando è stato proposto al cliente.
     */
    public function opportunitySent(Client $client, int $opportunityId, string $programName, bool $email = true, ?array $news = null): int
    {
        if ($news !== null) {
            return $this->notify(
                client: $client,
                type: ClientNotificationType::Opportunita,
                title: 'Novità su un bando',
                body: "{$programName}: {$news['text']} Trovate i dettagli nella home e due bottoni per dirci se vi interessa.",
                // La novità è un fatto a sé: la chiave di prima la nasconderebbe.
                dedupeKey: "opportunity:{$opportunityId}:novita:{$news['id']}",
                context: ['route' => 'client-area.index', 'digested' => ! $email],
            );
        }

        return $this->notify(
            client: $client,
            type: ClientNotificationType::Opportunita,
            title: 'Un bando da valutare',
            body: sprintf(
                'Abbiamo trovato un bando che potrebbe interessarvi: %s. '
                .'Trovate la spiegazione nella home e due bottoni per dirci se vi interessa.',
                $programName
            ),
            dedupeKey: 'opportunity:'.$opportunityId,
            context: ['route' => 'client-area.index', 'digested' => ! $email],
        );
    }

    /**
     * Esito della verifica di un documento.
     *
     * Il rifiuto porta il motivo: senza, il cliente ricarica lo stesso file e
     * nessuno dei due capisce perché.
     */
    public function documentVerdict(
        Client $client,
        int $documentId,
        string $documentTitle,
        bool $accepted,
        ?string $reason = null,
        bool $email = true,
    ): int {
        $body = $accepted
            ? sprintf('Il documento «%s» è a posto: non serve fare altro.', $documentTitle)
            : sprintf(
                'Il documento «%s» va sostituito.%s',
                $documentTitle,
                $reason === null ? '' : ' '.$reason
            );

        return $this->notify(
            client: $client,
            type: ClientNotificationType::EsitoDocumento,
            title: $accepted ? 'Documento accettato' : 'Documento da sostituire',
            body: $body,
            dedupeKey: sprintf('document:%d:%s', $documentId, $accepted ? 'ok' : 'ko'),
            context: ['route' => 'client-area.documents.index', 'digested' => ! $email],
        );
    }

    /**
     * Un messaggio scritto a mano da un operatore.
     *
     * `$dedupeKey` lo passa il chiamante perché un messaggio libero non ha
     * una chiave naturale: due messaggi diversi lo stesso giorno sono due
     * notifiche.
     */
    public function message(Client $client, string $title, string $body, string $dedupeKey): int
    {
        return $this->notify(
            client: $client,
            type: ClientNotificationType::Messaggio,
            title: $title,
            body: $body,
            dedupeKey: $dedupeKey,
            context: ['route' => 'client-area.index'],
        );
    }

    /**
     * Segna come letta una notifica dell'utente.
     */
    public function markRead(User $user, int $notificationId): void
    {
        ClientNotification::query()
            ->forUser($user)
            ->whereKey($notificationId)
            ->update(['read_at' => now()]);
    }

    public function markAllRead(User $user): int
    {
        return ClientNotification::query()
            ->forUser($user)
            ->unread()
            ->update(['read_at' => now()]);
    }

    public function unreadCountFor(User $user): int
    {
        if (! $user->isClientUser() || $user->client_id === null) {
            return 0;
        }

        return ClientNotification::query()->forUser($user)->unread()->count();
    }

    /**
     * Quante non lette ha l'utente in ciascuna delle sue aziende.
     *
     * @return array<int, int> per id azienda; chi non compare ne ha zero
     */
    public function unreadCountsByCompany(User $user): array
    {
        return ClientNotification::query()
            ->forAllCompaniesOf($user)
            ->unread()
            ->selectRaw('client_id, count(*) as totale')
            ->groupBy('client_id')
            ->pluck('totale', 'client_id')
            ->map(fn ($totale): int => (int) $totale)
            ->all();
    }

    /**
     * Gli utenti cliente abilitati di un'azienda.
     *
     * Solo chi ha un ruolo: un utente creato e non ancora abilitato non entra
     * in piattaforma, e riempirgli la campanella non serve a nessuno.
     *
     * @return Collection<int, User>
     */
    private function recipients(Client $client): Collection
    {
        return User::query()
            ->whereHas('companies', fn ($query) => $query->whereKey($client->id))
            ->where('role', UserRole::Client->value)
            ->get();
    }

    /**
     * Quante persone entrano nell'area di ogni azienda, e quante vogliono gli
     * avvisi sui bandi.
     *
     * @param  array<int, int>  $clientIds
     * @return array<int, array{0: int, 1: int}>
     */
    public function grantAudience(array $clientIds): array
    {
        $audience = [];

        $people = User::query()
            ->where('role', UserRole::Client->value)
            ->whereHas('companies', fn ($query) => $query->whereKey($clientIds))
            ->with('companies:id')
            ->get();

        foreach ($people as $person) {
            foreach ($person->companies as $company) {
                [$all, $listening] = $audience[$company->id] ?? [0, 0];
                $audience[$company->id] = [$all + 1, $listening + ($person->grant_notices_enabled ? 1 : 0)];
            }
        }

        return $audience;
    }

    /**
     * Elimina le notifiche di un'azienda. Serve solo ai test e alla pulizia.
     */
    public function purgeFor(Client $client): int
    {
        return DB::table('client_notifications')->where('client_id', $client->id)->delete();
    }
}
