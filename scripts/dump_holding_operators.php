<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$p = App\Models\Project::find(1);
$ops = $p->client->operators()->orderBy('full_name')->get();
foreach ($ops as $o) {
    $cnt = $p->processes()->where('client_operator_id', $o->id)->count();
    $areas = $p->processes()->where('client_operator_id', $o->id)->pluck('area')->unique()->filter()->values()->all();
    echo "{$o->full_name} | {$o->role} | {$o->department} | proc={$cnt} | areas=".implode(',', $areas)."\n";
}
