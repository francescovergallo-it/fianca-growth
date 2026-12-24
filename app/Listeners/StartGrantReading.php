<?php

namespace App\Listeners;

use App\Events\GrantProgramCatalogued;
use App\Services\Grants\Reading\GrantReadingService;
use Throwable;

/**
 * Un bando entra in catalogo: partono da soli scaricamento e lettura, a nome
 * di chi ce l'ha messo.
 *
 * Laravel lo collega da solo all'evento dal tipo di `handle`: registrarlo anche
 * nel provider lo farebbe partire due volte.
 */
class StartGrantReading
{
    public function __construct(private readonly GrantReadingService $readings) {}

    public function handle(GrantProgramCatalogued $event): void
    {
        if (! config('fianca.grant_reading.enabled', true) || blank($event->program->official_url)) {
            return;
        }

        try {
            $this->readings->start($event->program, $event->actor);
        } catch (Throwable $exception) {
            // Il bando è già salvato: la lettura si può chiedere dalla sua pagina.
            report($exception);
        }
    }
}
