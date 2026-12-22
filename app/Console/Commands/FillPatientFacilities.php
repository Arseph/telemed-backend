<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives patients without a facility the one they were added at (PatientV2::editableBy).
 * Run by the migration that adds the column. Run it again once the new code is live, for
 * patients added in between; it never changes a facility that is already set.
 *
 * The facility is that of whoever added the patient, at the time they did: the audit
 * trail knows both, also for accounts deleted or moved to another facility since.
 */
class FillPatientFacilities extends Command
{
    protected $signature = 'patients:fill-facility {--dry-run : Only show what would be filled in}';

    protected $description = 'Set the facility of patients that have none';

    /** @var array<int, int> user id => facility now, or when the account was deleted */
    private array $facilities = [];

    /** @var array<int, array<int, array{at: string, from: int}>> user id => facility changes, oldest first */
    private array $moves = [];

    public function handle(): int
    {
        $this->loadAccounts();
        $added = $this->whoAdded();
        $filled = 0;
        $unknown = [];

        foreach (DB::table('tbl_master_patient')->whereNull('facility_id')->orderBy('id')->get(['id', 'userid', 'date_entered', 'time_entered']) as $patient) {
            $entered = trim("{$patient->date_entered} {$patient->time_entered}");
            [$user, $at] = $added[$patient->id] ?? [(int) $patient->userid, $entered];

            // Last resort: whoever saved the patient last
            $facility = $this->facilityOf($user, $at) ?: $this->facilityOf((int) $patient->userid, $entered);
            if (!$facility) {
                $unknown[] = $patient->id;
                continue;
            }

            $filled++;
            if (!$this->option('dry-run')) {
                DB::table('tbl_master_patient')->where('id', $patient->id)->whereNull('facility_id')->update(['facility_id' => $facility]);
            }
        }

        $this->line("Patients given a facility: {$filled}" . ($this->option('dry-run') ? ' (dry run, nothing saved)' : ''));
        if ($unknown) {
            $this->warn('No facility found for ' . count($unknown) . ' patient(s), which only an admin or the user on record can edit: ' . implode(', ', $unknown));
        }

        return self::SUCCESS;
    }

    private function facilityOf(int $user, string $at): int
    {
        // The first move after that moment tells where they were before it
        foreach ($this->moves[$user] ?? [] as $move) {
            if ($move['at'] > $at && $move['from']) {
                return $move['from'];
            }
        }

        return $this->facilities[$user] ?? 0;
    }

    private function loadAccounts(): void
    {
        $audits = DB::table('audits')
            ->where('auditable_type', 'App\Models\User')
            ->whereIn('event', ['updated', 'deleted'])
            ->select('id', 'auditable_id', 'event', 'old_values', 'new_values', 'created_at');

        foreach ($audits->lazyById() as $audit) {
            $user = (int) $audit->auditable_id;
            $old = json_decode($audit->old_values ?? '', true) ?: [];
            if (!isset($old['facility_id'])) {
                continue;
            }
            if ($audit->event === 'deleted') {
                $this->facilities[$user] = (int) $old['facility_id'];
            } else {
                $this->moves[$user][] = ['at' => (string) $audit->created_at, 'from' => (int) $old['facility_id']];
            }
        }

        foreach (DB::table('users')->pluck('facility_id', 'id') as $user => $facility) {
            $this->facilities[$user] = (int) $facility;
        }
    }

    /** Patient id => [who added them, when], where the audit trail tells. */
    private function whoAdded(): array
    {
        $added = [];
        $audits = DB::table('audits')
            ->where('auditable_type', 'App\Models\PatientV2')
            ->whereIn('event', ['created', 'updated'])
            ->select('id', 'auditable_id', 'event', 'old_values', 'new_values', 'created_at');

        foreach ($audits->lazyById() as $audit) {
            // Added: userid as first saved. Else what the first change of it replaced.
            $values = json_decode(($audit->event === 'created' ? $audit->new_values : $audit->old_values) ?? '', true);
            if (!empty($values['userid']) && !isset($added[$audit->auditable_id])) {
                $added[$audit->auditable_id] = [(int) $values['userid'], (string) $audit->created_at];
            }
        }

        return $added;
    }
}
