<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:sync-visure-from-drive')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('app:send-action-reminders')
    ->dailyAt('08:30')
    ->withoutOverlapping();

Schedule::command('app:verify-platform-storage-integrity')
    ->dailyAt('07:45')
    ->withoutOverlapping();

// Retention dei dati AI (baseline §3): interazioni oltre 12 mesi e file
// intermedi oltre 90 giorni, entrambi configurabili.
Schedule::command('fianca:prune-ai-data')
    ->dailyAt('03:15')
    ->withoutOverlapping();

/*
 * Avvisi di finanza agevolata.
 *
 * Gira prima del riepilogo email delle 08:30, cosi' il digest trova gli
 * avvisi del giorno appena ricalcolati: invertire l'ordine manderebbe ogni
 * mattina la situazione del giorno prima.
 */
Schedule::command('fianca:refresh-grant-alerts')
    ->dailyAt('07:00')
    ->withoutOverlapping();

Schedule::command('fianca:send-alert-digest')
    ->dailyAt('08:00')
    ->weekdays()
    ->withoutOverlapping();

/*
 * Riepilogo giornaliero per i clienti.
 *
 * Alle 08:45, dopo il ricalcolo degli avvisi delle 07:00 (che allinea anche le
 * notifiche) e dopo il digest degli operatori delle 08:00: se lo studio riceve
 * la sua mail prima, un cliente che risponde subito trova qualcuno che sa di
 * cosa sta parlando.
 *
 * Solo nei giorni lavorativi: una richiesta di documenti che arriva sabato
 * mattina non la si puo' seguire fino a lunedi'.
 */
Schedule::command('fianca:send-client-digest')
    ->dailyAt('08:45')
    ->weekdays()
    ->withoutOverlapping();

/*
 * Abbinamento bisogni / bandi.
 *
 * Settimanale e non giornaliero: i bandi aperti cambiano con quella cadenza,
 * e un ricalcolo quotidiano produrrebbe rumore senza proposte nuove.
 * Genera proposte da valutare, mai invii al cliente.
 */
Schedule::command('fianca:match-opportunities')
    ->weeklyOn(1, '06:30')
    ->withoutOverlapping();
