<?php

namespace App\Services\Ai\Assistant;

use App\Enums\AssistantChannel;
use App\Services\Ai\Assistant\Contracts\ToolCatalogue;

/**
 * Quale catalogo vale per quale canale.
 *
 * Un `match` su una riga, e sta in una classe sua per una ragione precisa:
 * è il punto in cui si decide che il cliente non può chiamare gli strumenti
 * dello studio. Scritto dentro l'orchestrazione sarebbe stato una riga in
 * mezzo ad altre cinquanta; qui è una decisione che si legge, si trova
 * cercando, e ha un test con il suo nome.
 */
class ToolCatalogues
{
    public function __construct(
        private readonly ToolRegistry $staff,
        private readonly ClientToolRegistry $client,
    ) {}

    public function for(AssistantChannel $channel): ToolCatalogue
    {
        return $channel->isClientFacing() ? $this->client : $this->staff;
    }
}
