<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Tutti gli orari sono ora italiana.
 *
 * Il timezone dell'app è UTC (config/app.php) — e resta UTC, perché i
 * timestamp a database devono essere stabili. Ma gli orari qui sotto sono
 * quelli che una persona si aspetta: «le 08:30» è l'ora dello studio, non
 * UTC. Per questo ogni job con un orario fisso dichiara ->timezone('Europe/Rome')
 * (Roma e Berlino sono lo stesso fuso). Senza, partirebbero un'ora dopo in
 * inverno e due in estate. `hub-revoche` gira ogni minuto: il fuso non lo
 * riguarda.
 */

/*
 * Identità dall'hub FIANCA, come in Contract: le revoche ogni minuto (chi è
 * stato spento esce entro un minuto, la riverifica a 5 resta comunque),
 * l'anagrafica del cliente una volta per notte. Senza accesso dall'hub o
 * senza credenziale d'installazione i comandi non fanno niente.
 */
Schedule::command('fianca:hub-revoche')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('fianca:hub-sincronizza')
    ->dailyAt('03:20')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

/*
 * Visure da Drive: non più pianificata (29/11/2026).
 *
 * Leggere una visura è un'elaborazione AI, e l'AI di Growth passa dall'hub
 * FIANCA con il gettone di una persona: un lavoro che parte ogni quindici
 * minuti senza nessuno davanti non ce l'ha, e non deve spendere il credito
 * del cliente senza che qualcuno l'abbia chiesto. Decisione dell'utente:
 * l'AI solo su richiesta. Si avvia dalla pagina conformità del progetto
 * («ingest automatico visura»), o a mano con `app:sync-visure-from-drive`.
 */

Schedule::command('app:send-action-reminders')
    ->dailyAt('08:30')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

Schedule::command('app:verify-platform-storage-integrity')
    ->dailyAt('07:45')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

// Retention dei dati AI (baseline §3): interazioni oltre 12 mesi e file
// intermedi oltre 90 giorni, entrambi configurabili.
Schedule::command('fianca:prune-ai-data')
    ->dailyAt('03:15')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

/*
 * Radar bandi: gli avvisi nuovi dalle fonti pubbliche.
 *
 * Alle 06:40, prima di tutto il resto: chi apre la piattaforma la mattina
 * trova la coda del giorno. Non all'ora tonda, quando girano i cron di
 * mezzo mondo e i portali della PA rispondono peggio. Il giro dura qualche
 * minuto (pausa di cortesia fra le richieste allo stesso sito).
 */
/*
 * Il giro del mattino raccoglie e classifica, senza AI: le schede si
 * chiedono a mano («Chiedi la scheda», o «Fai il giro adesso» che le fa con
 * il gettone di chi preme). L'AI passa dall'hub con il gettone di una
 * persona e si usa solo su richiesta (decisione del 29/11/2026).
 */
Schedule::command('fianca:radar-collect --without-ai')
    ->dailyAt('06:40')
    ->timezone('Europe/Rome')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Copie sul Drive di file eliminati in Growth: la rimozione parte subito, qui
 * si riprovano quelle non riuscite.
 */
Schedule::command('fianca:drive-remove-deleted --apply')
    ->dailyAt('04:10')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

/*
 * Fonti ufficiali dei bandi a catalogo: sospensioni, riaperture, novità.
 *
 * Alle 05:10, lontano dal giro del radar (06:40) per non bussare due volte
 * insieme agli stessi portali, e prima del ricalcolo degli avvisi.
 */
Schedule::command('fianca:controlla-fonti-bandi')
    ->dailyAt('05:10')
    ->timezone('Europe/Rome')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Avvisi di finanza agevolata.
 *
 * Gira prima del riepilogo email delle 08:30, cosi' il digest trova gli
 * avvisi del giorno appena ricalcolati: invertire l'ordine manderebbe ogni
 * mattina la situazione del giorno prima.
 */
Schedule::command('fianca:refresh-grant-alerts')
    ->dailyAt('07:00')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

Schedule::command('fianca:send-alert-digest')
    ->dailyAt('08:00')
    ->timezone('Europe/Rome')
    ->weekdays()
    ->withoutOverlapping();

/*
 * Solleciti dei documenti chiesti e non arrivati.
 *
 * Alle 07:30: dopo il ricalcolo degli avvisi delle 07:00, che e' quello che
 * porta a galla le richieste scadute, e prima del riepilogo ai clienti delle
 * 08:45 - cosi' il sollecito registrato stamattina entra nella mail di
 * stamattina e non in quella di domani.
 *
 * Solo nei giorni lavorativi, per la stessa ragione del riepilogo: un
 * sollecito che arriva sabato non lo si puo' seguire fino a lunedi'.
 */
Schedule::command('fianca:send-document-reminders')
    ->dailyAt('07:30')
    ->timezone('Europe/Rome')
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
    ->timezone('Europe/Rome')
    ->weekdays()
    ->withoutOverlapping();

/*
 * Riepilogo settimanale «programmato contro fatto».
 *
 * Lunedi' alle 07:30, prima che comincino le telefonate: e' il riepilogo con
 * cui si decide la settimana, e arrivato a meta' mattina lo si legge dopo
 * aver gia' deciso.
 *
 * A differenza del digest giornaliero degli avvisi, questo si manda anche
 * quando e' tutto a posto: quello e' una coda di lavoro (vuota = nessuna
 * mail), questo e' un riepilogo di stato, e «settimana in ordine» e'
 * informazione.
 */
Schedule::command('fianca:send-plan-variance-digest')
    ->weeklyOn(1, '07:30')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

/*
 * Riallineamento notturno verso Notion.
 *
 * Alle 02:30, prima della retention AI e lontano dalle ore di lavoro: e' il
 * momento in cui una pausa fra le richieste (Notion accetta ~3/s) non
 * disturba nessuno.
 *
 * Gli eventi coprono il caso normale; questo copre i job persi, le pagine
 * modificate a mano su Notion e i campi CALCOLATI, che cambiano senza che
 * nessuno tocchi il record — la quota di spesa cambia quando si conferma una
 * fattura, e «giorni alla scadenza» cambia da solo ogni notte.
 */
Schedule::command('fianca:sync-notion')
    ->dailyAt('02:30')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

/*
 * Notion in entrata: note di riunione e anagrafiche.
 *
 * Dopo l'uscita e non prima: l'import delle note riconosce il cliente anche
 * dalla relazione verso la *nostra* pagina su Notion, e quella pagina la crea
 * il riallineamento in uscita.
 *
 * In entrata non ci sono eventi — Notion non avvisa quando qualcuno scrive —
 * quindi questo comando e' l'unico modo in cui i dati arrivano.
 */
Schedule::command('fianca:import-notion')
    ->dailyAt('02:50')
    ->timezone('Europe/Rome')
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
    ->timezone('Europe/Rome')
    ->withoutOverlapping();
