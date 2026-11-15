<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$row = DB::table('processes')->where('project_id', 1)->where('code', 'CCA.PR01')->first();
echo json_encode($row, JSON_PRETTY_PRINT);
