<?php

declare(strict_types=1);

use App\Models\Project;
use App\Services\ProcessMapping\HoldingOrgChartContextBuilder;
use App\Services\ProcessMapping\HoldingOrgChartSvgBuilder;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$project = Project::query()->findOrFail((int) ($argv[1] ?? 1));
$context = app(HoldingOrgChartContextBuilder::class)->build($project);
$svg = app(HoldingOrgChartSvgBuilder::class)->build($context);

if (! is_string($svg) || $svg === '') {
    fwrite(STDERR, "SVG build failed\n");
    exit(1);
}

$path = 'org-charts/test/holding-structured-'.date('Ymd_His').'.svg';
Storage::disk('local')->put($path, $svg);

echo "SVG bytes: ".strlen($svg)."\n";
echo "Saved: storage/app/{$path}\n\n";

foreach (['DBR', 'FBI', '2F'] as $key) {
    $depts = $context['companies_tree'][$key]['departments'] ?? [];
    $people = 0;
    foreach ($depts as $dept) {
        $people += count($dept['operators'] ?? []);
    }
    echo "{$key}: ".count($depts)." reparti, {$people} assegnazioni persona\n";
}

if (preg_match('/&(?!(?:amp|lt|gt|quot|apos|#\d+|#x[\da-fA-F]+);)/', $svg)) {
    fwrite(STDERR, "WARN: unescaped & found in SVG\n");
    exit(1);
}

if (str_contains($svg, 'FUNZIONI TRASVERSALI')) {
    fwrite(STDERR, "WARN: transversal column label still present\n");
    exit(1);
}

echo "XML entity check: OK\n";
