<?php

namespace App\Console\Commands;

use App\Services\Alerts\AlertEngine;
use App\Services\Notifications\ClientNotifier;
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
 *
 * Subito dopo allinea le notifiche dell'Area Cliente: le notifiche NON sono un
 * secondo motore di regole, sono la proiezione degli avvisi che hanno un
 * messaggio scritto per il cliente. Avere due motori vorrebbe dire averne due
 * versioni che col tempo dicono cose diverse, e il cliente vedrebbe la
 * versione sbagliata.
 */
#[Signature('fianca:refresh-grant-alerts')]
#[Description('Ricalcola gli avvisi su scadenze, documenti, regole dei bandi e plafond de minimis')]
class RefreshGrantAlerts extends Command
{
    public function handle(AlertEngine $alerts, ClientNotifier $notifier): int
    {
        $this->line('Ricalcolo degli avvisi di finanza agevolata...');

        $result = $alerts->refreshAll();

        $this->info(sprintf(
            'Avvisi attivi: %d. Chiusi perché rientrati: %d.',
            $result['raised'],
            $result['closed']
        ));

        $notifications = $notifier->syncFromAlerts();

        $this->info(sprintf(
            'Notifiche ai clienti: %d nuove, %d chiuse perché l\'avviso è rientrato.',
            $notifications['created'],
            $notifications['closed']
        ));

        return self::SUCCESS;
    }
}
