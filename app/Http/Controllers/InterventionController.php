<?php

namespace App\Http\Controllers;

use App\Models\Intervention;
use App\Models\InterventionReport;
use App\Models\ProcessMap;
use App\Models\Project;
use App\Rules\FourDigitYear;
use App\Services\Intervention\MasterInterventionsImporter;
use App\Services\InterventionGeneratorService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class InterventionController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $processCount = $project->processes()->count();
        $lastAi = Intervention::query()
            ->where('project_id', $project->id)
            ->where('source', 'ai')
            ->max('ai_generated_at');

        $interventions = Intervention::query()
            ->where('project_id', $project->id)
            ->orderBy('sequence_number')
            ->get();

        $kpi = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
        foreach ($interventions as $item) {
            $lvl = (int) $item->priority_level;
            if (isset($kpi[$lvl])) {
                $kpi[$lvl]++;
            }
        }

        $processCodes = ProcessMap::query()
            ->where('project_id', $project->id)
            ->whereNotNull('code')
            ->orderBy('code')
            ->pluck('code', 'id')
            ->all();

        return Inertia::render('Interventions/Index', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client_name' => $project->client?->company_name,
            ],
            'processCount' => $processCount,
            'lastAiGeneratedAt' => $lastAi ? (string) $lastAi : null,
            'interventions' => $interventions->map(fn (Intervention $i): array => $this->mapIntervention($i))->values(),
            'kpi' => $kpi,
            'areaOptions' => $this->areaOptions(),
            'processCodes' => $processCodes,
            'filters' => [
                'area_code' => (string) $request->string('area_code'),
                'priority_level' => (string) $request->string('priority_level'),
                'status' => (string) $request->string('status'),
                'operator_name' => (string) $request->string('operator_name'),
            ],
        ]);
    }

    public function importMaster(Project $project, MasterInterventionsImporter $importer)
    {
        try {
            $result = $importer->import($project);
        } catch (\Throwable $e) {
            return back()->with('error', 'Import MASTER non riuscito: '.$e->getMessage());
        }

        return back()->with('success', sprintf(
            'Import MASTER completato: %d interventi inseriti, %d saltati (su %d).',
            $result['inserted'],
            $result['skipped'],
            $result['total']
        ));
    }

    public function generate(Request $request, Project $project, InterventionGeneratorService $generator)
    {
        if ($project->processes()->count() < 1) {
            return back()->with('error', 'Carica almeno una scheda processo prima di generare le priorità.');
        }

        $result = $generator->generateForProject($project);
        if ($result->created === 0 && $generator->getLastErrorMessage()) {
            return back()->with('error', $generator->getLastErrorMessage());
        }

        return back()->with('success', sprintf(
            'Generazione completata: %d interventi proposti (%d immediati, %d breve, %d medio, %d strutturali). %d interventi preservati.',
            $result->created,
            $result->countsByLevel[1] ?? 0,
            $result->countsByLevel[2] ?? 0,
            $result->countsByLevel[3] ?? 0,
            $result->countsByLevel[4] ?? 0,
            $result->preserved
        ));
    }

    public function store(Request $request, Project $project, InterventionGeneratorService $generator)
    {
        $validated = $this->validateIntervention($request);

        $maxSeq = (int) Intervention::query()->where('project_id', $project->id)->max('sequence_number');

        Intervention::query()->create([
            ...$validated,
            'project_id' => $project->id,
            'sequence_number' => $maxSeq + 1,
            'source' => 'manual',
            'priority_overridden' => true,
        ]);

        $generator->resequenceProject($project->id);

        return back()->with('success', 'Intervento manuale aggiunto.');
    }

    public function update(Request $request, Project $project, Intervention $intervention, InterventionGeneratorService $generator)
    {
        abort_if($intervention->project_id !== $project->id, 404);

        $validated = $this->validateIntervention($request);
        if (isset($validated['priority_level']) && (int) $validated['priority_level'] !== (int) $intervention->priority_level) {
            $validated['priority_overridden'] = true;
        }

        $intervention->update($validated);
        $generator->resequenceProject($project->id);

        return back()->with('success', 'Intervento aggiornato.');
    }

    public function destroy(Project $project, Intervention $intervention)
    {
        abort_if($intervention->project_id !== $project->id, 404);
        $intervention->delete();

        return back()->with('success', 'Intervento eliminato.');
    }

    public function reorder(Request $request, Project $project)
    {
        $validated = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['integer', 'exists:interventions,id'],
        ]);

        $ids = $validated['order'];
        $seq = 1;
        foreach ($ids as $id) {
            Intervention::query()
                ->where('project_id', $project->id)
                ->whereKey($id)
                ->update(['sequence_number' => $seq++]);
        }

        return back()->with('success', 'Ordine interventi aggiornato.');
    }

    public function exportPdf(Request $request, Project $project): HttpResponse
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $validated = $request->validate([
            'report_name' => ['required', 'string', 'max:200'],
            'client_name' => ['required', 'string', 'max:200'],
            'report_period' => ['nullable', 'string', 'max:100'],
            'consultant_note' => ['nullable', 'string', 'max:1000'],
            'filter_areas' => ['nullable', 'array'],
            'filter_areas.*' => ['string', 'max:10'],
            'filter_levels' => ['nullable', 'array'],
            'filter_levels.*' => ['integer', 'between:1,4'],
            'filter_status' => ['nullable', 'array'],
            'filter_status.*' => ['string', 'in:proposed,confirmed,in_progress,done,skipped'],
            'confirmed_only' => ['nullable', 'boolean'],
        ]);

        $query = Intervention::query()
            ->where('project_id', $project->id)
            ->orderBy('priority_level')
            ->orderBy('sequence_number');

        if (! empty($validated['filter_areas'])) {
            $query->whereIn('area_code', $validated['filter_areas']);
        }
        if (! empty($validated['filter_levels'])) {
            $query->whereIn('priority_level', $validated['filter_levels']);
        }
        if (! empty($validated['filter_status'])) {
            $query->whereIn('status', $validated['filter_status']);
        } elseif ($request->boolean('confirmed_only')) {
            $query->whereIn('status', ['confirmed', 'in_progress', 'done']);
        }

        $interventions = $query->get();
        if ($interventions->isEmpty()) {
            return redirect()
                ->route('projects.interventions.index', $project)
                ->with('error', 'Nessun intervento corrisponde ai filtri selezionati.');
        }

        $counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
        foreach ($interventions as $item) {
            $counts[(int) $item->priority_level] = ($counts[(int) $item->priority_level] ?? 0) + 1;
        }

        $report = InterventionReport::query()->create([
            'project_id' => $project->id,
            'report_name' => $validated['report_name'],
            'filter_areas' => $validated['filter_areas'] ?? null,
            'filter_levels' => $validated['filter_levels'] ?? null,
            'filter_status' => $validated['filter_status'] ?? null,
            'client_name' => $validated['client_name'],
            'report_period' => $validated['report_period'] ?? null,
            'consultant_note' => $validated['consultant_note'] ?? null,
            'intervention_count' => $interventions->count(),
            'generated_by' => $request->user()?->id,
            'generated_at' => now(),
        ]);

        $chroot = str_replace('\\', '/', (string) realpath(base_path()));

        $pdf = Pdf::loadView('pdf.interventions.report', [
            'report' => $report,
            'interventions' => $interventions,
            'counts' => $counts,
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', true)
            ->setOption('chroot', $chroot ?: base_path());

        $filename = 'priorita-intervento-'.$project->id.'-'.now()->format('Ymd_His').'.pdf';
        $path = 'interventions/reports/'.$filename;
        $binary = $pdf->output();
        Storage::disk('local')->put($path, $binary);
        $report->update(['pdf_path' => $path]);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateIntervention(Request $request): array
    {
        return $request->validate([
            'process_codes' => ['nullable', 'string', 'max:255'],
            'priority_level' => ['required', 'integer', 'between:1,4'],
            'functional_area' => ['required', 'string', 'max:150'],
            'area_code' => ['required', 'string', 'max:10'],
            'operator_name' => ['nullable', 'string', 'max:150'],
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:2000'],
            'rationale' => ['nullable', 'string', 'max:500'],
            'deadline_date' => ['nullable', 'date', new FourDigitYear],
            'status' => ['required', 'string', 'in:proposed,confirmed,in_progress,done,skipped'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapIntervention(Intervention $i): array
    {
        return [
            'id' => $i->id,
            'sequence_number' => $i->sequence_number,
            'process_codes' => $i->process_codes,
            'priority_level' => $i->priority_level,
            'priority_label' => $i->priorityLabel(),
            'functional_area' => $i->functional_area,
            'area_code' => $i->area_code,
            'operator_name' => $i->operator_name,
            'title' => $i->title,
            'body' => $i->body,
            'rationale' => $i->rationale,
            'deadline_date' => optional($i->deadline_date)->format('Y-m-d'),
            'status' => $i->status,
            'source' => $i->source,
            'ai_confidence' => $i->ai_confidence,
        ];
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    private function areaOptions(): array
    {
        return [
            ['code' => 'CGE', 'label' => 'CGE — Contabilità Generale'],
            ['code' => 'CCA', 'label' => 'CCA — Contabilità Cantieri'],
            ['code' => 'UGA', 'label' => 'UGA — Ufficio Gare'],
            ['code' => 'GOC', 'label' => 'GOC — Gestione Operativa Cantieri'],
            ['code' => 'TEC', 'label' => 'TEC — Ufficio Tecnico'],
            ['code' => 'SIC', 'label' => 'SIC — Sicurezza'],
            ['code' => 'RES', 'label' => 'RES — Restauri e Scavi'],
        ];
    }
}
