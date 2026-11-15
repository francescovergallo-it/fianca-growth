<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTechCensusRequest;
use App\Models\Project;
use App\Models\TechCensus;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class TechCensusController extends Controller
{
    public function index(Project $project): Response
    {
        $project->load([
            'techCensusEntries:id,project_id,planning_stage,tool_category,asset_domain,tool_name,service_type,startup_cost,maintenance_cost,commercial_contact,vendor_company,existing_software,existing_hardware,backup_systems,cloud_external_services,quote_file_name,is_present,is_configured,is_actively_used,integration_with,criticality_reference,gap_notes,recommendation,created_at',
            'digitalChannels:id,project_id,channel_stage,channel_type,is_active,has_analytics,has_strategy,monthly_budget,performance_notes,gap_notes,created_at',
            'client:id,company_name',
            'processes:id,project_id,code,name,criticalities',
        ]);

        return Inertia::render('TechAssessment/Index', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client' => $project->client,
            ],
            'techCensusEntries' => $project->techCensusEntries,
            'digitalChannels' => $project->digitalChannels,
            'processes' => $project->processes
                ->map(fn ($process): array => [
                    'id' => $process->id,
                    'code' => $process->code,
                    'name' => $process->name,
                    'criticalities' => $process->criticalities,
                ])
                ->values(),
        ]);
    }

    public function store(StoreTechCensusRequest $request, Project $project)
    {
        $validated = $request->validated();

        if ($request->hasFile('quote_file')) {
            $file = $request->file('quote_file');
            $validated['quote_file_path'] = $file->store('tech-census-quotes', 'local');
            $validated['quote_file_name'] = $file->getClientOriginalName();
        }

        unset($validated['quote_file']);

        $project->techCensusEntries()->create($validated);

        return redirect()
            ->route('projects.tech-census.index', $project)
            ->with('success', 'Censimento tecnologico salvato.');
    }

    public function update(StoreTechCensusRequest $request, Project $project, TechCensus $techCensus)
    {
        abort_if((int) $techCensus->project_id !== (int) $project->id, 404);

        $validated = $request->validated();

        if ($request->hasFile('quote_file')) {
            $disk = Storage::disk('local');
            if (is_string($techCensus->quote_file_path) && $techCensus->quote_file_path !== '' && $disk->exists($techCensus->quote_file_path)) {
                $disk->delete($techCensus->quote_file_path);
            }

            $file = $request->file('quote_file');
            $validated['quote_file_path'] = $file->store('tech-census-quotes', 'local');
            $validated['quote_file_name'] = $file->getClientOriginalName();
        }

        unset($validated['quote_file']);
        $techCensus->update($validated);

        return redirect()
            ->route('projects.tech-census.index', $project)
            ->with('success', 'Voce tecnologica aggiornata.');
    }

    public function downloadQuote(Project $project, TechCensus $techCensus)
    {
        abort_if((int) $techCensus->project_id !== (int) $project->id, 404);
        abort_if(! is_string($techCensus->quote_file_path) || $techCensus->quote_file_path === '', 404);

        $disk = Storage::disk('local');
        abort_if(! $disk->exists($techCensus->quote_file_path), 404);

        return response($disk->get($techCensus->quote_file_path), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$techCensus->quote_file_name.'"',
        ]);
    }

    public function previewQuote(Project $project, TechCensus $techCensus)
    {
        abort_if((int) $techCensus->project_id !== (int) $project->id, 404);
        abort_if(! is_string($techCensus->quote_file_path) || $techCensus->quote_file_path === '', 404);

        $disk = Storage::disk('local');
        abort_if(! $disk->exists($techCensus->quote_file_path), 404);

        $mime = (string) ($disk->mimeType($techCensus->quote_file_path) ?: 'application/octet-stream');
        $isPreviewable = $mime === 'application/pdf' || str_starts_with($mime, 'image/');
        abort_if(! $isPreviewable, 415, 'Anteprima disponibile solo per PDF o immagini.');

        return response($disk->get($techCensus->quote_file_path), 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$techCensus->quote_file_name.'"',
        ]);
    }

    public function exportPdf(Request $request, Project $project)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);
        $mode = (string) $request->query('mode', 'full');
        $exportMode = $mode === 'compact' ? 'compact' : 'full';

        $project->load([
            'client:id,company_name',
            'techCensusEntries:id,project_id,planning_stage,tool_category,asset_domain,tool_name,service_type,startup_cost,maintenance_cost,commercial_contact,vendor_company,existing_software,existing_hardware,backup_systems,cloud_external_services,is_present,is_configured,is_actively_used,integration_with,criticality_reference,gap_notes,recommendation,created_at',
            'digitalChannels:id,project_id,channel_stage,channel_type,is_active,has_analytics,has_strategy,monthly_budget,performance_notes,gap_notes,created_at',
        ]);

        $pdf = Pdf::loadView('exports.tech-census', [
            'project' => $project,
            'techCensusEntries' => $project->techCensusEntries->sortBy('id')->values(),
            'digitalChannels' => $project->digitalChannels->sortBy('id')->values(),
            'generated_at' => now()->format('Y-m-d H:i'),
            'export_mode' => $exportMode,
        ])->setPaper('a4', 'portrait');

        $suffix = $exportMode === 'compact' ? '_sintetico' : '_completo';

        return $pdf->download('tecnologie_canali_progetto_'.$project->id.$suffix.'.pdf');
    }
}
