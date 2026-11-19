<?php

namespace App\Services\Grants;

use App\Models\GrantApplication;
use Illuminate\Support\Carbon;

/**
 * Da quale data partono le scadenze di una pratica.
 *
 * Le attività dell'istruttoria si datano **a ritroso** da una data di
 * riferimento, e quale sia quella data dipende da dove si trova la pratica:
 * prima della presentazione è la chiusura dello sportello, dopo è il
 * protocollo.
 *
 * Un servizio a parte perché la risposta serve in due posti — la generazione
 * delle attività e il ricalcolo quando la data cambia — e due implementazioni
 * della stessa domanda prima o poi divergono: le scadenze calcolate alla
 * creazione non coinciderebbero più con quelle ricalcolate dopo.
 */
class GrantProgramDates
{
    /**
     * La data verso cui lavorare, o null se non se ne conosce ancora una.
     *
     * Null è una risposta legittima: un bando senza finestra dichiarata e una
     * pratica non presentata non hanno una scadenza vera. Inventarne una —
     * «fra trenta giorni» — produrrebbe un'agenda intera di date false, e
     * nessuno distinguerebbe quelle vere.
     */
    public function referenceFor(GrantApplication $application): ?Carbon
    {
        /*
         * Presentata: da qui in poi comanda il protocollo.
         *
         * La finestra dello sportello non serve più: è passata, e continuare a
         * datare le attività su di essa le farebbe risultare tutte in ritardo.
         */
        if ($application->submitted_at !== null) {
            return $application->submitted_at->copy()->startOfDay();
        }

        $chiusura = $application->program?->window_closes_at;

        if ($chiusura !== null) {
            return $chiusura->copy()->startOfDay();
        }

        return null;
    }

    /**
     * Come si chiama la data di riferimento, per dirlo in pagina.
     *
     * Serve a far capire perché una scadenza è quella: «15 giorni prima della
     * chiusura dello sportello» si discute, «15 marzo» si subisce.
     */
    public function referenceLabelFor(GrantApplication $application): ?string
    {
        if ($application->submitted_at !== null) {
            return 'data di presentazione';
        }

        return $application->program?->window_closes_at !== null
            ? 'chiusura dello sportello'
            : null;
    }
}
