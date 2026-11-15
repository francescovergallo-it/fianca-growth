<?php

namespace App\Services\Automation;

use App\Models\Client;
use App\Models\Project;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use App\Services\Gemini\GeminiVisuraExtractor;

class VisuraAutomationService
{
    private ?string $lastIngestReason = null;

    public function __construct(
        private readonly GoogleDriveVisuraFetcher $driveVisuraFetcher,
        private readonly GeminiVisuraExtractor $geminiVisuraExtractor,
    ) {}

    public function ingestFromLatestVisura(Project $project, Client $client): ?array
    {
        $this->lastIngestReason = null;

        $document = $this->driveVisuraFetcher->fetchLatestVisuraDocument(
            $client->google_drive_folder_id,
            $client->company_name
        );

        if ($document === null) {
            $this->lastIngestReason = $this->driveVisuraFetcher->getLastFailureReason() ?? 'Nessun documento visura trovato.';

            return null;
        }

        if (($project->last_visura_drive_file_id ?? null) === ($document['file_id'] ?? null)) {
            $this->lastIngestReason = 'Nessun file nuovo disponibile: la visura piu` recente e` gia` stata elaborata.';

            return null;
        }

        $census = $this->geminiVisuraExtractor->extractCompanyCensusData($document, project: $project);
        if (! $census) {
            $this->lastIngestReason = $project->client?->ai_processing_consent
                ? 'Documento trovato ma estrazione dati non riuscita (contenuto non interpretabile).'
                : 'Estrazione non eseguita: manca il consenso del cliente al trattamento tramite AI.';

            return null;
        }

        return [
            ...$census,
            '_visura_file_id' => $document['file_id'] ?? null,
        ];
    }

    public function getLastIngestReason(): ?string
    {
        return $this->lastIngestReason;
    }
}
