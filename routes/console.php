<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:sync-visure-from-drive')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('app:send-action-reminders')
    ->dailyAt('08:30')
    ->withoutOverlapping();

Schedule::command('app:verify-platform-storage-integrity')
    ->dailyAt('07:45')
    ->withoutOverlapping();
