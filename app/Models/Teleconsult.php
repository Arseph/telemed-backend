<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;
use Illuminate\Support\Facades\DB;

class Teleconsult extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    protected $table = 'teleconsults';
    protected $guarded = [];
    // Left over from Zoom meetings; nothing in the app shows them
    protected $hidden = ['password', 'video'];

    /**
     * A teleconsult put on hold by the physician's emergency/unavailability is
     * back in their Pending queue, so it is hidden from every list, the calendar,
     * start/join and slot checks. Use withoutGlobalScope('notOnHold') to reach it.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('notOnHold', function ($query) {
            $query->where('teleconsults.on_hold', 0);
        });

        // Cancelled before it started (by a participant, or missed): it frees the
        // slot and can no longer be started or joined. Home's today list shows it
        // anyway (withoutGlobalScope('notCancelled')) so both sides see why.
        static::addGlobalScope('notCancelled', function ($query) {
            $query->whereNull('teleconsults.cancelled_at');
        });
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** The scheduled start as a date-time (from_time on date_meeting). */
    public function startsAt(): \Carbon\Carbon
    {
        return \Carbon\Carbon::parse(\Carbon\Carbon::parse($this->date_meeting)->toDateString() . ' ' . $this->from_time);
    }

    // public function patient() {
    // 	return $this->hasOne(Patient::class, 'id', 'patient_id');
    // }

    public function patient()
    {
        return $this->hasOne(PatientV2::class, 'id', 'patient_id');
    }

    public function doctor()
    {
        return $this->hasOne(User::class, 'id', 'doctor_id');
    }

    public function pendmeet()
    {
        return $this->hasOne(PendingMeeting::class, 'meet_id', 'id');
    }

    public function encoded()
    {
        return $this->hasOne(User::class, 'id', 'user_id');
    }
    public function docorder()
    {
        return $this->hasOne(DoctorOrder::class, 'meet_id', 'id');
    }
    public function clinical()
    {
        return $this->hasOne(ClinicalHistory::class, 'meeting_id', 'id');
    }
    public function covidassess()
    {
        return $this->hasOne(CovidAssessment::class, 'meeting_id', 'id');
    }
    public function covidscreen()
    {
        return $this->hasOne(CovidScreening::class, 'meeting_id', 'id');
    }
    public function diagassess()
    {
        return $this->hasOne(DiagnosisAssessment::class, 'meeting_id', 'id');
    }
    public function planmanage()
    {
        return $this->hasOne(PlanManagement::class, 'meeting_id', 'id');
    }
    public function demoprof()
    {
        return $this->hasOne(DemoProfile::class, 'meeting_id', 'id');
    }
    public function phyexam()
    {
        return $this->hasOne(PhysicalExam::class, 'meeting_id', 'id');
    }

    public function getPatientAddressAttribute()
    {
        if (!$this->patient) {
            return null;
        }

        $pat = $this->patient;

        $provcode = $pat->provcode;
        $citycode = $pat->citycode;
        $bgycode  = $pat->bgycode;

        if (!is_numeric($provcode) || !is_numeric($citycode) || !is_numeric($bgycode)) {
            return null;
        }

        $address = DB::table('provinces as provp')
            ->leftJoin('municipal_cities as munp', 'munp.muni_psgc', '=', DB::raw('CAST(' . intval($citycode) . ' AS UNSIGNED)'))
            ->leftJoin('barangays as brgyp', 'brgyp.brg_psgc', '=', DB::raw('CAST(' . intval($bgycode) . ' AS UNSIGNED)'))
            ->where('provp.prov_psgc', DB::raw('CAST(' . intval($provcode) . ' AS UNSIGNED)'))
            ->select(
                'provp.prov_name as province',
                'munp.muni_name as city',
                'brgyp.brg_name as barangay',
                DB::raw("CONCAT_WS(', ', brgyp.brg_name, munp.muni_name, provp.prov_name) as full_address")
            )
            ->first();

        return $address ? $address->full_address : null;
    }

    public function getDoctorAddressAttribute()
    {
        if (!$this->doctor) {
            return null;
        }

        $facId = $this->doctor->facility_id ?? null;
        if (!$facId) {
            return null;
        }

        $address = DB::table('facilities as fac')->leftJoin('regions as reg', 'reg.reg_psgc', '=', 'fac.reg_psgc')->leftJoin('provinces as prov', 'prov.prov_psgc', '=', 'fac.prov_psgc')->leftJoin('municipal_cities as mun', 'mun.muni_psgc', '=', 'fac.muni_psgc')->leftJoin('barangays as brgy', 'brgy.brg_psgc', '=', 'fac.brgy_psgc')->where('fac.id', $facId)->select(DB::raw("CONCAT_WS(', ', brgy.brg_name, mun.muni_name, prov.prov_name, reg.reg_desc, fac.facilityname) as full_address"))->first();

        return $address ? $address->full_address : null;
    }

    // ---- Form access

    // The doctor category that marks a referring RHU user. Every other category is a doctor.
    public const RHU_CATEGORY = 'RHU Referring';

    /** requester | accepter | null, from the side of the call the user is on. */
    public function roleFor(?int $userId): ?string
    {
        if (!$userId) {
            return null;
        }

        // user_id is the user who encoded (requested) the consultation and doctor_id is
        // the doctor it was requested to. The Vue pages call these Creator and RequestTo.
        return match (true) {
            (int) $this->user_id   === $userId => 'requester',
            (int) $this->doctor_id === $userId => 'accepter',
            default => null,
        };
    }

    /** Has a doctor category, and not the one that marks a referring RHU user. */
    public static function isDoctorAccount(User $user): bool
    {
        $category = $user->doccat?->category_name;

        return $category !== null && mb_strtolower(trim($category)) !== mb_strtolower(self::RHU_CATEGORY);
    }

    /**
     * True once the call has been ended (stopConsult sets it). The column is an int
     * and older rows have it null, so cast rather than compare.
     */
    public function isFinished(): bool
    {
        return (bool) (int) $this->is_finished;
    }

    /**
     * What this user may do with this meeting's forms.
     *   role     = whose form is "their own": requester | accepter
     *   can_edit = false means read only
     *   finished = the consultation has ended, which makes the forms read only for
     *              everyone, participants included
     *   null     = no access at all
     */
    public function accessFor(?int $userId): ?array
    {
        $finished = $this->isFinished();

        if ($role = $this->roleFor($userId)) {
            // Closed because the requester never joined: the physician may still
            // write their notes (e.g. that the patient did not attend)
            $notesAfter = $role === 'accepter'
                && in_array($this->outcome, \App\Services\TeleconsultOutcomeService::NOTES_AFTER, true);

            return ['role' => $role, 'can_edit' => !$finished || $notesAfter, 'finished' => $finished];
        }

        // Not on the call: a doctor who may open the patient (PatientV2::visibleTo) can
        // read the consultation as the accepting doctor sees it, with both forms. Read only.
        $user = $userId ? User::with('doccat')->find($userId) : null;

        if ($user && self::isDoctorAccount($user)
            && PatientV2::visibleTo($user)->whereKey($this->patient_id)->exists()) {
            return ['role' => 'accepter', 'can_edit' => false, 'finished' => $finished];
        }

        return null;
    }
}
