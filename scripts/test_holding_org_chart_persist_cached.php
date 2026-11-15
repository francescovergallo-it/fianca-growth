<?php

declare(strict_types=1);

use App\Http\Controllers\ProcessController;
use App\Models\AiInteraction;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$projectId = (int) ($argv[1] ?? 1);
$project = Project::query()->findOrFail($projectId);
$user = User::query()->where('role', 'admin')->first() ?? User::query()->first();

if (! $user) {
    fwrite(STDERR, "No user found.\n");
    exit(1);
}

$svgFiles = glob(storage_path('app/private/org-charts/test/holding-test-project-'.$projectId.'-*.svg'));
if ($svgFiles === false || $svgFiles === []) {
    $svgFiles = glob(storage_path('app/org-charts/test/holding-test-project-'.$projectId.'-*.svg'));
}
if ($svgFiles === false || $svgFiles === []) {
    fwrite(STDERR, "No cached test SVG found. Run test_holding_org_chart.php first.\n");
    exit(1);
}

rsort($svgFiles);
$svg = (string) file_get_contents($svgFiles[0]);
echo 'Using cached SVG: '.$svgFiles[0].' ('.strlen($svg)." bytes)\n";

$generated = [
    'title' => 'Organigramma Holding Gruppo DBR (test cached)',
    'svg' => $svg,
    'operators' => [],
    'notes' => ['Persistenza test da SVG in cache'],
    '_model' => config('services.gemini.model', 'gemini-2.5-flash'),
];

$beforeCharts = $project->orgCharts()->count();

$request = Request::create(
    "/projects/{$projectId}/processes/org-chart/generate-holding",
    'POST',
    ['focus' => 'Test persistenza cached']
);
$request->setUserResolver(static fn () => $user);

/** @var ProcessController $controller */
$controller = app(ProcessController::class);
$method = new ReflectionMethod(ProcessController::class, 'persistGeneratedOrgChart');
$method->setAccessible(true);
$ok = $method->invoke(
    $controller,
    $request,
    $project,
    $generated,
    'organigramma_holding_gruppo_dbr_TEST_'.date('Ymd_His').'.svg',
    'Organigramma holding multi-società generato da Gemini (allineato a mappatura processi).',
    'Generazione organigramma holding da mappatura processi',
    'holding-mapping'
);

$project->refresh();
$afterCharts = $project->orgCharts()->count();
$latest = $project->orgCharts()->orderByDesc('id')->first();

echo 'Persist: '.($ok ? 'OK' : 'FAIL')."\n";
echo "Org charts: {$beforeCharts} -> {$afterCharts}\n";

if ($latest) {
    echo 'Latest: #'.$latest->id.' '.$latest->original_filename."\n";
    echo 'Path: '.$latest->storage_path."\n";
    echo 'Exists: '.(Storage::disk('local')->exists((string) $latest->storage_path) ? 'yes' : 'no')."\n";
}

$ai = AiInteraction::query()
    ->where('project_id', $projectId)
    ->where('prompt_sent', 'like', 'Generazione organigramma holding da mappatura processi%')
    ->latest('id')
    ->first();

echo 'AI log: '.($ai ? '#'.$ai->id.' @ '.$ai->created_at : 'none')."\n";

exit($ok ? 0 : 1);
