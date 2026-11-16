<?php

namespace App\Console\Commands;

use App\Services\Alerts\AlertEngine;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Ricalcolo giornaliero degli avvisi di finanza agevolata.
 *
 * Non si limita a creare: chiude anche gli avvisi la cui condizione è
 * rientrata. Senza la chiusura automatica, qualcuno dovrebbe chiuderne decine
 * a mano ogni settimana, e il primo che si smette di chiudere rende sospetta
 * tutta la lista.
 *
 * Idempotente: eseguirlo due volte nello stesso giorno non duplica nulla,
 * grazie alla deduplica per chiave in AlertEngine.
 */
#[Signature('fianca:refresh-grant-alerts')]
#[Description('Ricalcola gli avvisi su scadenze, documenti, regole dei bandi e plafond de minimis')]
class RefreshGrantAlerts extends Command
{
    public function handle(AlertEngine $alerts): int
    {
        $this->line('Ricalcolo degli avvisi di finanza agevolata...');

        $result = $alerts->refreshAll();

        $this->info(sprintf(
            'Avvisi attivi: %d. Chiusi perché rientrati: %d.',
            $result['raised'],
            $result['closed']
        ));

        return self::SUCCESS;
    }
}
