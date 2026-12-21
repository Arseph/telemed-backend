<?php

namespace App\Console\Commands;

use App\Services\RequestOutcomeService;
use Illuminate\Console\Command;

/**
 * Declines Pending teleconsultation requests that got no answer within
 * RequestOutcomeService::REPLY_HOURS, or whose requested time has passed,
 * closes re-confirmations the physician left unanswered for RECONFIRM_HOURS,
 * and notifies both sides.
 * Scheduled every minute in routes/console.php; the
 * Home page also runs it for the signed-in user, so it works without cron.
 */
class ExpireTeleconsultRequests extends Command
{
    protected $signature = 'teleconsult:expire-requests';

    protected $description = 'Decline teleconsultation requests and re-confirmations left unanswered too long';

    public function handle(RequestOutcomeService $outcomes): int
    {
        $closed = $outcomes->expireStale();
        $this->info("Closed {$closed} unanswered request(s).");

        return self::SUCCESS;
    }
}
