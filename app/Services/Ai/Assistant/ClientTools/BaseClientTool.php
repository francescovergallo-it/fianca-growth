<?php

namespace App\Services\Ai\Assistant\ClientTools;

use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Ai\Assistant\Tools\BaseTool;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Base degli strumenti dell'assistente dentro l'Area Cliente.
 *
 * Tre proprietà, e nessuna delle tre è affidata alle istruzioni di sistema.
 *
 * 1. **L'azienda non arriva mai dai parametri.** Viene da
 *    `$user->client_id`, cioè dalla sessione. Non esiste un argomento
 *    `client_id` da passare, quindi non c'è niente che un messaggio possa
 *    chiedere di cambiare: la domanda «e dell'azienda Rossi come va?» non ha
 *    un posto dove andare a finire.
 * 2. **Solo un utente cliente.** Uno strumento di questo catalogo chiamato
 *    per conto di un operatore solleva, invece di restituire dati: i due
 *    perimetri hanno due cataloghi e un incrocio è un errore, non una
 *    comodità.
 * 3. **I dati passano dalle Resource dell'Area Cliente.** Sono già l'allowlist
 *    che decide cosa il cliente può vedere, con il loro test di sicurezza che
 *    attraversa i payload cercando chiavi vietate. Scrivere qui una seconda
 *    lista di campi avrebbe prodotto due allowlist che col tempo divergono, e
 *    quella che diverge in peggio è sempre la meno guardata.
 *
 * Resta attiva anche la rete di `BaseTool::execute()`, che verifica che da un
 * risultato non escano `client_id` estranei. Per un utente cliente
 * `visibleClientIds()` è esattamente `[client_id]`: ridondante di proposito.
 */
abstract class BaseClientTool extends BaseTool
{
    /**
     * L'azienda di chi sta chiedendo.
     */
    protected function ownClientId(User $user): int
    {
        if (! $user->isClientUser() || $user->client_id === null) {
            throw new RuntimeException(
                'Questo strumento vale solo dentro l\'Area Cliente.'
            );
        }

        return (int) $user->client_id;
    }

    /**
     * Le pratiche dell'azienda di chi sta chiedendo.
     *
     * Il filtro è nella query e non in un controllo successivo, come nei
     * controller dell'Area Cliente: la pratica di un'altra azienda non
     * esiste, invece di esistere ed essere scartata.
     *
     * @return Builder<GrantApplication>
     */
    protected function ownApplications(User $user): Builder
    {
        return GrantApplication::query()->where('client_id', $this->ownClientId($user));
    }

    /**
     * Una pratica dell'azienda, cercata per codice o per id.
     *
     * Il cliente parla per codice («la pratica PRT-12»), non per id: accettare
     * solo l'id costringerebbe il modello a inventarlo.
     */
    protected function ownApplication(User $user, mixed $riferimento): ?GrantApplication
    {
        $valore = trim((string) $riferimento);

        if ($valore === '') {
            return null;
        }

        return $this->ownApplications($user)
            ->where(function (Builder $query) use ($valore): void {
                $query->where('code', $valore);

                if (ctype_digit($valore)) {
                    $query->orWhereKey((int) $valore);
                }
            })
            ->first();
    }

    /**
     * Il link alla pagina dell'Area Cliente, non a quella interna.
     *
     * Gli strumenti dello staff rimandano a `grant-applications.show`, che per
     * un cliente è 403: un link che non si apre è peggio di nessun link,
     * perché sembra un guasto della piattaforma.
     */
    protected function clientLink(string $route, mixed ...$parameters): string
    {
        return route($route, ...$parameters);
    }
}
