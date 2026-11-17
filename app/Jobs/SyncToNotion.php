<?php

namespace App\Jobs;

use App\Models\ActionPlan;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\NotionSyncLink;
use App\Services\Integrations\Notion\NotionSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Sincronizza un record verso Notion, in coda.
 *
 * In coda e non in sincrono: una chiamata a Notion può richiedere secondi, e
 * farla dentro la richiesta che salva una pratica significherebbe che
 * l'operatore aspetta un servizio esterno per vedere il proprio salvataggio
 * — e che un Notion lento o giù fa fallire il salvataggio.
 *
 * Porta **id e tipo**, non il modello: `SerializesModels` ricaricherebbe il
 * record al momento dell'esecuzione, che è giusto, ma un modello cancellato
 * fra l'accodamento e l'esecuzione farebbe sollevare il job. Qui un record
 * sparito fa semplicemente terminare il job senza far niente.
 */
class SyncToNotion implements ShouldQueue
{
    use Queueable;

    /**
     * Un tentativo solo.
     *
     * `NotionSyncService` non propaga gli errori: li scrive in
     * `notion_sync_links.last_error` e li conta. I tentativi li gestisce lui,
     * con il blocco dopo cinque fallimenti; farli anche qui li moltiplicherebbe
     * e consumerebbe il limite di frequenza di Notion su un errore che non si
     * risolve riprovando.
     */
    public int $tries = 1;

    public function __construct(
        public readonly string $target,
        public readonly int $modelId,
    ) {}

    /**
     * Un solo job per record alla volta.
     *
     * Due job in parallelo sullo stesso record creerebbero due pagine: il
     * vincolo unico su `notion_sync_links` lo impedisce a database, ma uno
     * dei due fallirebbe con un errore di chiave duplicata invece di non
     * partire.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->target.':'.$this->modelId))
                ->dontRelease()
                ->expireAfter(120),
        ];
    }

    public function handle(NotionSyncService $notion): void
    {
        if (! $notion->isEnabled()) {
            return;
        }

        match ($this->target) {
            NotionSyncLink::TARGET_APPLICATIONS => $this->application($notion),
            NotionSyncLink::TARGET_DEADLINES => $this->alert($notion),
            NotionSyncLink::TARGET_ACTIONS => $this->action($notion),
            NotionSyncLink::TARGET_CLIENTS => $this->client($notion),
            default => null,
        };
    }

    private function application(NotionSyncService $notion): void
    {
        $model = GrantApplication::query()->find($this->modelId);

        // Record sparito fra l'accodamento e l'esecuzione: non è un errore.
        $model === null ?: $notion->syncApplication($model);
    }

    private function alert(NotionSyncService $notion): void
    {
        $model = Alert::query()->find($this->modelId);

        $model === null ?: $notion->syncAlert($model);
    }

    private function action(NotionSyncService $notion): void
    {
        $model = ActionPlan::query()->find($this->modelId);

        $model === null ?: $notion->syncAction($model);
    }

    private function client(NotionSyncService $notion): void
    {
        $model = Client::query()->find($this->modelId);

        $model === null ?: $notion->syncClient($model);
    }

    /**
     * Accoda la sincronizzazione, se l'integrazione è attiva.
     *
     * Metodo statico perché è così che lo chiamano i service di dominio: una
     * riga, con la verifica dentro. Senza, ogni punto di chiamata dovrebbe
     * ricordarsi di controllare `isEnabled()`, e una coda piena di job che
     * non fanno niente è lavoro sprecato che nasconde quello vero.
     */
    public static function queueFor(string $target, int $modelId): void
    {
        if (! app(NotionSyncService::class)->isEnabled()) {
            return;
        }

        self::dispatch($target, $modelId);
    }
}
