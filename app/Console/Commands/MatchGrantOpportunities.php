<?php

namespace App\Console\Commands;

use App\Services\Grants\OpportunityMatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Abbinamento schedulato fra bisogni delle aziende e bandi aperti.
 *
 * Genera PROPOSTE, non invii. Nessuna opportunita' raggiunge il cliente senza
 * che una persona l'abbia approvata e abbia scritto il messaggio: un bando
 * proposto male costa credibilita', e questo comando lavora su corrispondenze
 * di categoria, non su una lettura del bando.
 *
 * Idempotente: le proposte gia' valutate dallo staff non vengono toccate.
 */
#[Signature('fianca:match-opportunities')]
#[Description('Incrocia bisogni, profilo azienda e bandi aperti, generando proposte da valutare')]
class MatchGrantOpportunities extends Command
{
    public function handle(OpportunityMatcher $matcher): int
    {
        $this->line('Abbinamento bisogni / bandi in corso...');

        $result = $matcher->matchAll();

        $this->info(sprintf(
            'Proposte nuove: %d. Aggiornate: %d. Saltate (gia valutate o non ammissibili): %d.',
            $result['created'],
            $result['updated'],
            $result['skipped']
        ));

        $this->line('Nessuna proposta e visibile al cliente: serve l approvazione di una persona.');

        return self::SUCCESS;
    }
}
