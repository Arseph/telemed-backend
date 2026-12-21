<?php

namespace App\Console\Commands;

use App\Services\TeleconsultOutcomeService;
use Illuminate\Console\Command;

/**
 * Accepted teleconsults that have not started: nudge the physician when one is
 * LATE_MINUTES overdue, cancel it when MISSED_HOURS overdue (the requester is
 * asked to request another time). Scheduled every minute in routes/console.php;
 * Home also runs it for the signed-in user when it loads.
 */
class FollowUpTeleconsults extends Command
{
    protected $signature = 'teleconsult:follow-up';

    protected $description = 'Nudge physicians about late teleconsultations and cancel the ones never started';

    public function handle(TeleconsultOutcomeService $consults): int
    {
        $closed = $consults->closeMissed();
        $nudged = $consults->nudgeLate();

        $this->info("Late nudges sent for {$nudged}, missed teleconsultation(s) cancelled: {$closed}.");

        return self::SUCCESS;
    }
}
