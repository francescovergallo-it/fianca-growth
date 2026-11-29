<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\Project;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use App\Services\Gemini\GeminiContractPlannerService;
use App\Support\SecretSanitizer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class AnalyzeClosedGrantPractice implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public function __construct(
        public int $projectId,
        public string $contextNotes = '',
    ) {}

    public function handle(
        GoogleDriveVisuraFetcher $driveFetcher,
        GeminiContractPlannerService $planner
    ): void {
        $project = Project::query()
            ->with([
                'grantReference:id,closed_practice_drive_file_id',
                'actionPlans:id,project_id,parent_action_plan_id,title,description,expected_output,planned_days,contractual_scope,contractual_quote_item',
            ])
            ->find($this->projectId);

        if (! $project) {
            Log::warning('Analisi pratica evasa saltata: progetto non trovato.', [
                'project_id' => $this->projectId,
            ]);

            return;
        }

        try {
            $project->update([
                'grant_practice_analysis_status' => 'processing',
                'grant_practice_analysis_error' => null,
            ]);

            $closedFileId = trim((string) ($project->grantReference?->closed_practice_drive_file_id ?? ''));
            if ($closedFileId === '') {
                $project->update([
                    'grant_practice_analysis_status' => 'error',
                    'grant_practice_analysis_error' => 'File ID pratica evasa non configurato nel bando associato.',
                ]);

                return;
            }

            $document = $driveFetcher->fetchDocumentByFileId($closedFileId);
            if (! is_array($document)) {
                $project->update([
                    'grant_practice_analysis_status' => 'error',
                    'grant_practice_analysis_error' => (string) ($driveFetcher->getLastFailureReason() ?? 'Impossibile leggere la pratica evasa da Drive.'),
                ]);

                return;
            }

            $tasks = $project->actionPlans
                ->whereNull('parent_action_plan_id')
                ->sortBy('id')
                ->values()
                ->map(fn ($task): array => [
                    'title' => $task->title,
                    'description' => $task->description,
                    'expected_output' => $task->expected_output,
                    'planned_days' => $task->planned_days,
                    'scope' => $task->contractual_scope,
                    'quote_item' => $task->contractual_quote_item,
                ])
                ->all();

            $analysis = $planner->forProject($project)->summarizeClosedGrantPractice(
                (string) $document['content'],
                (string) ($document['mime_type'] ?? 'application/pdf'),
                $tasks,
                $this->contextNotes
            );

            if (! is_array($analysis)) {
                $project->update([
                    'grant_practice_analysis_status' => 'error',
                    'grant_practice_analysis_error' => (string) ($planner->getLastErrorMessage() ?? 'Gemini non ha prodotto un riepilogo valido.'),
                ]);

                return;
            }

            $payload = json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $project->aiInteractions()->create([
                'tenant_id' => (string) ($project->tenant_id ?? 'default'),
                'interaction_type' => 'custom',
                'prompt_sent' => 'Analisi pratica evasa - confronto contratto e task',
                'response_received' => is_string($payload) ? $payload : 'Analisi non serializzabile',
                'model_used' => (string) ($analysis['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')),
            ]);

            $project->update([
                'grant_practice_analysis_status' => 'completed',
                'grant_practice_analysis_error' => null,
                'grant_practice_analysis_completed_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            $safe = SecretSanitizer::sanitize($exception->getMessage());
            $project->update([
                'grant_practice_analysis_status' => 'error',
                'grant_practice_analysis_error' => $safe,
            ]);
            Log::error('Errore analisi pratica evasa in queue.', [
                'project_id' => $project->id,
                'message' => $safe,
            ]);
        }
    }
}
