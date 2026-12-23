<?php

namespace App\Events;

use App\Models\GrantProgram;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un bando è stato messo a catalogo, a mano o dal radar.
 *
 * Parte dopo il commit: chi ascolta (la lettura dei PDF) trova il bando.
 */
class GrantProgramCatalogued implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly GrantProgram $program,
        public readonly User $actor,
    ) {}
}
