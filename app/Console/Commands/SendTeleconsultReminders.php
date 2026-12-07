<?php

namespace App\Console\Commands;

use App\Models\Teleconsult;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * "Starting soon" reminder to the physician and the requester, once per
 * teleconsult, about REMIND_MINUTES before it starts. Scheduled every minute
 * in routes/console.php; the server needs `php artisan schedule:run` in cron
 * (locally: `php artisan schedule:work`).
 */
class SendTeleconsultReminders extends Command
{
    public const REMIND_MINUTES = 15;

    protected $signature = 'teleconsult:remind';

    protected $description = 'Notify both participants shortly before a scheduled teleconsultation starts';

    public function handle(NotificationService $notifier): int
    {
        $now = Carbon::now();
        $until = $now->copy()->addMinutes(self::REMIND_MINUTES);

        // On-hold consults are excluded by Teleconsult's global scope
        $due = Teleconsult::with('doctor:id,fname,lname')
            ->whereNull('reminded_at')
            ->whereRaw('COALESCE(is_started, 0) = 0')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->whereBetween('date_meeting', [$now->toDateString(), $until->toDateString()])
            ->get()
            ->filter(function ($tc) use ($now, $until) {
                $start = Carbon::parse(Carbon::parse($tc->date_meeting)->toDateString() . ' ' . $tc->from_time);

                return $start->between($now, $until);
            });

        $sent = 0;
        foreach ($due as $tc) {
            // Claim it first, so overlapping runs never send twice
            $claimed = Teleconsult::whereKey($tc->id)->whereNull('reminded_at')->update(['reminded_at' => $now]);
            if (!$claimed) {
                continue;
            }

            $start = Carbon::parse($tc->from_time)->format('g:i A');
            $doctor = $tc->doctor ? trim('Dr. ' . $tc->doctor->fname . ' ' . $tc->doctor->lname) : 'the physician';

            $notifier->notify((int) $tc->doctor_id, 'reminder', 'Teleconsultation at ' . $start, $tc->title . '. Starts soon; open Home to start it.', '/homes?tab=start', ['meet_id' => $tc->id]);
            if ((int) $tc->user_id !== (int) $tc->doctor_id) {
                $notifier->notify((int) $tc->user_id, 'reminder', 'Teleconsultation at ' . $start, $tc->title . ' with ' . $doctor . '. Starts soon.', '/homes?tab=join', ['meet_id' => $tc->id]);
            }
            $sent++;
        }

        $this->info("Reminders sent for {$sent} teleconsultation(s).");

        return self::SUCCESS;
    }
}
