<?php

namespace App\Jobs;

use App\Models\NotionImportLog;
use App\Services\Integrations\Notion\NotionImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Import da Notion su richiesta, in coda.
 *
 * In coda perché un database con duecento righe vuol dire duecento richieste
 * a Notion a tre al secondo: oltre un minuto, che nessuna richiesta HTTP può
 * aspettare.
 *
 * L'esito non si perde: ogni riga finisce in `notion_import_logs` e si legge
 * dalla pagina Integrazioni. Il pulsante non deve restituire il risultato,
 * deve far partire il lavoro.
 */
class ImportFromNotionJob implements ShouldQueue
{
    use Queueable;

    /**
     * Un tentativo solo.
     *
     * Il service non propaga gli errori: li scrive nel registro. Ritentare
     * raddoppierebbe le richieste a Notion su un errore che quasi sempre è di
     * configurazione, e che riprovando non cambia.
     */
    public int $tries = 1;

    /**
     * @param  string|null  $target  null = tutte le direzioni
     */
    public function __construct(public readonly ?string $target = null) {}

    /**
     * Un import alla volta.
     *
     * Due import in parallelo sulle stesse note si contenderebbero le stesse
     * righe e consumerebbero il doppio del limite di frequenza di Notion.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('notion-import'))
                ->dontRelease()
                ->expireAfter(900),
        ];
    }

    public function handle(NotionImportService $import): void
    {
        if (! $import->isEnabled()) {
            return;
        }

        if ($this->target === null || $this->target === NotionImportLog::TARGET_MEETING_NOTES) {
            $import->importMeetingNotes();
        }

        if ($this->target === null || $this->target === NotionImportLog::TARGET_CRM) {
            $import->importCrm();
        }

        $import->pruneLogs();
    }
}
