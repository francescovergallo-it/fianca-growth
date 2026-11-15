<?php

declare(strict_types=1);

use App\Http\Controllers\ProcessController;
use App\Models\AiInteraction;
use App\Models\Project;
use App\Models\User;
use App\Services\Gemini\GeminiSurveyReportService;
use App\Services\ProcessMapping\HoldingOrgChartContextBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$projectId = (int) ($argv[1] ?? 1);
$project = Project::query()->findOrFail($projectId);
$user = User::query()->where('role', 'admin')->first() ?? User::query()->first();

if (! $user) {
    fwrite(STDERR, "No user found for authenticated request.\n");
    exit(1);
}

$beforeCharts = $project->orgCharts()->count();
$beforeAi = AiInteraction::query()
    ->where('project_id', $projectId)
    ->where('prompt_sent', 'like', 'Generazione organigramma holding da mappatura processi%')
    ->count();

$request = Request::create(
    "/projects/{$projectId}/processes/org-chart/generate-holding",
    'POST',
    ['focus' => 'Test persistenza endpoint holding']
);
$request->setUserResolver(static fn () => $user);

/** @var ProcessController $controller */
$controller = app(ProcessController::class);
$response = $controller->generateHoldingOrgChart(
    $request,
    $project,
    app(HoldingOrgChartContextBuilder::class),
    app(GeminiSurveyReportService::class)
);

$project->refresh();
$afterCharts = $project->orgCharts()->count();
$latest = $project->orgCharts()->latest('id')->first();
$afterAi = AiInteraction::query()
    ->where('project_id', $projectId)
    ->where('prompt_sent', 'like', 'Generazione organigramma holding da mappatura processi%')
    ->count();

$session = $response->getSession();
$flash = $session ? $session->all() : [];

echo 'HTTP status: '.$response->getStatusCode()."\n";
echo 'Flash success: '.($flash['success'] ?? 'none')."\n";
echo 'Flash error: '.($flash['error'] ?? 'none')."\n";
echo "Org charts: {$beforeCharts} -> {$afterCharts}\n";
echo "AI interactions holding: {$beforeAi} -> {$afterAi}\n";

if ($latest) {
    echo 'Latest chart id: '.$latest->id."\n";
    echo 'Filename: '.$latest->original_filename."\n";
    echo 'Redraw status: '.($latest->redraw_status ?? 'n/a')."\n";
    echo 'Storage exists: '.(Storage::disk('local')->exists((string) $latest->storage_path) ? 'yes' : 'no')."\n";
    if (Storage::disk('local')->exists((string) $latest->storage_path)) {
        $size = strlen((string) Storage::disk('local')->get((string) $latest->storage_path));
        echo "SVG bytes on disk: {$size}\n";
    }
}

exit(isset($flash['error']) ? 1 : 0);
