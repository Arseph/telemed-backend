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

// Requests unanswered for 2 hours (or whose time has passed) are declined and the requester told
Illuminate\Support\Facades\Schedule::command('teleconsult:expire-requests')->everyMinute()->withoutOverlapping();

// Accepted consults not started: nudge at 15 minutes late, cancel at 2 hours (TeleconsultOutcomeService)
Illuminate\Support\Facades\Schedule::command('teleconsult:follow-up')->everyMinute()->withoutOverlapping();

// Old notifications and devices not seen for 90 days, so neither table grows forever
Illuminate\Support\Facades\Schedule::command('model:prune', [
    '--model' => [App\Models\UserNotification::class, App\Models\DeviceToken::class],
])->dailyAt('02:00')->withoutOverlapping();

// Expired and long-dead sign-in tokens (they stop working when they expire; this just
// keeps personal_access_tokens small).
Illuminate\Support\Facades\Schedule::command('sanctum:prune-expired', ['--hours' => 24])->dailyAt('02:15')->withoutOverlapping();
