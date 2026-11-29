<?php

namespace App\Jobs\Middleware;

use App\Services\Hub\HubAiDelegation;
use Closure;

/**
 * Esegue il lavoro con la delega AI di chi l'ha avviato, e la restituisce
 * all'hub a lavoro finito (vedi `UsesHubAiDelegation`).
 */
class WithHubAiDelegation
{
    public function handle(object $job, Closure $next): mixed
    {
        $delega = property_exists($job, 'aiDelega') ? $job->aiDelega : null;

        return app(HubAiDelegation::class)->perIlLavoro($delega, fn () => $next($job));
    }
}
