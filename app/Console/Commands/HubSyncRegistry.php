<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Hub\HubClient;
use App\Services\Hub\HubUnavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * L'anagrafica del cliente di questa installazione, riletta dall'hub ogni
 * notte (contratto, §5).
 *
 * Come in Contract: un'installazione per cliente, la credenziale nel .env.
 * Da qui l'installazione sa anche **di chi è**: il cliente dell'anagrafica è
 * l'unico le cui persone possono entrare (vedi `HubAuthenticator`), finché
 * `FIANCA_HUB_CLIENTE_ID` non lo dice esplicitamente.
 *
 * Ragione sociale e partita IVA vanno sullo studio legato a quel cliente: si
 * modificano sul cruscotto FIANCA, non qui.
 */
class HubSyncRegistry extends Command
{
    public const CLIENTE = 'hub:cliente_id';

    public const ANAGRAFICA = 'hub:anagrafica';

    protected $signature = 'fianca:hub-sincronizza';

    protected $description = 'Rilegge dall\'hub FIANCA l\'anagrafica del cliente di questa installazione';

    public function handle(HubClient $hub): int
    {
        if (! HubClient::installazioneConfigurata()) {
            $this->warn('Manca FIANCA_INSTALLAZIONE_TOKEN: l\'anagrafica non si rilegge.');

            return self::SUCCESS;
        }

        try {
            $risposta = $hub->anagrafica();
        } catch (HubUnavailable $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        }

        if (! $risposta->successful() || ! is_numeric($risposta->json('id'))) {
            Log::error('Anagrafica: l\'hub ha rifiutato', ['stato' => $risposta->status(), 'esito' => $risposta->json('esito')]);
            $this->error('L\'hub ha rifiutato la credenziale d\'installazione (stato '.$risposta->status().').');

            return self::FAILURE;
        }

        $anagrafica = (array) $risposta->json();
        $clienteId = (int) $anagrafica['id'];

        Cache::forever(self::CLIENTE, $clienteId);
        Cache::forever(self::ANAGRAFICA, $anagrafica);

        // Lo studio di questo cliente: quello già legato, o l'unico studio
        // non ancora legato a nessuno (l'installazione che c'era prima).
        $studio = Tenant::query()->where('hub_cliente_id', $clienteId)->first();
        if ($studio === null) {
            $liberi = Tenant::query()->whereNull('hub_cliente_id')->get();
            $studio = $liberi->count() === 1 ? $liberi->first() : null;
        }

        if ($studio !== null) {
            $studio->forceFill([
                'hub_cliente_id' => $clienteId,
                'name' => (string) (($anagrafica['ragione_sociale'] ?? null) ?: $studio->name),
                'vat_number' => $anagrafica['partita_iva'] ?? $studio->vat_number,
            ])->save();
        }

        $this->info('Anagrafica aggiornata: '.($anagrafica['ragione_sociale'] ?? 'cliente '.$clienteId).'.');

        return self::SUCCESS;
    }
}
