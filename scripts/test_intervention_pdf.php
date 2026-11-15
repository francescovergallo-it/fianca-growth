<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Intervention;
use App\Models\InterventionReport;
use App\Models\Project;
use App\Support\InterventionPdfFormatter;
use Barryvdh\DomPDF\Facade\Pdf;

$project = Project::findOrFail(1);
$interventions = Intervention::where('project_id', 1)->orderBy('priority_level')->orderBy('sequence_number')->get();
$counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
foreach ($interventions as $item) {
    $counts[(int) $item->priority_level] = ($counts[(int) $item->priority_level] ?? 0) + 1;
}

$report = new InterventionReport([
    'project_id' => 1,
    'report_name' => 'Test formattazione PDF',
    'filter_areas' => null,
    'client_name' => $project->client?->company_name ?? $project->name,
    'report_period' => 'maggio 2026',
    'intervention_count' => $interventions->count(),
]);

$pdf = Pdf::loadView('pdf.interventions.report', compact('report', 'interventions', 'counts'))
    ->setPaper('a4', 'portrait')
    ->setOption(['defaultFont' => 'DejaVu Sans']);

$path = storage_path('app/interventions/reports/test-format-'.date('Ymd_His').'.pdf');
@mkdir(dirname($path), 0777, true);
file_put_contents($path, $pdf->output());
echo "Saved: {$path}\n";
echo 'Bytes: '.filesize($path)."\n";
