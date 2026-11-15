<?php

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

ini_set('memory_limit', '512M');

$req = Illuminate\Http\Request::create('/projects/1/interventions/export-pdf', 'POST', [
    'report_name' => 'Test',
    'client_name' => 'DBR',
    'filter_levels' => [1, 2, 3, 4],
    'filter_areas' => ['CGE', 'CCA', 'UGA', 'GOC', 'TEC', 'SIC', 'RES'],
]);

$controller = app(App\Http\Controllers\InterventionController::class);
$project = App\Models\Project::find(1);

try {
    $r = $controller->exportPdf($req, $project);
    echo 'OK: ' . get_class($r) . PHP_EOL;
} catch (Throwable $e) {
    echo get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
    echo $e->getFile() . ':' . $e->getLine() . PHP_EOL;
}
