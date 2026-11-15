<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

foreach (['CCA', 'TES', 'DIR', 'GOC', 'CGE', 'UGA'] as $prefix) {
    echo "\n=== {$prefix} ===\n";
    foreach (DB::table('processes')->where('project_id', 1)->where('code', 'like', $prefix.'%')->orderBy('code')->get(['code', 'kind', 'name']) as $row) {
        echo "  {$row->code} ({$row->kind}) — {$row->name}\n";
    }
}
