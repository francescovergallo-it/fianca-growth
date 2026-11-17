<?php

namespace App\Services\Integrations\Notion;

use App\Models\ActionPlan;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\NotionSyncLink;
use App\Services\Grants\CompassService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Traduce i record di FIANCA in pagine di Notion.
 *
 * **FIANCA Growth resta la fonte di verità.** La direzione è in uscita: su
 * Notion si scrivono metadati operativi e link.
 *
 * Cosa NON esce, mai
 * ------------------
 * File e documenti, fatture, bilanci, dati personali di soci o dipendenti,
 * analisi AI, note interne. Non è una dimenticanza da colmare: Notion è un
 * servizio di terze parti su cui non abbiamo controllo di accesso per
 * cliente, e il consenso che i clienti hanno dato riguarda il trattamento
 * nello studio.
 *
 * Quello che esce sono **metadati e un link**: chi vuole il dato apre FIANCA,
 * dove l'accesso è registrato.
 *
 * Il consenso è per cliente
 * -------------------------
 * `clients.notion_sync_enabled`, **spento per default**. I dati di un'azienda
 * non escono verso un servizio esterno perché qualcuno ha attivato
 * un'integrazione, ma perché per quell'azienda si è deciso di farlo.
 *
 * Idempotenza
 * -----------
 * Ogni record ha una riga in `notion_sync_links` con l'id della pagina e un
 * hash del contenuto inviato. Se l'hash non cambia non si riscrive; se la
 * pagina esiste si aggiorna. Senza, il riallineamento notturno duplicherebbe
 * tutto.
 */
class NotionSyncService
{
    public function __construct(
        private readonly NotionConnector $notion,
        private readonly CompassService $compass,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('notion.enabled', false) && $this->notion->isConfigured();
    }

    /**
     * Il database configurato per una destinazione, o null.
     */
    public function databaseFor(string $target): ?string
    {
        $id = config('notion.databases.'.$target);

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    // ------------------------------------------------------------------
    // Pratiche
    // ------------------------------------------------------------------

    /**
     * Sincronizza una pratica.
     *
     * @return bool vero se qualcosa è stato scritto
     */
    public function syncApplication(GrantApplication $application): bool
    {
        if (! $this->maySync($application->client)) {
            return false;
        }

        $database = $this->databaseFor(NotionSyncLink::TARGET_APPLICATIONS);

        if ($database === null) {
            return false;
        }

        $application->loadMissing(['client:id,company_name', 'program:id,name', 'owner:id,name']);

        $compass = $this->compass->forApplication($application);
        $totals = $compass['totals'] ?? [];
        $planned = (float) ($totals['planned'] ?? 0);
        $spent = (float) ($totals['confirmed'] ?? 0) + (float) ($totals['pending'] ?? 0);

        $map = (array) config('notion.properties.applications');

        $properties = $this->properties($map, [
            'title' => $this->title($application->program->name ?? $application->code),
            'client' => $this->richText($application->client->company_name ?? ''),
            'program' => $this->richText($application->program->name ?? ''),
            'status' => $this->select($application->status->label()),
            'owner' => $this->richText($application->owner->name ?? ''),
            'next_deadline' => $this->date($this->nextDeadline($application)),
            'spent_percent' => $this->number(
                $planned > 0 ? round($spent / $planned * 100, 1) : null
            ),
            'granted_amount' => $this->number($application->granted_aid_amount),
            'link' => $this->url($this->link('grant-applications.show', $application->id)),
        ]);

        return $this->push($application, NotionSyncLink::TARGET_APPLICATIONS, $database, $properties);
    }

    // ------------------------------------------------------------------
    // Scadenze e avvisi
    // ------------------------------------------------------------------

    /**
     * Sincronizza un avviso come scadenza.
     *
     * Esce `staff_message`, che è testo scritto dallo studio per lo studio:
     * su Notion ci va solo chi fa parte dello studio. Se un giorno il
     * database Notion venisse condiviso con qualcun altro, questa riga va
     * rivista — ed è il motivo per cui è scritto qui.
     */
    public function syncAlert(Alert $alert): bool
    {
        if (! $this->maySync($alert->client)) {
            return false;
        }

        $database = $this->databaseFor(NotionSyncLink::TARGET_DEADLINES);

        if ($database === null) {
            return false;
        }

        $alert->loadMissing(['client:id,company_name']);

        $map = (array) config('notion.properties.deadlines');

        $properties = $this->properties($map, [
            'title' => $this->title($alert->staff_message),
            'client' => $this->richText($alert->client->company_name ?? ''),
            'date' => $this->date($alert->due_date?->toDateString()),
            'kind' => $this->select($alert->type->label()),
            'severity' => $this->select($alert->severity->label()),
            'link' => $this->url($this->link('alerts.index')),
        ]);

        return $this->push($alert, NotionSyncLink::TARGET_DEADLINES, $database, $properties);
    }

    // ------------------------------------------------------------------
    // Azioni del piano
    // ------------------------------------------------------------------

    public function syncAction(ActionPlan $action): bool
    {
        $action->loadMissing(['project:id,name,client_id', 'project.client:id,company_name,notion_sync_enabled']);

        if (! $this->maySync($action->project?->client)) {
            return false;
        }

        $database = $this->databaseFor(NotionSyncLink::TARGET_ACTIONS);

        if ($database === null) {
            return false;
        }

        $map = (array) config('notion.properties.actions');

        $properties = $this->properties($map, [
            'title' => $this->title($action->title),
            'client' => $this->richText($action->project->client->company_name ?? ''),
            'project' => $this->richText($action->project->name ?? ''),
            'status' => $this->select($this->actionStatusLabel($action->status)),
            'due_date' => $this->date($action->due_date?->toDateString()),
            'responsible' => $this->richText((string) $action->responsible),
            'progress' => $this->number($action->progress_percentage),
            'link' => $this->url($this->link('projects.actions-board', $action->project_id)),
        ]);

        return $this->push($action, NotionSyncLink::TARGET_ACTIONS, $database, $properties);
    }

    // ------------------------------------------------------------------
    // Clienti (anagrafica essenziale)
    // ------------------------------------------------------------------

    /**
     * Sincronizza l'anagrafica essenziale di un cliente.
     *
     * Solo nome, provincia, ATECO, dimensione e numero di pratiche aperte.
     * Niente partita IVA, niente indirizzo, niente contatti: su Notion non
     * serve a nulla e sarebbe un elenco di aziende con i loro dati su un
     * servizio di terze parti.
     */
    public function syncClient(Client $client): bool
    {
        if (! $this->maySync($client)) {
            return false;
        }

        $database = $this->databaseFor(NotionSyncLink::TARGET_CLIENTS);

        if ($database === null) {
            return false;
        }

        $map = (array) config('notion.properties.clients');

        $properties = $this->properties($map, [
            'title' => $this->title($client->company_name),
            'province' => $this->select($client->province),
            'ateco' => $this->richText((string) $client->ateco_code),
            'size' => $this->select($client->company_size),
            'open_applications' => $this->number(
                $client->grantApplications()->open()->count()
            ),
            'link' => $this->url($this->link('clients.show', $client->id)),
        ]);

        return $this->push($client, NotionSyncLink::TARGET_CLIENTS, $database, $properties);
    }

    // ------------------------------------------------------------------
    // Il meccanismo
    // ------------------------------------------------------------------

    /**
     * Si può sincronizzare questo cliente?
     *
     * Tre condizioni, tutte necessarie: integrazione attiva, token
     * configurato, e il **consenso per quel cliente**. L'ultima è quella che
     * conta: senza, attivare l'integrazione manderebbe su Notion i dati di
     * tutte le aziende in un colpo solo.
     */
    private function maySync(?Client $client): bool
    {
        return $this->isEnabled()
            && $client !== null
            && (bool) $client->notion_sync_enabled;
    }

    /**
     * Scrive su Notion, se qualcosa è cambiato.
     *
     * @param  array<string, mixed>  $properties
     */
    private function push(Model $model, string $target, string $database, array $properties): bool
    {
        $hash = hash('sha256', (string) json_encode($properties));

        $link = NotionSyncLink::query()->firstOrCreate([
            'syncable_type' => $model->getMorphClass(),
            'syncable_id' => $model->getKey(),
            'target' => $target,
        ], [
            'tenant_id' => $model->tenant_id ?? 'default',
        ]);

        if (! $link->needsUpdate($hash)) {
            return false;
        }

        if ($link->isBlocked()) {
            /*
             * Troppi errori di fila: non si riprova da solo.
             *
             * Serve a non far ripartire ogni notte una sincronizzazione che
             * falla per un motivo che non si risolve da sé — un database
             * rinominato, una proprietà cancellata. L'errore resta visibile
             * nella pagina Integrazioni, dove si risolve e si riprova a mano.
             */
            return false;
        }

        try {
            $pageId = $this->notion->upsertPage(
                $database,
                $properties,
                $link->notion_page_id
            );

            $link->update([
                'notion_page_id' => $pageId,
                'content_hash' => $hash,
                'last_synced_at' => Carbon::now(),
                'last_error' => null,
                'failures' => 0,
            ]);

            return true;
        } catch (Throwable $exception) {
            /*
             * L'errore si SCRIVE, non si propaga.
             *
             * Un job che solleva viene ritentato dalla coda, e un errore di
             * configurazione verrebbe ritentato per sempre. Qui si registra e
             * si mostra nella pagina Integrazioni: una sincronizzazione che
             * fallisce in silenzio è peggio di una che non esiste, perché si
             * continua a guardare un Notion fermo credendolo aggiornato.
             */
            $link->update([
                'last_error' => mb_substr($exception->getMessage(), 0, 500),
                'failures' => $link->failures + 1,
            ]);

            Log::warning('[Notion] Sincronizzazione non riuscita.', [
                'target' => $target,
                'model' => $model->getMorphClass(),
                'id' => $model->getKey(),
                'errore' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Costruisce le proprietà nel formato Notion, saltando quelle non mappate.
     *
     * Una proprietà senza nome nella mappatura **non si manda**: Notion
     * rifiuta l'intera richiesta se una proprietà non esiste nel database, e
     * un campo in più farebbe fallire la sincronizzazione di tutto il resto.
     *
     * @param  array<string, string>  $map
     * @param  array<string, array<string, mixed>|null>  $values
     * @return array<string, mixed>
     */
    private function properties(array $map, array $values): array
    {
        $properties = [];

        foreach ($values as $field => $value) {
            $name = $map[$field] ?? null;

            if (! is_string($name) || trim($name) === '' || $value === null) {
                continue;
            }

            $properties[$name] = $value;
        }

        return $properties;
    }

    /**
     * La prossima scadenza di una pratica, fra le tre possibili.
     *
     * Guarda tutte e tre e prende la più vicina nel futuro: mandare su Notion
     * il solo rendiconto finale nasconderebbe un SAL fra dieci giorni, che è
     * la scadenza su cui si deve agire.
     */
    private function nextDeadline(GrantApplication $application): ?string
    {
        $today = Carbon::today();

        $dates = collect([
            $application->investment_end_date,
            $application->interim_report_due_date,
            $application->final_reporting_due_date,
        ])
            ->filter()
            ->filter(fn (Carbon $date): bool => $date->gte($today))
            ->sort();

        return $dates->first()?->toDateString();
    }

    private function actionStatusLabel(?string $status): ?string
    {
        return match ($status) {
            ActionPlan::STATUS_PLANNED => 'Pianificata',
            ActionPlan::STATUS_IN_PROGRESS => 'In corso',
            ActionPlan::STATUS_COMPLETED => 'Completata',
            ActionPlan::STATUS_CANCELLED => 'Annullata',
            default => $status,
        };
    }

    /**
     * Un link assoluto alla pagina in FIANCA.
     *
     * È la parte più utile di tutta l'integrazione: su Notion si guarda il
     * riepilogo, e da lì si apre il dato vero dove l'accesso è registrato.
     */
    private function link(string $routeName, int|string ...$parameters): ?string
    {
        if (! app('router')->has($routeName)) {
            return null;
        }

        return route($routeName, $parameters);
    }

    // ------------------------------------------------------------------
    // Formati delle proprietà Notion
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function title(?string $value): ?array
    {
        $clean = trim((string) $value);

        if ($clean === '') {
            return null;
        }

        // Notion tronca i titoli lunghi: si taglia qui, così il contenuto
        // inviato corrisponde a quello salvato e l'hash resta stabile.
        return ['title' => [['text' => ['content' => mb_substr($clean, 0, 200)]]]];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function richText(?string $value): ?array
    {
        $clean = trim((string) $value);

        if ($clean === '') {
            return null;
        }

        return ['rich_text' => [['text' => ['content' => mb_substr($clean, 0, 2000)]]]];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function select(?string $value): ?array
    {
        $clean = trim((string) $value);

        if ($clean === '') {
            return null;
        }

        /*
         * Notion rifiuta le virgole nei nomi delle opzioni di un select.
         *
         * Un'etichetta come «Ammessa, in attesa di erogazione» farebbe
         * fallire la richiesta con un validation_error che non nomina il
         * campo: si sostituisce qui.
         */
        return ['select' => ['name' => mb_substr(str_replace(',', ' -', $clean), 0, 100)]];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function number(float|int|null $value): ?array
    {
        return $value === null ? null : ['number' => (float) $value];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function date(?string $value): ?array
    {
        return $value === null ? null : ['date' => ['start' => $value]];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function url(?string $value): ?array
    {
        return blank($value) ? null : ['url' => $value];
    }

    /**
     * Archivia la pagina di un record che non deve più stare su Notion.
     *
     * Si usa quando si spegne il consenso di un cliente: i dati già usciti
     * non si possono richiamare, ma si può togliere la pagina.
     */
    public function archive(Model $model, string $target): void
    {
        $link = NotionSyncLink::query()
            ->where('syncable_type', $model->getMorphClass())
            ->where('syncable_id', $model->getKey())
            ->forTarget($target)
            ->first();

        if ($link === null || ! $link->hasPage()) {
            return;
        }

        try {
            $this->notion->archivePage((string) $link->notion_page_id);

            $link->delete();
        } catch (RuntimeException $exception) {
            $link->update([
                'last_error' => mb_substr($exception->getMessage(), 0, 500),
                'failures' => $link->failures + 1,
            ]);
        }
    }

    /**
     * Archivia tutto quello che riguarda un cliente.
     *
     * Chiamato quando si spegne `notion_sync_enabled`: lasciare le pagine là
     * significherebbe che spegnere il consenso non fa niente di visibile, e
     * chi lo spegne crede che i dati siano stati ritirati.
     */
    public function archiveClient(Client $client): int
    {
        $archiviate = 0;

        $this->archive($client, NotionSyncLink::TARGET_CLIENTS);

        foreach ($client->grantApplications as $application) {
            $this->archive($application, NotionSyncLink::TARGET_APPLICATIONS);
            $archiviate++;
        }

        foreach ($client->projects as $project) {
            foreach ($project->actionPlans as $action) {
                $this->archive($action, NotionSyncLink::TARGET_ACTIONS);
                $archiviate++;
            }
        }

        foreach (Alert::query()->where('client_id', $client->id)->get() as $alert) {
            $this->archive($alert, NotionSyncLink::TARGET_DEADLINES);
            $archiviate++;
        }

        return $archiviate;
    }
}
