<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\Project;
use App\Models\ProjectOrgChart;
use App\Services\Gemini\GeminiSurveyReportService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RedrawOrgChartWithGemini implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public function __construct(
        public int $projectId,
        public int $orgChartId,
    ) {}

    public function handle(GeminiSurveyReportService $surveyReportService): void
    {
        $project = Project::query()->with('client')->find($this->projectId);
        $orgChart = ProjectOrgChart::query()->find($this->orgChartId);
        if (! $project || ! $orgChart || (int) $orgChart->project_id !== (int) $project->id) {
            return;
        }

        $orgChart->update([
            'redraw_status' => 'processing',
            'redraw_error' => null,
        ]);

        $disk = Storage::disk('local');
        if (! is_string($orgChart->storage_path) || $orgChart->storage_path === '' || ! $disk->exists($orgChart->storage_path)) {
            $orgChart->update([
                'redraw_status' => 'failed',
                'redraw_error' => 'File organigramma originale non trovato.',
            ]);

            return;
        }

        $binary = (string) $disk->get($orgChart->storage_path);
        if ($binary === '') {
            $orgChart->update([
                'redraw_status' => 'failed',
                'redraw_error' => 'File organigramma vuoto o non leggibile.',
            ]);

            return;
        }

        $redraw = $surveyReportService->forProject($project)->redrawOrgChartDiagram(
            $binary,
            (string) ($orgChart->mime_type ?: 'application/pdf'),
            (string) $project->name
        );

        if (! is_array($redraw) || ! is_string($redraw['svg'] ?? null)) {
            $orgChart->update([
                'redraw_status' => 'failed',
                'redraw_error' => (string) ($surveyReportService->getLastErrorMessage() ?? 'Ridisegno automatico non disponibile.'),
            ]);

            return;
        }

        $sanitizedSvg = $this->sanitizeSvg((string) $redraw['svg']);
        if (! $sanitizedSvg) {
            $orgChart->update([
                'redraw_status' => 'failed',
                'redraw_error' => 'SVG generato non valido.',
            ]);

            return;
        }

        if (is_string($orgChart->redrawn_storage_path) && $orgChart->redrawn_storage_path !== '' && $disk->exists($orgChart->redrawn_storage_path)) {
            $backupPath = 'org-charts/redrawn/backups/org-chart-'.$orgChart->id.'-'.now()->format('Ymd_His').'-'.Str::random(6).'.svg';
            $disk->copy($orgChart->redrawn_storage_path, $backupPath);
        }

        $redrawnPath = 'org-charts/redrawn/org-chart-'.$orgChart->id.'-'.Str::random(8).'.svg';
        $disk->put($redrawnPath, $sanitizedSvg);

        $orgChart->update([
            'redrawn_storage_path' => $redrawnPath,
            'redraw_status' => 'ready',
            'redraw_error' => null,
            'redrawn_generated_at' => now(),
        ]);

        $this->syncOperators($project, $orgChart, $redraw);
    }

    private function sanitizeSvg(string $svg): ?string
    {
        $cleaned = trim($svg);
        $cleaned = preg_replace('/^```svg\s*|\s*```$/m', '', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);
        if (! str_contains($cleaned, '<svg') || ! str_contains($cleaned, '</svg>')) {
            return null;
        }

        $cleaned = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/on[a-z]+\s*=\s*"[^"]*"/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace("/on[a-z]+\s*=\s*'[^']*'/i", '', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    private function syncOperators(Project $project, ProjectOrgChart $orgChart, array $redraw): void
    {
        if (! $project->client) {
            return;
        }

        $operators = $redraw['operators'] ?? [];
        if (! is_array($operators)) {
            return;
        }

        foreach ($operators as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $fullName = trim((string) ($entry['full_name'] ?? ''));
            if ($fullName === '') {
                continue;
            }

            $role = trim((string) ($entry['role'] ?? ''));
            $department = trim((string) ($entry['department'] ?? ''));

            $existing = $project->client->operators()
                ->whereRaw('LOWER(full_name) = ?', [mb_strtolower($fullName)])
                ->first();

            if ($existing) {
                $updates = ['source_org_chart_id' => $orgChart->id];
                if ($existing->role === null && $role !== '') {
                    $updates['role'] = $role;
                }
                if ($existing->department === null && $department !== '') {
                    $updates['department'] = $department;
                }
                if (count($updates) > 1) {
                    $existing->update($updates);
                }

                continue;
            }

            $project->client->operators()->create([
                'source_org_chart_id' => $orgChart->id,
                'full_name' => $fullName,
                'role' => $role !== '' ? $role : null,
                'department' => $department !== '' ? $department : null,
                'is_active' => true,
            ]);
        }
    }
}
