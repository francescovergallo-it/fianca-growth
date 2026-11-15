<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (DB::table('client_operators')->where('client_id', 1)->orderBy('id')->get(['id', 'full_name']) as $r) {
    echo $r->id.' '.$r->full_name.PHP_EOL;
}
