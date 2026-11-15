<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$project = App\Models\Project::find(1);
$builder = app(App\Services\ProcessMapping\HoldingOrgChartContextBuilder::class);
$svgBuilder = app(App\Services\ProcessMapping\HoldingOrgChartSvgBuilder::class);

$context = $builder->build($project);
$leader = $context['holding_leader'] ?? null;
echo 'Leader: '.json_encode($leader, JSON_UNESCAPED_UNICODE).PHP_EOL;

$fabioProcesses = App\Models\ProcessMap::query()
    ->where('project_id', 1)
    ->where('operator_name', 'like', '%Fabio De Bartolomeo%')
    ->where('code', 'like', 'TES.%')
    ->orWhere(function ($q) {
        $q->where('project_id', 1)
            ->where('operator_name', 'like', '%Fabio De Bartolomeo%')
            ->where('code', 'like', 'DIR.%');
    })
    ->pluck('code')
    ->all();
echo 'Fabio TES/DIR codes: '.implode(', ', $fabioProcesses).PHP_EOL;

$svg = $svgBuilder->build($context);
$out = dirname(__DIR__).'/../storage/app/local/test_holding_fabio.svg';
file_put_contents($out, $svg ?: '');
echo 'SVG bytes: '.strlen($svg ?: '').' -> '.$out.PHP_EOL;
