<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSurveyResponsesRequest;
use App\Models\AiInteraction;
use App\Models\Project;
use App\Models\SurveyArea;
use App\Models\SurveyResponse;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Drive\GoogleDriveUploader;
use App\Services\Gemini\GeminiSurveyReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SurveyController extends Controller
{
    public function show(Project $project): Response
    {
        $project->load([
            'surveyResponses',
            'client:id,company_name,google_drive_folder_id',
            'grantReference:id,google_drive_folder_id',
        ]);

        $areas = SurveyArea::query()
            ->with(['questions' => fn ($query) => $query->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get()
            ->map(function (SurveyArea $area) use ($project): array {
                $filtered = $area->questions
                    ->filter(fn ($question) => (bool) $question->is_critical || ! empty($question->normative_ref))
                    ->sortByDesc(fn ($question) => (int) $question->is_critical)
                    ->take(6);

                return [
                    'id' => $area->id,
                    'code' => $area->code,
                    'name' => $area->name,
                    'questions' => $filtered->map(function ($question) use ($project): array {
                        $existing = $project->surveyResponses
                            ->firstWhere('question_id', $question->id);

                        return [
                            'id' => $question->id,
                            'code' => $question->code,
                            'question_text' => $question->question_text,
                            'question_type' => $question->question_type,
                            'options' => $question->options,
                            'normative_ref' => $question->normative_ref,
                            'is_critical' => (bool) $question->is_critical,
                            'existing_response' => $existing?->response_value,
                            'existing_notes' => $existing?->consultant_notes,
                        ];
                    }),
                ];
            });

        $latestSurveyAnalysis = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Analisi iniziale wizard ascolto%')
            ->latest('id')
            ->first();
        $latestAssistantReview = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Supporto compilazione wizard ascolto%')
            ->latest('id')
            ->first();

        return Inertia::render('Survey/Wizard', [
            'project' => $project->only(['id', 'name', 'current_phase']),
            'areas' => $areas,
            'latestAnalysis' => $latestSurveyAnalysis ? [
                'id' => $latestSurveyAnalysis->id,
                'response_received' => $latestSurveyAnalysis->response_received,
                'created_at' => optional($latestSurveyAnalysis->created_at)->format('Y-m-d H:i'),
            ] : null,
            'latestAssistantReview' => $latestAssistantReview ? [
                'response_received' => $latestAssistantReview->response_received,
                'created_at' => optional($latestAssistantReview->created_at)->format('Y-m-d H:i'),
            ] : null,
        ]);
    }

    public function store(StoreSurveyResponsesRequest $request, Project $project)
    {
        $rows = collect($request->validated('responses'))
            ->map(function (array $response) use ($project): array {
                $score = $this->calculateScore($response['response_value'] ?? null);

                return [
                    'project_id' => $project->id,
                    'question_id' => $response['question_id'],
                    'response_value' => $response['response_value'] ?? null,
                    'response_score' => $score,
                    'consultant_notes' => $response['consultant_notes'] ?? null,
                    'is_gap' => $score !== null ? $score < 30 : false,
                    'gap_severity' => $score !== null && $score < 10 ? 'critical' : null,
                    'updated_at' => now(),
                    'created_at' => now(),
                ];
            })
            ->all();

        SurveyResponse::query()->upsert(
            $rows,
            ['project_id', 'question_id'],
            ['response_value', 'response_score', 'consultant_notes', 'is_gap', 'gap_severity', 'updated_at']
        );

        return redirect()
            ->route('projects.ascolto', $project)
            ->with('success', 'Risposte del questionario salvate.');
    }

    public function finalize(
        Project $project,
        GoogleDriveUploader $driveUploader,
        DriveFolderProvisioner $drive,
        GeminiSurveyReportService $surveyReportService
    ) {
        $project->load([
            'surveyResponses.question:id,area_id,question_text,normative_ref',
            'surveyResponses.question.area:id,name',
            'client:id,company_name,google_drive_folder_id',
            'grantReference:id,google_drive_folder_id',
        ]);

        if ($project->surveyResponses->isEmpty()) {
            return redirect()
                ->route('projects.ascolto', $project)
                ->with('error', 'Nessuna risposta disponibile: compila e salva prima il Wizard Ascolto.');
        }

        $areas = $project->surveyResponses
            ->filter(fn (SurveyResponse $response) => $response->question !== null && $response->question->area !== null)
            ->groupBy(fn (SurveyResponse $response) => $response->question->area->name)
            ->map(function ($responses, $areaName): array {
                return [
                    'name' => (string) $areaName,
                    'questions' => $responses
                        ->sortBy(fn (SurveyResponse $response) => $response->question->id)
                        ->values()
                        ->map(fn (SurveyResponse $response): array => [
                            'question_text' => (string) ($response->question?->question_text ?? ''),
                            'normative_ref' => (string) ($response->question?->normative_ref ?? ''),
                            'response_value' => (string) ($response->response_value ?? ''),
                            'consultant_notes' => (string) ($response->consultant_notes ?? ''),
                        ])
                        ->all(),
                ];
            })
            ->values()
            ->all();

        $pdf = Pdf::loadView('exports.survey-summary', [
            'project' => $project,
            'areas' => $areas,
            'generated_at' => now()->format('Y-m-d H:i'),
        ])->setPaper('a4', 'portrait');

        $pdfBinary = $pdf->output();
        $pdfName = 'wizard_ascolto_'.$project->id.'_'.now()->format('Ymd_His').'.pdf';

        $driveFolderId = (string) (
            $project->google_drive_folder_id
            ?: $project->grantReference?->google_drive_folder_id
            ?: $project->client?->google_drive_folder_id
            ?: ''
        );

        $driveUpload = null;
        $driveAllowed = $drive->allowsClientDocuments();
        if ($driveAllowed && $driveFolderId !== '') {
            $driveUpload = $driveUploader->uploadContentToFolder(
                $driveFolderId,
                $pdfName,
                $pdfBinary,
                'application/pdf'
            );
        }

        $analysis = $surveyReportService->forProject($project)->analyzeSurveyPdf(
            $pdfBinary,
            'Modello 4A con focus AI, Marketing e conformita` UNI/EN/ISO.'
        );

        $analysisText = is_array($analysis)
            ? json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            : 'Analisi Gemini non disponibile.';

        AiInteraction::query()->create([
            'tenant_id' => (string) ($project->tenant_id ?? 'default'),
            'project_id' => $project->id,
            'interaction_type' => 'custom',
            'prompt_sent' => 'Analisi iniziale wizard ascolto - criticita` e miglioramenti 4A',
            'response_received' => (string) $analysisText,
            'model_used' => (string) (is_array($analysis) ? ($analysis['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')) : config('services.gemini.model', 'gemini-2.5-flash')),
        ]);

        $driveMessage = match (true) {
            $driveUpload !== null => 'PDF salvato su Google Drive con successo.',
            ! $driveAllowed => 'PDF generato e non copiato sul Drive: la copia dei documenti dei clienti è spenta.',
            $driveFolderId === '' => 'PDF generato ma cartella Drive non configurata.',
            default => 'PDF generato ma upload Drive non riuscito.',
        };

        return redirect()
            ->route('projects.ascolto', $project)
            ->with('success', $driveMessage.' Relazione iniziale Gemini generata.');
    }

    public function assistCompilation(
        Request $request,
        Project $project,
        GeminiSurveyReportService $surveyReportService
    ) {
        $validated = $request->validate([
            'focus' => ['nullable', 'string', 'max:1000'],
            'responses' => ['required', 'array', 'min:1'],
            'responses.*.question_id' => ['nullable'],
            'responses.*.response_value' => ['nullable'],
            'responses.*.consultant_notes' => ['nullable'],
        ]);

        $analysis = $surveyReportService->forProject($project)->reviewCompilationDraft(
            'Wizard Ascolto',
            ['responses' => $validated['responses']],
            (string) ($validated['focus'] ?? '')
        );

        if (! is_array($analysis)) {
            return back()->with('error', (string) ($surveyReportService->getLastErrorMessage() ?? 'Gemini non disponibile per la revisione del wizard.'));
        }

        $payload = json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        AiInteraction::query()->create([
            'tenant_id' => (string) ($project->tenant_id ?? 'default'),
            'project_id' => $project->id,
            'interaction_type' => 'custom',
            'prompt_sent' => 'Supporto compilazione wizard ascolto',
            'response_received' => is_string($payload) ? $payload : 'Risposta non serializzabile',
            'model_used' => (string) ($analysis['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')),
        ]);

        return back()->with('success', 'Suggerimenti Gemini per il Wizard Ascolto aggiornati.');
    }

    private function calculateScore(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = mb_strtolower(trim($value));

        return match ($normalized) {
            'yes', 'si', 'sì' => 100,
            'partial', 'parziale' => 50,
            'no' => 0,
            '1' => 20,
            '2' => 40,
            '3' => 60,
            '4' => 80,
            '5' => 100,
            default => null,
        };
    }
}
