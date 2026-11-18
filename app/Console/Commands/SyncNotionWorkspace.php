<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Models\ActionPlan;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\NotionSyncLink;
use App\Models\Project;
use App\Services\Integrations\Notion\NotionSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Riallineamento notturno verso Notion.
 *
 * Gli eventi coprono il caso normale: una pratica cambia stato e il job la
 * sincronizza. Questo comando copre quello che gli eventi non vedono:
 *
 * - un job perso perché il worker era giù;
 * - una pagina modificata a mano su Notion, che va riportata al valore vero;
 * - i campi **calcolati**, che cambiano senza che nessuno tocchi il record —
 *   la quota di spesa di una pratica cambia quando si conferma una fattura, e
 *   «giorni alla scadenza» cambia da solo ogni notte;
 * - un cliente per cui il consenso è stato appena attivato.
 *
 * Non riscrive quello che non è cambiato: `content_hash` lo impedisce, e su
 * cento pratiche identiche farebbe cento richieste consumando il limite di
 * frequenza di Notion.
 */
#[Signature('fianca:sync-notion {--target= : Solo una destinazione: applications, deadlines, actions, clients} {--force : Riscrive anche quello che non è cambiato}')]
#[Description('Riallinea verso Notion pratiche, scadenze, azioni e clienti dei clienti con sincronizzazione attiva')]
class SyncNotionWorkspace extends Command
{
    use RunsPerTenant;

    public function handle(NotionSyncService $notion): int
    {
        // Una volta per studio: dentro, la configurazione e i dati
        // sono quelli di quello studio. Vedi RunsPerTenant.
        return $this->eachTenant(fn (): int => $this->perStudio($notion));
    }

    private function perStudio(NotionSyncService $notion): int
    {
        if (! $notion->isEnabled()) {
            $this->warn('Integrazione Notion non attiva o token non configurato: niente da fare.');

            return self::SUCCESS;
        }

        if ($this->option('force')) {
            /*
             * Azzera gli hash, così tutto viene riscritto.
             *
             * Serve dopo un cambio nella mappatura delle proprietà: il
             * contenuto in FIANCA non è cambiato, ma quello che va scritto su
             * Notion sì, e senza questo nessuna riga risulterebbe da
             * aggiornare.
             */
            $azzerati = NotionSyncLink::query()->update([
                'content_hash' => null,
                'failures' => 0,
                'last_error' => null,
            ]);

            $this->line("Hash azzerati: {$azzerati}. Verrà riscritto tutto.");
        }

        $target = $this->option('target');

        $totali = [];

        foreach ($this->targets($target) as $destinazione) {
            $totali[$destinazione] = $this->syncTarget($notion, $destinazione);
        }

        foreach ($totali as $destinazione => $scritte) {
            $this->info(sprintf('%s: %d pagine aggiornate.', $destinazione, $scritte));
        }

        $errori = NotionSyncLink::query()->failing()->count();

        if ($errori > 0) {
            $this->warn(sprintf(
                '%d collegamenti in errore: vedi Configurazioni → Integrazioni.',
                $errori
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function targets(?string $only): array
    {
        $tutte = [
            NotionSyncLink::TARGET_CLIENTS,
            NotionSyncLink::TARGET_APPLICATIONS,
            NotionSyncLink::TARGET_DEADLINES,
            NotionSyncLink::TARGET_ACTIONS,
        ];

        if ($only === null) {
            return $tutte;
        }

        return in_array($only, $tutte, true) ? [$only] : [];
    }

    private function syncTarget(NotionSyncService $notion, string $target): int
    {
        if ($notion->databaseFor($target) === null) {
            $this->line("{$target}: nessun database configurato, salto.");

            return 0;
        }

        $scritte = 0;

        /*
         * Si parte dai clienti con la sincronizzazione ATTIVA.
         *
         * Il filtro è qui e non dentro il service: così su cento clienti di
         * cui tre attivi si interrogano tre clienti, non cento con
         * novantasette chiamate che tornano `false`.
         */
        $clienti = Client::query()->where('notion_sync_enabled', true)->get();

        if ($clienti->isEmpty()) {
            $this->line('Nessun cliente con sincronizzazione attiva.');

            return 0;
        }

        $ids = $clienti->pluck('id')->all();

        match ($target) {
            NotionSyncLink::TARGET_CLIENTS => $clienti->each(
                function (Client $client) use ($notion, &$scritte): void {
                    $scritte += $notion->syncClient($client) ? 1 : 0;
                }
            ),

            NotionSyncLink::TARGET_APPLICATIONS => GrantApplication::query()
                ->whereIn('client_id', $ids)
                ->with(['client:id,company_name,notion_sync_enabled', 'program:id,name', 'owner:id,name'])
                ->each(function (GrantApplication $application) use ($notion, &$scritte): void {
                    $scritte += $notion->syncApplication($application) ? 1 : 0;
                }),

            NotionSyncLink::TARGET_DEADLINES => Alert::query()
                ->whereIn('client_id', $ids)
                ->open()
                ->with(['client:id,company_name,notion_sync_enabled'])
                ->each(function (Alert $alert) use ($notion, &$scritte): void {
                    $scritte += $notion->syncAlert($alert) ? 1 : 0;
                }),

            NotionSyncLink::TARGET_ACTIONS => ActionPlan::query()
                ->whereIn(
                    'project_id',
                    Project::query()->whereIn('client_id', $ids)->select('id')
                )
                // Le azioni annullate non si mandano: sono state escluse dal
                // piano, e su Notion sarebbero righe da ignorare.
                ->whereNot('status', ActionPlan::STATUS_CANCELLED)
                ->with(['project:id,name,client_id', 'project.client:id,company_name,notion_sync_enabled'])
                ->each(function (ActionPlan $action) use ($notion, &$scritte): void {
                    $scritte += $notion->syncAction($action) ? 1 : 0;
                }),

            default => null,
        };

        return $scritte;
    }
}
