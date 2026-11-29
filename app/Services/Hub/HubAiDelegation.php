<?php

namespace App\Services\Hub;

use Illuminate\Support\Facades\Log;

/**
 * La delega AI per i lavori in coda (AVVISO_MODULI_ai.md, «La delega»).
 *
 * Un lavoro che parte da una persona e gira in coda non ha più il suo
 * gettone. Nel momento in cui va in coda si chiede all'hub una delega breve
 * e a tetto, intestata a quella persona; il lavoro la usa al posto del
 * gettone e la restituisce a fine lavoro. Il consumo resta della persona.
 *
 * Singleton: dentro `perIlLavoro()` il fornitore AI dell'hub trova la delega
 * qui. Il valore non si scrive nei log e non si salva fuori dal lavoro (che
 * è cifrato: `ShouldBeEncrypted`).
 */
class HubAiDelegation
{
    private ?string $corrente = null;

    public function __construct(
        private HubClient $hub,
        private HubSession $sessione,
    ) {}

    /**
     * Chiede la delega per un lavoro che sta per andare in coda.
     *
     * Null quando l'accesso dall'hub è spento o non c'è una persona
     * collegata: il lavoro girerà senza AI dall'hub, e il fornitore lo dirà
     * con un messaggio invece di spendere credito a nome di nessuno.
     */
    public function richiedi(int $ore = 4, float $tettoEur = 2.0): ?string
    {
        if (! config('fianca.hub.accesso') || ($token = $this->sessione->token()) === null) {
            return null;
        }

        try {
            $risposta = $this->hub->aiDelega($token, $ore, $tettoEur);
        } catch (HubUnavailable $e) {
            Log::warning('Delega AI non ottenuta: hub non raggiungibile');

            return null;
        }

        if ($risposta->status() !== 201 || ! is_string($risposta->json('delega'))) {
            // 403 non_abilitata: l'AI non è concessa. Il lavoro parte lo
            // stesso e il fornitore mostrerà il cartello.
            Log::info('Delega AI non concessa', ['stato' => $risposta->status(), 'esito' => $risposta->json('esito')]);

            return null;
        }

        return (string) $risposta->json('delega');
    }

    /**
     * Esegue il lavoro con la delega attiva, poi la restituisce all'hub.
     *
     * @template T
     *
     * @param  callable(): T  $lavoro
     * @return T
     */
    public function perIlLavoro(?string $delega, callable $lavoro): mixed
    {
        $precedente = $this->corrente;
        $this->corrente = $delega;

        try {
            return $lavoro();
        } finally {
            $this->corrente = $precedente;

            if ($delega !== null) {
                try {
                    $this->hub->aiRevocaDelega($delega);
                } catch (HubUnavailable) {
                    // Scade da sola: il tetto e le ore la chiudono comunque.
                }
            }
        }
    }

    public function corrente(): ?string
    {
        return $this->corrente;
    }
}
