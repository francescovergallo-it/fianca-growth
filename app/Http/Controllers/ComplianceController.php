<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreComplianceStatusRequest;
use App\Jobs\IngestVisuraFromDrive;
use App\Models\AiInteraction;
use App\Models\ComplianceStatus;
use App\Models\NormativeReference;
use App\Models\Project;
use Inertia\Inertia;
use Inertia\Response;

class ComplianceController extends Controller
{
    public function index(Project $project): Response
    {
        $project->load(['client:id,company_name,company_size,sector,google_drive_folder_id', 'client.operators:id,client_id,full_name,role,department,is_active']);

        $allNorms = NormativeReference::query()
            ->availableTo($project->tenant_id)
            ->orderByDesc('is_mandatory')
            ->orderBy('id')
            ->get();
        $applicableNorms = $allNorms->filter(function (NormativeReference $norm) use ($project): bool {
            $sizes = $norm->applicable_sizes;
            $sectors = $norm->applicable_sectors;

            $sizeAllowed = empty($sizes) || in_array($project->client?->company_size, $sizes, true);
            $sectorAllowed = empty($sectors) || in_array($project->client?->sector, $sectors, true);

            return $sizeAllowed && $sectorAllowed;
        })->values();

        $statuses = ComplianceStatus::query()
            ->where('project_id', $project->id)
            ->get()
            ->keyBy('normative_id');
        $statusNormIds = $statuses->keys()->filter()->map(fn ($id): int => (int) $id)->all();
        $normsInUse = $allNorms->whereIn('id', $statusNormIds);
        $displayNorms = $applicableNorms->merge($normsInUse)->unique('id')->values();
        $lastVisuraIngestInteraction = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('prompt_sent', 'Ingest visura da Google Drive')
            ->latest('id')
            ->first(['response_received', 'created_at']);

        return Inertia::render('Compliance/Index', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client' => $project->client,
                'visura_sync_status' => $project->visura_sync_status,
                'last_visura_synced_at' => optional($project->last_visura_synced_at)?->toDateTimeString(),
                'last_visura_drive_file_id' => $project->last_visura_drive_file_id,
                'last_visura_ingest_message' => $lastVisuraIngestInteraction?->response_received,
                'last_visura_ingest_at' => optional($lastVisuraIngestInteraction?->created_at)?->toDateTimeString(),
            ],
            'norms' => $displayNorms->map(fn (NormativeReference $norm): array => [
                'id' => $norm->id,
                'code' => $norm->code,
                'name' => $norm->name,
                'category' => $norm->category,
                'description' => $norm->description,
                'applies_to' => $norm->applies_to,
                'is_mandatory' => $norm->is_mandatory,
                'is_custom' => $norm->tenant_id !== NormativeReference::PLATFORM,
                'status' => $statuses[$norm->id]->status ?? 'to_verify',
                'coverage_type' => $statuses[$norm->id]->coverage_type ?? 'integration_needed',
                'evidence_status' => $statuses[$norm->id]->evidence_status ?? 'missing',
                'owner' => $statuses[$norm->id]->owner ?? '',
                'due_date' => optional($statuses[$norm->id]->due_date ?? null)?->format('Y-m-d'),
                'document_links' => $statuses[$norm->id]->document_links ?? '',
            ])->all(),
            'operators' => $project->client
                ? $project->client->operators
                    ->sortBy('full_name')
                    ->values()
                    ->map(fn ($operator): array => [
                        'id' => $operator->id,
                        'full_name' => $operator->full_name,
                        'role' => $operator->role,
                        'department' => $operator->department,
                        'is_active' => (bool) $operator->is_active,
                    ])
                : [],
        ]);
    }

    public function store(StoreComplianceStatusRequest $request, Project $project)
    {
        $normativeId = $request->validated('normative_id');
        if (! $normativeId) {
            $name = trim((string) $request->validated('custom_norm_name', ''));
            if ($name === '') {
                return redirect()
                    ->route('projects.compliance.index', $project)
                    ->with('error', 'Se non selezioni una norma esistente, inserisci almeno il nome della norma da aggiungere.');
            }

            $code = trim((string) $request->validated('custom_norm_code', ''));
            if ($code === '') {
                $code = 'CUSTOM_'.strtoupper(substr(sha1($name), 0, 8));
            }

            // Se il codice c'è già, tra le comuni o tra quelle dello studio, si
            // usa quella norma. Altrimenti nasce solo per questo studio.
            $norm = NormativeReference::query()
                ->availableTo($project->tenant_id)
                ->where('code', $code)
                ->first()
                ?? NormativeReference::query()->create([
                    'tenant_id' => $project->tenant_id,
                    'code' => $code,
                    'name' => $name,
                    'category' => $request->validated('custom_norm_category', 'altro'),
                    'description' => 'Norma inserita manualmente da compliance operativa.',
                    'is_mandatory' => false,
                ]);
            $normativeId = $norm->id;
        }

        ComplianceStatus::query()->updateOrCreate(
            [
                'project_id' => $project->id,
                'normative_id' => $normativeId,
            ],
            [
                'status' => $request->validated('status'),
                'coverage_type' => $request->validated('coverage_type', 'integration_needed'),
                'evidence_status' => $request->validated('evidence_status', 'missing'),
                'evidence' => $request->validated('evidence'),
                'document_links' => $request->validated('document_links'),
                'gap_description' => $request->validated('gap_description'),
                'recommended_action' => $request->validated('recommended_action'),
                'priority' => $request->validated('priority', 'medium'),
                'phase_detected' => $request->validated('phase_detected', 'ascolto'),
                'owner' => $request->validated('owner'),
                'due_date' => $request->validated('due_date'),
            ]
        );

        return redirect()
            ->route('projects.compliance.index', $project)
            ->with('success', 'Stato conformita aggiornato.');
    }

    public function autoIngestFromDrive(Project $project)
    {
        if (! $project->client || ! is_string($project->client->google_drive_folder_id) || trim($project->client->google_drive_folder_id) === '') {
            return redirect()
                ->route('projects.compliance.index', $project)
                ->with('error', 'Impossibile avviare ingest visura: imposta prima la cartella Google Drive nel profilo cliente.');
        }

        dispatch((new IngestVisuraFromDrive($project->id))->conAiDiChiLoChiede());
        $project->update(['visura_sync_status' => 'queued']);

        return redirect()
            ->route('projects.compliance.index', $project)
            ->with('success', 'Ingest automatico visura avviato in background.');
    }
}
