<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tenants:expire-demos')->daily();
Schedule::command('job-videos:prune')->daily();
Schedule::command('service-reminders:send')->dailyAt('08:00');
Schedule::command('delivery:start-trips')->dailyAt('08:00')->timezone('Asia/Colombo');
