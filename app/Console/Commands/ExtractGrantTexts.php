<?php

namespace App\Console\Commands;

use App\Models\GrantProgramDocument;
use App\Services\Grants\Space\DocumentPages;
use Illuminate\Console\Command;

/**
 * Conserva il testo dei PDF arrivati prima dello Spazio AI. Si lancia una
 * volta sola, e rilanciarlo non cambia niente.
 */
class ExtractGrantTexts extends Command
{
    protected $signature = 'bandi:estrai-testi';

    protected $description = 'Conserva il testo dei PDF dei bandi già in archivio';

    public function handle(DocumentPages $pages): int
    {
        $done = 0;
        $empty = 0;

        // Uno alla volta: ogni PDF aperto occupa molta memoria.
        GrantProgramDocument::query()->withoutGlobalScopes()
            ->where('is_current', true)->where('text_status', GrantProgramDocument::TEXT_READABLE)
            ->lazyById(20)->each(function (GrantProgramDocument $document) use ($pages, &$done, &$empty): void {
                if (! $pages->isStored($document)) {
                    $pages->texts($document) === [] ? $empty++ : $done++;
                }
            });

        $this->info("Testi conservati: {$done}. Non riusciti: {$empty}.");

        return self::SUCCESS;
    }
}
