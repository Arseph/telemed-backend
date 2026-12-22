<?php

namespace App\Console\Commands;

use App\Services\TeleconsultOutcomeService;
use Illuminate\Console\Command;

/**
 * Accepted teleconsults that have not started: nudge the physician when one is
 * LATE_MINUTES overdue, cancel it when MISSED_HOURS overdue (the requester is
 * asked to request another time), and close calls started but never ended.
 * Scheduled every minute in routes/console.php;
 * Home also runs it for the signed-in user when it loads.
 */
class FollowUpTeleconsults extends Command
{
    protected $signature = 'teleconsult:follow-up';

    protected $description = 'Nudge physicians about late teleconsultations, cancel the ones never started and close calls never ended';

    public function handle(TeleconsultOutcomeService $consults): int
    {
        $closed = $consults->closeMissed();
        $nudged = $consults->nudgeLate();
        $abandoned = $consults->closeAbandoned();
        $noShows = $consults->closeNoShows();
        $waiting = $consults->nudgeWaiting();
        $interrupted = $consults->closePaused();

        $this->info("Late nudges sent for {$nudged}, missed teleconsultation(s) cancelled: {$closed}, abandoned call(s) closed: {$abandoned}, "
            . "requesters reminded to join: {$waiting}, no-shows closed: {$noShows}, paused calls closed: {$interrupted}.");

        return self::SUCCESS;
    }
}
