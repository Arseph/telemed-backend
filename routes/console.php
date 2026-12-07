<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// "Starting soon" notifications for scheduled teleconsultations. Needs the
// scheduler running: cron `* * * * * php artisan schedule:run` on the server,
// or `php artisan schedule:work` locally.
// The default cache store is the database, whose cache tables do not exist here, so the
// scheduler keeps its overlap locks in the file cache.
Illuminate\Support\Facades\Schedule::useCache('file');
Illuminate\Support\Facades\Schedule::command('teleconsult:remind')->everyMinute()->withoutOverlapping();
