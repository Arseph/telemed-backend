<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;
class PatientV2 extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    protected $table = 'tbl_master_patient';
    protected $guarded = array();
    
    public $timestamps = false; // disable default timestamp

    /** users.level values that see every patient. */
    private const ALL_ACCESS_LEVELS = ['superadmin', 'admin'];

    /**
     * Patients this user may open: their facility's (editableBy), those they consult
     * on (historyWritableBy), and those in a request still waiting for an answer.
     * A declined, expired or withdrawn request gives nothing. See config/telemed.php.
     */
    public function scopeVisibleTo($query, User $user)
    {
        if (config('telemed.patient_access') === 'all' || self::seesAll($user)) {
            return $query;
        }

        return $query->where(fn ($q) => $q
            ->where(fn ($q) => $q->historyWritableBy($user))
            ->orWhereIn($this->qualifyColumn('id'), self::openRequestsOf($user)));
    }

    /**
     * Patients whose profile details this user may change: those of their facility,
     * which is where the patient was added (facility_id, set once in storeOrUpdate).
     */
    public function scopeEditableBy($query, User $user)
    {
        if (self::seesAll($user)) {
            return $query;
        }

        $facility = $this->qualifyColumn('facility_id');

        return $query->where(function ($q) use ($user, $facility) {
            // Older patients whose facility isn't known: only who is on record for them
            $q->where(fn ($q) => $q->whereNull($facility)->where($this->qualifyColumn('userid'), $user->id));
            if ($user->facility_id) {
                $q->orWhere($facility, $user->facility_id);
            }
        });
    }

    /**
     * Patients whose medical history this user may add to: the editable ones, and
     * those in a consultation of theirs that was accepted (also once finished, or
     * while it waits for a new time). The routes let only doctors get this far.
     */
    public function scopeHistoryWritableBy($query, User $user)
    {
        if (self::seesAll($user)) {
            return $query;
        }

        $id = $this->qualifyColumn('id');

        return $query->where(fn ($q) => $q
            ->where(fn ($q) => $q->editableBy($user))
            // Cancelled and on-hold ones are left out by Teleconsult's global scopes
            ->orWhereIn($id, Teleconsult::select('patient_id')->where(self::participant($user)))
            ->orWhereIn($id, self::openRequestsOf($user)->whereNotNull('meet_id')));
    }

    private static function seesAll(User $user): bool
    {
        return in_array($user->level, self::ALL_ACCESS_LEVELS, true);
    }

    private static function openRequestsOf(User $user)
    {
        return PendingMeeting::select('patient_id')->where('status', 'Pending')->where(self::participant($user));
    }

    /** The requester or the physician of a request or consultation. */
    private static function participant(User $user): \Closure
    {
        return fn ($q) => $q->where('user_id', $user->id)->orWhere('doctor_id', $user->id);
    }

    public function barangay() {
        return $this->belongsTo(Barangay::class, 'bgycode', 'brg_psgc');
    }

    public function nationality() {
    	return $this->hasOne(Countries::class, 'nationality', 'nationality');
    }

    public function account() {
        return $this->hasOne(User::class, 'id', 'userid');
    }
    public function meeting() {
        return $this->hasOne(PendingMeeting::class, 'patient_id', 'id');
    }
    
    public function allmeetings() {
        return $this->hasMany(Meeting::class, 'patient_id', 'id');
    }

    public function religion() {
        switch ($this->religion_code) {
            case 'AGLIP':
            return 'AGLIPAY';
            break;
            case 'ALLY' :
            return 'ALLIANCE OF BIBLE CHRISTIAN COMMUNITIES';
            case 'ANGLI' :
            return 'ANGLICAN';
            break;
            case 'BAPTI' :
            return 'AGLIPAY';
            break;
            case 'BRNAG' :
            return 'BORN AGAIN CHRISTIAN';
            break;
            case 'BUDDH' :
            return 'BUDDHISM';
            break;
            case 'CATHO' :
            return 'CATHOLIC';
            break;
            case 'XTIAN' :
            return 'CHRISTIAN';
            break;
            case 'CHOG' :
            return 'CHURCH OF GOD';
            break;
            case 'EVANG' :
            return 'EVANGELICAL';
            break;
            case 'IGNIK' :
            return 'IGLESIA NI CRISTO';
            break;
            case 'MUSLI' :
            return 'ISLAM';
            break;
            case 'JEWIT' :
            return 'JEHOVAHS WITNESS';
            break;
            case 'MORMO' :
            return 'LDS-MORMONS';
            break;
            case 'LRCM' :
            return 'LIFE RENEWAL CHRISTIAN MINISTRY';
            break;
            case 'LUTHR' :
            return 'LUTHERAN';
            break;
            case 'METOD' :
            return 'METHODIST';
            break;
            case 'PENTE' :
            return 'PENTECOSTAL';
            break;
            case 'PROTE' :
            return 'PROTESTANT';
            break;
            case 'SVDAY' :
            return 'SEVENTH DAY ADVENTIST';
            break;
            case 'UCCP' :
            return 'UCCP';
            break;
            case 'UNKNO' :
            return 'UNKNOWN';
            break;
            case 'WESLY' :
            return 'WESLEYAN';
            default:
                return 'UNKNOWN';
                break;
        }
    }
    
    public function edattain() {
        switch ($this->educattainment) {
            case '03':
                return 'COLLEGE';
                break;
            case '01':
                return 'ELEMENTARY EDUCATION';
                break;
            case '02':
                return 'HIGH SCHOOL EDUCATION';
                break;
            case '05':
                return 'NO FORMAL EDUCATION';
                break;
            case '06':
                return 'NOT APPLICABLE';
                break;
            case '04':
                return 'POSTGRADUATE PROGRAM';
                break;
            case '07':
                return 'VOCATIONAL';
                break;
            default:
                return 'NOT APPLICABLE';
                break;
        }
    }
    public function idtype() {
        switch ($this->id_type) {
            case 'umid':
                return 'UMID';
                break;
            case 'dl':
                return 'DRIVER\'S LICENSE';
                break;
            case 'passport':
                return 'PASSPORT ID';
                break;
            case 'postal':
                return 'POSTAL ID';
                break;
            case 'tin':
                return 'TIN ID';
                break;
            default:
                return 'NOT APPLICABLE';
                break;
        }
    }

    public function medhistory() {
        return $this->hasMany(MedicalHistory::class, 'patient_id', 'id');
    }

    // public function mydoctor() {
    //     return $this->hasOne(User::class, 'id', 'doctor_id');
    // }
}
