<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\AiInteraction;
use App\Models\Project;
use App\Services\Automation\VisuraAutomationService;
use App\Services\Clients\VisuraStructure;
use App\Support\SecretSanitizer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Un tentativo solo: la lettura si paga, e ripeterla lo decide una persona.
 */
class IngestVisuraFromDrive implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public int $tries = 1;

    /** Più dell'attesa massima della risposta dell'AI, altrimenti si paga e si butta. */
    public int $timeout = 300;

    public function __construct(
        public int $projectId,
    ) {}

    /** Interrotta a metà: senza questo il progetto resterebbe «in lettura» per sempre. */
    public function failed(?Throwable $exception): void
    {
        Project::query()->withoutGlobalScopes()->whereKey($this->projectId)
            ->whereIn('visura_sync_status', ['queued', 'processing'])
            ->update(['visura_sync_status' => 'error']);
    }

    public function handle(VisuraAutomationService $automationService): void
    {
        $project = Project::query()->with('client')->find($this->projectId);

        if (! $project || ! $project->client) {
            Log::warning('Ingest visura saltato: progetto o cliente non trovato.', [
                'project_id' => $this->projectId,
            ]);

            return;
        }

        try {
            $project->update(['visura_sync_status' => 'processing']);

            $census = $automationService->ingestFromLatestVisura($project, $project->client);

            if ($census === null) {
                $reason = $automationService->getLastIngestReason()
                    ?? 'Nessun dato estraibile dalla visura o nessun file nuovo disponibile.';
                $safeReason = SecretSanitizer::sanitize($reason);

                Log::info('Ingest visura completato senza estrazione dati.', [
                    'project_id' => $project->id,
                    'reason' => $safeReason,
                ]);
                AiInteraction::query()->create([
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'interaction_type' => 'custom',
                    'prompt_sent' => 'Ingest visura da Google Drive',
                    'response_received' => $safeReason,
                    'model_used' => config('services.gemini.model', 'gemini-2.5-flash'),
                ]);
                $project->update(['visura_sync_status' => 'error']);

                return;
            }

            $normalizedVat = $this->normalizeVatOrFiscal($census['vat_number'] ?? null);
            $normalizedFiscalCode = $this->normalizeVatOrFiscal($census['fiscal_code'] ?? null);
            $normalizedPec = $this->normalizePec($census['pec'] ?? null);
            $normalizedAteco = $this->normalizeAteco($census['ateco_code'] ?? null);

            $project->client->update(array_filter([
                'company_name' => $census['company_name'] ?? null,
                'vat_number' => $normalizedVat,
                'fiscal_code' => $normalizedFiscalCode,
                'rea_number' => $census['rea_number'] ?? null,
                'legal_form' => $census['legal_form'] ?? null,
                'ateco_code' => $normalizedAteco,
                'ateco_description' => $census['ateco_description'] ?? null,
                'share_capital' => is_numeric($census['share_capital'] ?? null) ? (float) $census['share_capital'] : null,
                'registered_office_address' => $census['registered_office_address'] ?? null,
                'registered_office_city' => $census['registered_office_city'] ?? null,
                'registered_office_province' => $census['registered_office_province'] ?? null,
                'city' => $census['city'] ?? null,
                'province' => $census['province'] ?? null,
                'pec' => $normalizedPec,
            ], fn ($value) => $value !== null && $value !== ''));

            app(VisuraStructure::class)->fillEmpty($project->client, $census);

            $project->update([
                'name' => $this->normalizeProjectName($project->name, $census['company_name'] ?? null),
                'last_visura_drive_file_id' => $census['_visura_file_id'] ?? $project->last_visura_drive_file_id,
                'last_visura_synced_at' => now(),
                'visura_sync_status' => 'synced',
            ]);

            AiInteraction::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'interaction_type' => 'custom',
                'prompt_sent' => 'Ingest visura da Google Drive',
                // Nomi e quote dei soci stanno nella scheda, non anche nel registro.
                'response_received' => (string) json_encode(array_diff_key($census, ['_raw_response' => true, 'persone_e_soci' => true]), JSON_UNESCAPED_UNICODE),
                'model_used' => $census['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash'),
            ]);
        } catch (Throwable $exception) {
            $project->update(['visura_sync_status' => 'error']);
            Log::error('Errore ingest visura da Drive.', [
                'project_id' => $project->id,
                'message' => SecretSanitizer::sanitize($exception->getMessage()),
            ]);
            AiInteraction::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'interaction_type' => 'custom',
                'prompt_sent' => 'Ingest visura da Google Drive',
                'response_received' => 'Errore: '.SecretSanitizer::sanitize($exception->getMessage()),
                'model_used' => config('services.gemini.model', 'gemini-2.5-flash'),
            ]);
        }
    }

    private function normalizeVatOrFiscal(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value) ?? '');

        return $clean !== '' ? $clean : null;
    }

    private function normalizePec(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $clean = strtolower(trim($value));

        return filter_var($clean, FILTER_VALIDATE_EMAIL) ? $clean : null;
    }

    private function normalizeAteco(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $clean = preg_replace('/[^0-9\.]/', '', $value) ?? '';

        return $clean !== '' ? $clean : null;
    }

    private function normalizeProjectName(string $currentName, ?string $companyName): string
    {
        if (! $companyName || trim($companyName) === '') {
            return $currentName;
        }

        if (str_contains(mb_strtolower($currentName), mb_strtolower(trim($companyName)))) {
            return $currentName;
        }

        return "Censimento {$companyName}";
    }
}
