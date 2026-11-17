<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Jobs\ImportFromNotionJob;
use App\Jobs\SyncToNotion;
use App\Models\ActionPlan;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientNote;
use App\Models\GrantApplication;
use App\Models\NotionImportLog;
use App\Models\NotionSyncLink;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Integrations\Notion\NotionConnector;
use App\Services\Integrations\Notion\NotionSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pagina Integrazioni: stato di Notion, prove di connessione, errori.
 *
 * Esiste per una ragione sola: **una sincronizzazione che fallisce in
 * silenzio è peggio di una che non esiste**, perché si continua a guardare un
 * Notion fermo credendolo aggiornato. Qui gli errori si vedono, si capisce
 * cosa fare, e si riprova.
 *
 * Il token non viene mai mostrato per intero: `SettingsManager` lo conserva
 * cifrato e ne restituisce solo le ultime cifre.
 */
class IntegrationsController extends Controller
{
    public function __construct(
        private readonly NotionConnector $notion,
        private readonly NotionSyncService $sync,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('manageSettings', User::class);

        return Inertia::render('Settings/Integrations', [
            'notion' => [
                'enabled' => (bool) config('notion.enabled', false),
                'configured' => $this->notion->isConfigured(),
                'version' => (string) config('notion.version'),

                /*
                 * Quali destinazioni sono configurate.
                 *
                 * Un ID vuoto non è un errore: è il modo di sincronizzare
                 * solo ciò che serve. Chi usa Notion per l'agenda e non per
                 * il CRM imposta solo scadenze e azioni.
                 */
                'databases' => collect([
                    'applications' => 'Pratiche',
                    'deadlines' => 'Scadenze e avvisi',
                    'actions' => 'Azioni del piano',
                    'clients' => 'Clienti',
                    'meeting_notes' => 'Note riunione (in entrata)',
                    'crm' => 'CRM (in entrata)',
                ])->map(fn (string $label, string $key): array => [
                    'key' => $key,
                    'label' => $label,
                    'configured' => $this->sync->databaseFor($key) !== null,
                ])->values()->all(),
            ],

            // I clienti con la sincronizzazione attiva: è il dato che dice
            // quali dati stanno davvero uscendo.
            'syncedClients' => Client::query()
                ->where('notion_sync_enabled', true)
                ->orderBy('company_name')
                ->get(['id', 'company_name'])
                ->map(fn (Client $client): array => [
                    'id' => $client->id,
                    'company_name' => $client->company_name,
                ])
                ->values()
                ->all(),

            'stats' => [
                'linked' => NotionSyncLink::query()->whereNotNull('notion_page_id')->count(),
                'failing' => NotionSyncLink::query()->failing()->count(),
                'last_synced_at' => NotionSyncLink::query()
                    ->whereNotNull('last_synced_at')
                    ->max('last_synced_at'),
            ],

            // Gli errori, con il nome del record: «pratica PRA-012» dice
            // dove guardare, «syncable_id 47» no.
            'errors' => NotionSyncLink::query()
                ->failing()
                ->with('syncable')
                ->orderByDesc('failures')
                ->limit(30)
                ->get()
                ->map(fn (NotionSyncLink $link): array => [
                    'id' => $link->id,
                    'target' => $link->target,
                    'subject' => $this->describe($link),
                    'error' => $link->last_error,
                    'failures' => $link->failures,
                    'blocked' => $link->isBlocked(),
                    'last_synced_at' => $link->last_synced_at?->toDateTimeString(),
                ])
                ->values()
                ->all(),

            /*
             * In entrata.
             *
             * Le righe che chiedono una decisione vengono prima: «gia'
             * allineato» non chiede niente a nessuno, e metterle insieme
             * nasconderebbe le tre che contano fra duecento che non contano.
             */
            'inbound' => [
                'last_run_at' => NotionImportLog::query()->max('imported_at'),

                'attention' => NotionImportLog::query()
                    ->needsAttention()
                    ->with('client:id,company_name')
                    ->orderByDesc('imported_at')
                    ->limit(50)
                    ->get()
                    ->map(fn (NotionImportLog $log): array => [
                        'id' => $log->id,
                        'target' => $log->target === NotionImportLog::TARGET_CRM
                            ? 'Anagrafiche'
                            : 'Note riunione',
                        'outcome' => $log->outcomeLabel(),
                        'is_difference' => $log->outcome === NotionImportLog::OUTCOME_DIFFERENCES,
                        'subject' => $log->subject,
                        'detail' => $log->detail,
                        'client_id' => $log->client_id,
                        'client_name' => $log->client?->company_name,
                        'imported_at' => $log->imported_at->toDateTimeString(),
                    ])
                    ->values()
                    ->all(),

                'counts' => [
                    'notes_imported' => ClientNote::query()->fromNotion()->count(),
                    'attention' => NotionImportLog::query()->needsAttention()->count(),
                ],
            ],

            'testResult' => $request->session()->get('notion_test'),
        ]);
    }

    /**
     * Prova la connessione.
     *
     * Scoprire che il token è sbagliato quando la prima sincronizzazione
     * notturna fallisce in silenzio è il modo peggiore.
     */
    public function testConnection(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        return back()->with('notion_test', $this->notion->testConnection());
    }

    /**
     * Prova un singolo database.
     *
     * Il caso più comune in assoluto è il database non condiviso con
     * l'integrazione: in Notion un'integrazione vede solo le pagine che le
     * sono state condivise esplicitamente, e un database creato dopo non lo
     * è. Il messaggio dice cosa fare.
     */
    public function testDatabase(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $validated = $request->validate([
            'target' => ['required', Rule::in([
                'applications', 'deadlines', 'actions', 'clients', 'meeting_notes', 'crm',
            ])],
        ]);

        $databaseId = $this->sync->databaseFor($validated['target']);

        if ($databaseId === null) {
            return back()->with('notion_test', [
                'ok' => false,
                'message' => 'Nessun ID configurato per questa destinazione.',
            ]);
        }

        return back()->with('notion_test', $this->notion->testDatabase($databaseId));
    }

    /**
     * Riprova i collegamenti in errore.
     *
     * Azzera il contatore dei fallimenti, così quelli bloccati ripartono:
     * dopo cinque errori la sincronizzazione automatica si ferma, e questo è
     * il pulsante che la riattiva quando il problema è stato risolto.
     */
    public function retryFailed(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $reimpostati = NotionSyncLink::query()->failing()->update([
            'failures' => 0,
            'last_error' => null,
            // Si azzera anche l'hash: il contenuto non è cambiato, ma la
            // scrittura non è mai arrivata, e senza questo risulterebbe già
            // sincronizzato.
            'content_hash' => null,
        ]);

        return back()->with(
            'success',
            $reimpostati === 0
                ? 'Nessun errore da riprovare.'
                : sprintf(
                    '%d collegamenti rimessi in coda: verranno riscritti al prossimo '
                    .'riallineamento, o subito con «Sincronizza adesso».',
                    $reimpostati
                )
        );
    }

    /**
     * Accoda una sincronizzazione completa.
     */
    public function syncNow(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        if (! $this->sync->isEnabled()) {
            return back()->with('error', 'Integrazione non attiva o token non configurato.');
        }

        $clienti = Client::query()->where('notion_sync_enabled', true)->get();

        if ($clienti->isEmpty()) {
            return back()->with(
                'error',
                'Nessun cliente con la sincronizzazione attiva: si abilita dalla scheda azienda.'
            );
        }

        $accodati = 0;

        foreach ($clienti as $client) {
            SyncToNotion::queueFor(NotionSyncLink::TARGET_CLIENTS, $client->id);
            $accodati++;

            foreach ($client->grantApplications as $application) {
                SyncToNotion::queueFor(NotionSyncLink::TARGET_APPLICATIONS, $application->id);
                $accodati++;
            }
        }

        return back()->with('success', sprintf(
            '%d sincronizzazioni accodate per %d aziende. Scadenze e azioni vengono '
            .'riallineate dal comando notturno.',
            $accodati,
            $clienti->count()
        ));
    }

    /**
     * Avvia l'import da Notion.
     *
     * In coda e non in sincrono: un database con duecento righe vuol dire
     * duecento richieste a tre al secondo, cioe' oltre un minuto. L'esito non
     * si perde, finisce nel registro qui sotto.
     */
    public function importNow(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        if (! $this->sync->isEnabled()) {
            return back()->with('error', 'Integrazione non attiva o token non configurato.');
        }

        $configurati = collect([
            NotionImportLog::TARGET_MEETING_NOTES,
            NotionImportLog::TARGET_CRM,
        ])->filter(fn (string $target): bool => $this->sync->databaseFor($target) !== null);

        if ($configurati->isEmpty()) {
            return back()->with(
                'error',
                'Nessun database in entrata configurato: imposta l\'ID delle note '
                .'riunione o del CRM in Configurazioni → Notion.'
            );
        }

        ImportFromNotionJob::dispatch();

        return back()->with('success', sprintf(
            'Import avviato in coda per %s. L\'esito, incluse le righe non importate '
            .'e le differenze non applicate, comparirà qui sotto.',
            $configurati->implode(', ')
        ));
    }

    /**
     * Attiva o spegne la sincronizzazione per un cliente.
     *
     * Spegnendola si **archiviano** le pagine già create: lasciarle là
     * significherebbe che spegnere il consenso non fa niente di visibile, e
     * chi lo spegne crede che i dati siano stati ritirati.
     *
     * Le pagine si archiviano, non si eliminano: una pagina cancellata porta
     * via i commenti e i collegamenti che qualcuno ci ha messo dentro, e
     * quelli non sono nostri.
     */
    public function toggleClient(Request $request, Client $client): RedirectResponse
    {
        $this->authorize('update', $client);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $attiva = (bool) $validated['enabled'];

        $client->update(['notion_sync_enabled' => $attiva]);

        $this->audit->log(
            action: AuditAction::SettingsUpdated,
            subject: $client,
            meta: [
                'integrazione' => 'notion',
                'sincronizzazione' => $attiva ? 'attivata' : 'disattivata',
                'azienda' => $client->company_name,
            ],
            actor: $request->user(),
            clientId: $client->id,
        );

        if ($attiva) {
            SyncToNotion::queueFor(NotionSyncLink::TARGET_CLIENTS, $client->id);

            foreach ($client->grantApplications as $application) {
                SyncToNotion::queueFor(NotionSyncLink::TARGET_APPLICATIONS, $application->id);
            }

            return back()->with(
                'success',
                'Sincronizzazione attivata: su Notion andranno metadati e link, '
                .'mai documenti o dati di bilancio.'
            );
        }

        $archiviate = $this->sync->archiveClient($client);

        return back()->with('success', sprintf(
            'Sincronizzazione disattivata. %d pagine archiviate su Notion.',
            $archiviate
        ));
    }

    /**
     * Descrive il record collegato, per l'elenco degli errori.
     */
    private function describe(NotionSyncLink $link): string
    {
        $model = $link->syncable;

        if ($model === null) {
            return 'Record eliminato';
        }

        return match (true) {
            $model instanceof GrantApplication => 'Pratica '.$model->code,
            $model instanceof Client => $model->company_name,
            $model instanceof ActionPlan => 'Azione: '.$model->title,
            $model instanceof Alert => 'Avviso: '.mb_substr((string) $model->staff_message, 0, 60),
            default => class_basename($model).' #'.$model->getKey(),
        };
    }
}
