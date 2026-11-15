<?php

declare(strict_types=1);

use App\Models\Project;
use App\Services\Gemini\GeminiSurveyReportService;
use App\Services\ProcessMapping\HoldingOrgChartContextBuilder;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$projectId = (int) ($argv[1] ?? 1);
$project = Project::query()->findOrFail($projectId);

$builder = app(HoldingOrgChartContextBuilder::class);
$service = app(GeminiSurveyReportService::class);

$context = $builder->build($project);
$operatorCount = count($context['operators'] ?? []);
$processCount = $project->processes()->count();

echo "Project: {$project->name}\n";
echo "Operators in context: {$operatorCount}\n";
echo "Processes: {$processCount}\n";
echo "Companies: ".json_encode($context['holding_structure']['companies'] ?? [], JSON_UNESCAPED_UNICODE)."\n";

if ($operatorCount < 1 || $processCount < 1) {
    fwrite(STDERR, "Preconditions failed.\n");
    exit(1);
}

$start = microtime(true);
$generated = $service->generateHoldingOrgChartFromProjectData(
    (string) ($project->client?->company_name ?: $project->name),
    $context,
    'Test automatico: evidenziare figure trasversali e collegamenti multi-societa.'
);
$elapsed = round(microtime(true) - $start, 1);

if (! is_array($generated) || ! is_string($generated['svg'] ?? null)) {
    fwrite(STDERR, 'Generation failed: '.($service->getLastErrorMessage() ?? 'unknown')."\n");
    exit(1);
}

$svg = trim($generated['svg']);
if (! str_starts_with($svg, '<svg') && ! str_contains($svg, '<svg')) {
    fwrite(STDERR, "Invalid SVG payload.\n");
    exit(1);
}

$path = 'org-charts/test/holding-test-project-'.$projectId.'-'.date('Ymd_His').'.svg';
Storage::disk('local')->put($path, $svg);

echo "OK in {$elapsed}s\n";
echo 'Title: '.($generated['title'] ?? 'n/a')."\n";
echo 'SVG length: '.strlen($svg)."\n";
echo 'Operators returned: '.count($generated['operators'] ?? [])."\n";
echo 'Saved to: storage/app/'.$path."\n";
if (! empty($generated['notes'])) {
    echo 'Notes: '.implode(' | ', array_map('strval', $generated['notes']))."\n";
}

exit(0);
