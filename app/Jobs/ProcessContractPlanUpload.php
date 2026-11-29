<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\AiInteraction;
use App\Models\ProjectContractUpload;
use App\Services\Gemini\GeminiContractPlannerService;
use App\Support\SecretSanitizer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessContractPlanUpload implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public function __construct(public int $uploadId) {}

    public function handle(GeminiContractPlannerService $planner): void
    {
        $upload = ProjectContractUpload::query()->with('project')->find($this->uploadId);
        if (! $upload || ! $upload->project) {
            return;
        }

        $upload->update(['processing_status' => 'processing']);

        try {
            $disk = Storage::disk('local');
            if (! $disk->exists($upload->storage_path)) {
                $upload->update([
                    'processing_status' => 'error',
                    'extracted_json' => [
                        'error_message' => 'File non trovato nello storage locale.',
                    ],
                ]);

                return;
            }

            $binary = $disk->get($upload->storage_path);
            $parsed = $planner->forProject($upload->project)
                ->extractPlanFromDocument($binary, (string) ($upload->mime_type ?: 'application/pdf'));
            if (! is_array($parsed)) {
                $upload->update([
                    'processing_status' => 'error',
                    'extracted_json' => [
                        'error_message' => (string) ($planner->getLastErrorMessage() ?: 'Gemini non ha prodotto un output valido.'),
                    ],
                ]);

                return;
            }

            $tasks = collect($parsed['tasks'] ?? [])->filter(fn ($row) => is_array($row))->values();

            foreach ($tasks as $task) {
                $parent = $upload->project->actionPlans()->create([
                    'source_contract_upload_id' => $upload->id,
                    'title' => (string) ($task['title'] ?? 'Azione da contratto'),
                    'description' => (string) ($task['description'] ?? ''),
                    'expected_output' => (string) ($task['expected_output'] ?? ''),
                    'planned_days' => is_numeric($task['planned_days'] ?? null) ? (float) $task['planned_days'] : null,
                    'contractual_scope' => (string) ($task['scope'] ?? ''),
                    'contractual_quote_item' => (string) ($task['quote_item'] ?? ''),
                    'is_generated_from_contract' => true,
                    'priority' => 'medium',
                    'status' => 'planned',
                    'progress_percentage' => 0,
                ]);

                $subActions = collect($task['sub_actions'] ?? [])->filter(fn ($item) => is_string($item) && trim($item) !== '');
                foreach ($subActions as $subAction) {
                    $upload->project->actionPlans()->create([
                        'parent_action_plan_id' => $parent->id,
                        'source_contract_upload_id' => $upload->id,
                        'title' => trim($subAction),
                        'description' => '',
                        'expected_output' => '',
                        'planned_days' => null,
                        'contractual_scope' => (string) ($task['scope'] ?? ''),
                        'contractual_quote_item' => (string) ($task['quote_item'] ?? ''),
                        'is_generated_from_contract' => true,
                        'priority' => 'medium',
                        'status' => 'planned',
                        'progress_percentage' => 0,
                    ]);
                }
            }

            $upload->update([
                'processing_status' => 'completed',
                'extracted_json' => $parsed,
                'processed_at' => now(),
            ]);

            AiInteraction::query()->create([
                'tenant_id' => $upload->project->tenant_id,
                'project_id' => $upload->project_id,
                'interaction_type' => 'custom',
                'prompt_sent' => 'Estrazione piano task da preventivo/contratto',
                'response_received' => (string) ($parsed['_raw_response'] ?? json_encode($parsed)),
                'model_used' => (string) ($parsed['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')),
            ]);
        } catch (\Throwable $exception) {
            $message = SecretSanitizer::sanitize($exception->getMessage());
            $upload->update([
                'processing_status' => 'error',
                'extracted_json' => [
                    'error_message' => $message,
                ],
            ]);
            Log::error('Errore processazione preventivo/contratto', [
                'upload_id' => $upload->id,
                'message' => $message,
            ]);
        }
    }
}
