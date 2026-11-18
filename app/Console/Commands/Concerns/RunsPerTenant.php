<?php

namespace App\Console\Commands\Concerns;

use App\Models\Tenant;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Support\Facades\Schema;

/**
 * Esegue il corpo di un comando pianificato una volta **per ogni studio**.
 *
 * Perché serve
 * ------------
 * Un comando notturno gira senza utente autenticato, quindi senza studio
 * corrente: le query attraversano tutti gli studi (ed è voluto) ma la
 * **configurazione** è quella di piattaforma. Per i comandi che usano
 * un'integrazione per studio — token Notion, Drive condiviso, mittente delle
 * email — questo è un guasto silenzioso: la sincronizzazione dello studio B
 * userebbe il token dello studio A, e le pagine finirebbero nello spazio di
 * lavoro sbagliato senza che nessuna chiamata fallisca.
 *
 * Dentro `forTenant()` due cose cambiano insieme: la configurazione diventa
 * quella dello studio, e il filtro sui dati si restringe al suo. Il corpo del
 * comando non deve saperne niente — continua a interrogare i suoi modelli e
 * vede soltanto quelli giusti.
 *
 * Esito: il peggiore fra quelli dei singoli studi. Un fallimento su uno studio
 * non ferma gli altri — un errore sul token di un cliente non deve lasciare
 * senza riepilogo tutti gli altri — ma non viene nemmeno nascosto.
 */
trait RunsPerTenant
{
    /**
     * @param  callable(string): int  $work  Riceve l'id dello studio.
     */
    protected function eachTenant(callable $work): int
    {
        $studi = $this->activeTenantIds();

        /*
         * Nessuno studio in tabella: si esegue una volta sola.
         *
         * Succede durante le migration iniziali e nei test che non creano
         * studi. Saltare l'esecuzione sarebbe peggio: un comando che non fa
         * niente e termina con successo è indistinguibile da uno che ha
         * lavorato.
         */
        if ($studi === []) {
            return $work((string) config('fianca.default_tenant', 'default'));
        }

        $runtime = app(TenantRuntime::class);
        $peggiore = self::SUCCESS;

        foreach ($studi as $studio) {
            if (count($studi) > 1) {
                $this->line(sprintf('— studio %s', $studio));
            }

            $esito = $runtime->forTenant($studio, fn (): int => $work($studio));

            if ($esito !== self::SUCCESS) {
                $peggiore = $esito;
            }
        }

        return $peggiore;
    }

    /**
     * @return array<int, string>
     */
    private function activeTenantIds(): array
    {
        if (! Schema::hasTable('tenants')) {
            return [];
        }

        // Gli studi sospesi si saltano: non devono ricevere email né vedere
        // le proprie integrazioni lavorare mentre l'accesso è chiuso.
        return Tenant::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();
    }
}
