<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Hub\HubClient;
use App\Services\Hub\HubUnavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Chi ha smesso di poter entrare, letto dall'hub ogni minuto (contratto, §6).
 *
 * Come in Contract: si chiama con il segnalibro `adesso` della volta prima, e
 * a chi torna nell'elenco si chiudono le sessioni aperte. La riverifica ogni
 * cinque minuti resta: se questa chiamata si perde, un avviso perso deve
 * costare cinque minuti, non l'eternità.
 */
class HubRevocations extends Command
{
    public const SEGNALIBRO = 'hub:revoche:dopo';

    protected $signature = 'fianca:hub-revoche';

    protected $description = 'Chiude le sessioni di chi è stato spento sull\'hub FIANCA';

    public function handle(HubClient $hub): int
    {
        if (! config('fianca.hub.accesso')) {
            return self::SUCCESS;
        }

        if (! HubClient::installazioneConfigurata()) {
            $this->warn('Manca FIANCA_INSTALLAZIONE_TOKEN: le revoche non si leggono, vale solo la riverifica ogni 5 minuti.');

            return self::SUCCESS;
        }

        try {
            $risposta = $hub->revoche(Cache::get(self::SEGNALIBRO));
        } catch (HubUnavailable $e) {
            // Il segnalibro resta dov'è: al giro dopo si recupera.
            Log::warning('Revoche: hub non raggiungibile', ['errore' => $e->getMessage()]);

            return self::SUCCESS;
        }

        if (! $risposta->successful()) {
            Log::error('Revoche: l\'hub ha rifiutato', ['stato' => $risposta->status(), 'esito' => $risposta->json('esito')]);

            return self::FAILURE;
        }

        $ids = array_values(array_filter(array_map('intval', (array) $risposta->json('utenti', []))));

        $chiuse = $ids === [] ? 0 : User::withoutGlobalScopes()
            ->whereIn('hub_utente_id', $ids)
            ->update(['sessioni_valide_da' => now()]);

        if (filled($risposta->json('adesso'))) {
            Cache::forever(self::SEGNALIBRO, (string) $risposta->json('adesso'));
        }

        // Solo il numero: l'elenco direbbe chi è stato spento e quando.
        if ($chiuse > 0) {
            Log::info('Revoche dall\'hub applicate', ['utenti' => $chiuse]);
        }

        return self::SUCCESS;
    }
}
