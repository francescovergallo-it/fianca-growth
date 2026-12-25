<?php

namespace App\Jobs\Concerns;

use App\Jobs\Middleware\WithHubAiDelegation;
use App\Services\Hub\HubAiDelegation;

/**
 * Un lavoro in coda che usa l'AI a nome della persona che l'ha avviato.
 *
 * Con l'AI dall'hub (AVVISO_MODULI_ai.md) un lavoro in coda non ha il
 * gettone di nessuno: mentre la persona è ancora collegata, al momento di
 * mettere il lavoro in coda, si chiede all'hub una delega breve e a tetto
 * (`conAiDiChiLoChiede()`), e il lavoro la usa e la restituisce.
 *
 * Il lavoro che usa questo tratto è `ShouldBeEncrypted`: la delega sta nel
 * suo payload, nella tabella `jobs`, e non deve stare in chiaro.
 */
trait UsesHubAiDelegation
{
    public ?string $aiDelega = null;

    /** Da chiamare prima di mettere in coda, dentro la richiesta della persona. */
    public function conAiDiChiLoChiede(float $tettoEur = 2.0): static
    {
        $this->aiDelega = app(HubAiDelegation::class)->richiedi(tettoEur: $tettoEur);

        return $this;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WithHubAiDelegation];
    }
}
