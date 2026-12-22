<?php

namespace App\Http\Controllers\Tele;

use App\Http\Controllers\Controller;
use App\Models\Countries;
use App\Models\Region;
use App\Models\Province;
use App\Models\Barangay;
use App\Models\DocCategory;
use App\Models\Facility;
use App\Models\MunicipalCity;
use App\Models\PendingMeeting;
use App\Models\Prescription;
use App\Models\Teleconsult;
use App\Models\User;
use Auth;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

use App\Services\TeleFormsStoreFetchService;
use App\Models\DemoProfile;
use App\Models\ClinicalHistory;
use App\Models\PhysicalExam;
use App\Models\CovidScreening;
use App\Models\CovidAssessment;
use App\Models\DiagnosisAssessment;
use App\Models\PlanManagement;

use App\Models\PatientV2;
use App\Services\CallAccessService;
use App\Services\NotificationService;
use App\Services\PhysicianScheduleService;
use App\Services\RequestOutcomeService;
use App\Services\TeleconsultOutcomeService;
use Illuminate\Validation\ValidationException;

class TeleController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        // Close unanswered requests this user sent or received before listing them
        // (the scheduler does it every minute too, when it runs)
        app(RequestOutcomeService::class)->expireStale($user->id, $user->id);
        // Same for accepted consults: late, missed, never joined, paused, never ended
        $consults = app(TeleconsultOutcomeService::class);
        $consults->followUpFor($user->id);
        $keyword = $request->view_all ? '' : $request->date_range;
        // Today's list keeps cancelled consults (shown as Cancelled, with the reason)
        $data = Teleconsult::withoutGlobalScope('notCancelled')->select('teleconsults.*', 'teleconsults.id as meetID', 'teleconsults.user_id as Creator', 'teleconsults.doctor_id as RequestTo', 'pat.pat_lname as patLname', 'pat.pat_fname as patFname', 'pat.pat_mname as patMname', 'pat.pat_birthDate as dob', 'pat.sex_code as sex', 'pat.civil_stat_code as civil_status', 'pat.id as PatID')->leftJoin('tbl_master_patient as pat', 'teleconsults.patient_id', '=', 'pat.id');
        if ($keyword) {
            $date_start = date('Y-m-d', strtotime(explode(' - ', $request->date_range)[0]));
            $date_end = date('Y-m-d', strtotime(explode(' - ', $request->date_range)[1]));
            $data = $data->where(function ($q) use ($date_start, $date_end) {
                $q->whereBetween('teleconsults.date_meeting', [$date_start, $date_end]);
            });
        }
        $data = $data
            // Not patient_id: patients have their own numbers, so a patient sharing this
            // user's number would put someone else's consultation in the list
            ->where(function ($q) use ($user) {
                $q->where('teleconsults.doctor_id', '=', $user->id)->orWhere('teleconsults.user_id', '=', $user->id);
            })
            ->whereDate('teleconsults.date_meeting', '=', Carbon::now()->toDateString())
            ->orderBy('teleconsults.date_meeting', 'asc')
            ->get();
        $data->load('encoded.facility');
        // For the not started ones: is the physician in another call (then nothing
        // is cancelled), and when it is cancelled as missed (later if a call ran over)
        foreach ($data as $row) {
            if ($row->isCancelled() || (int) $row->is_started || (int) $row->is_finished || !$row->from_time) {
                continue;
            }
            $row->doctor_in_call = (bool) $consults->callInProgress((int) $row->doctor_id, (int) $row->id);
            $row->cancels_at = $consults->deadlineFor($row)->format('Y-m-d H:i:s');
        }
        // For the request form's pickers only: not the whole patient and facility records
        $patients = PatientV2::visibleTo($user)->select('id', 'pat_fname', 'pat_mname', 'pat_lname')->orderBy('pat_lname', 'asc')->get();

        $keyword_req = $request->view_all_req ? '' : $request->date_range_req;
        $data_req = PendingMeeting::select('pending_meetings.*', 'pending_meetings.id as meetID', 'pending_meetings.created_at as reqDate', 'pat.pat_lname as patLname', 'pat.pat_fname as patFname', 'pat.pat_mname as patMname')->leftJoin('tbl_master_patient as pat', 'pending_meetings.patient_id', '=', 'pat.id');
        if ($keyword_req) {
            $date_start = date('Y-m-d', strtotime(explode(' - ', $request->date_range_req)[0]));
            $date_end = date('Y-m-d', strtotime(explode(' - ', $request->date_range_req)[1]));
            $data_req = $data_req->where(function ($q) use ($date_start, $date_end) {
                $q->whereDate('pending_meetings.sched_date', '>=', $date_start);
                $q->whereDate('pending_meetings.sched_date', '<=', $date_end);
            });
        }
        $status_req = $request->view_all_req ? '' : ($request->status_req ? $request->status_req : 'Pending');
        $active_tab = $request->active_tab ? $request->active_tab : 'request';
        if ($status_req) {
            $data_req = $data_req->where(function ($q) use ($status_req) {
                $q->where('pending_meetings.status', $status_req);
            });
        }
        $data_req = $data_req->where('pending_meetings.doctor_id', '=', $user->id)->orderBy('pending_meetings.id', 'desc')->get();
        // Not the patient record: a declined or expired request gives no access to it
        $data_req->load('facility');
        $data_my_req = PendingMeeting::select('pending_meetings.*', 'pending_meetings.id as meetID', 'pending_meetings.created_at as reqDate', 'pat.pat_lname as patLname', 'pat.pat_fname as patFname', 'pat.pat_mname as patMname')->leftJoin('tbl_master_patient as pat', 'pending_meetings.patient_id', '=', 'pat.id')->where('pending_meetings.user_id', '=', $user->id)->orderBy('pending_meetings.id', 'desc')->get();
        $data_my_req->load('facility', 'doctor');
        $facilities = Facility::select('id', 'facilityname')->orderBy('facilityname', 'asc')->get();
        $count_req = PendingMeeting::select('pending_meetings.*', 'pending_meetings.id as meetID', 'pending_meetings.created_at as reqDate')->leftJoin('tbl_master_patient as pat', 'pending_meetings.patient_id', '=', 'pat.id')->where('pending_meetings.status', 'Pending')->where('pending_meetings.doctor_id', '=', $user->id)->count();
        $telecat = DocCategory::orderBy('category_name', 'asc')->get();

        return response()->json([
            'patients' => $patients,
            'search' => $keyword,
            'data' => $data,
            'facilities' => $facilities,
            'search_req' => $keyword_req,
            'data_req' => $data_req,
            'status_req' => $status_req,
            'active_tab' => $active_tab,
            'data_my_req' => $data_my_req,
            'active_user' => $user,
            'pending' => $count_req,
            'telecat' => $telecat,
            'upcome' => count($data),
        ]);
    }

    /**
     * Create (or edit, with meeting_id) a teleconsultation request. The requester
     * must pick a free slot from the physician's availability. The slot is not
     * held: other facilities may request the same time, and whichever request the
     * physician accepts gets it (the others are declined and their requesters
     * notified). Unanswered requests expire after RequestOutcomeService::REPLY_HOURS.
     */
    public function schedTeleStore(Request $req, PhysicianScheduleService $schedule)
    {
        $validated = $req->validate([
            'doctor_id' => ['required', 'integer'],
            'patient_id' => ['required', 'integer', 'exists:tbl_master_patient,id'],
            'title' => ['required', 'string', 'max:255'],
            'sched_date' => ['required', 'date_format:Y-m-d'],
            'sched_from' => ['required', 'date_format:H:i'],
            'meeting_id' => ['nullable', 'integer'],
        ]);

        $user = Auth::user();
        if (!PatientV2::visibleTo($user)->whereKey($validated['patient_id'])->exists()) {
            throw ValidationException::withMessages(['patient_id' => 'Pick a patient from your list.']);
        }

        $existing = null;
        if ($req->meeting_id) {
            $existing = PendingMeeting::where('id', $req->meeting_id)->where('user_id', $user->id)->where('status', 'Pending')->first();

            if (!$existing) {
                return response()->json(['message' => 'Meeting not found'], 404);
            }
            // Put back on hold by the physician's emergency: only the physician
            // re-confirms or rejects it, the requester can't move it elsewhere
            if ($existing->meet_id) {
                return response()->json(['message' => 'This teleconsultation is waiting for the physician to re-confirm it and can\'t be edited.'], 409);
            }
        }

        // Only receiving physicians can be requested, and never yourself
        if ((int) $validated['doctor_id'] === (int) $user->id || !PhysicianScheduleService::physicianQuery()->whereKey($validated['doctor_id'])->exists()) {
            throw ValidationException::withMessages(['doctor_id' => 'Pick an available physician.']);
        }

        $meet = DB::transaction(function () use ($validated, $user, $existing, $schedule) {
            // Serialize bookings per physician so two requesters cannot take the same slot.
            $doctor = User::whereKey($validated['doctor_id'])->lockForUpdate()->first();

            $slot = $schedule->findFreeSlot((int) $validated['doctor_id'], $validated['sched_date'], $validated['sched_from'], $existing?->id);
            if (!$slot) {
                throw ValidationException::withMessages([
                    'sched_from' => 'That time is no longer available. Please pick another slot.',
                ]);
            }

            // One open request per requester for the same physician and time
            $duplicate = PendingMeeting::where('user_id', $user->id)
                ->where('doctor_id', $validated['doctor_id'])
                ->where('status', 'Pending')
                ->whereNull('meet_id')
                ->whereDate('sched_date', $validated['sched_date'])
                ->where('sched_from', '<', $slot['to'])
                ->where('sched_to', '>', $slot['from'])
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'sched_from' => 'You already have a pending request with this physician at that time.',
                ]);
            }

            $data = [
                'user_id' => $user->id,
                'doctor_id' => $validated['doctor_id'],
                // The physician's own facility and specialty, not whatever the client sent
                'facility_id' => $doctor->facility_id,
                'tele_cate_id' => $doctor->doc_cat_id,
                'patient_id' => $validated['patient_id'],
                'title' => $validated['title'],
                'sched_date' => $validated['sched_date'],
                'sched_from' => $slot['from'],
                'sched_to' => $slot['to'],
                'status' => 'Pending',
            ];

            if ($existing) {
                $existing->update($data);

                return $existing;
            }

            return PendingMeeting::create($data);
        });

        // Other facilities waiting on the same time: the physician picks one of them
        $competing = PendingMeeting::where('doctor_id', $meet->doctor_id)
            ->where('status', 'Pending')
            ->whereNull('meet_id')
            ->whereKeyNot($meet->id)
            ->whereDate('sched_date', $meet->sched_date)
            ->where('sched_from', '<', $meet->sched_to)
            ->where('sched_to', '>', $meet->sched_from)
            ->count();

        // Notify AFTER successful save
        app(NotificationService::class)->notify(
            (int) $meet->doctor_id,
            'request',
            'New Teleconsultation Request',
            trim(optional($user->facility)->facilityname . ' · ' . Carbon::parse($meet->sched_date)->format('M j') . ', ' . Carbon::parse($meet->sched_from)->format('g:i A'), ' ·')
                . ($competing ? ' · ' . $competing . ' other ' . ($competing === 1 ? 'request' : 'requests') . ' for this time' : ''),
            '/homes?tab=pending&request=' . $meet->id, // opens its Set Schedule dialog
            ['request_id' => $meet->id],
        );

        return response()->json([
            'message' => 'Teleconsultation scheduled successfully',
            'data' => $meet,
        ]);
    }

    public function meetingInfoV2(Request $request)
    {
        $request->validate([
            'meet_id' => 'required|exists:teleconsults,id',
        ]);

        // The seven form relations are NOT eager loaded here any more: each meeting
        // can now have one row per role, so they are loaded below for this user only.
        $meeting = Teleconsult::with(['patient', 'doctor', 'pendmeet', 'encoded', 'docorder'])->findOrFail($request->meet_id);

        $access = $meeting->accessFor($request->user()?->id);
        abort_if(!$access, 403, 'You do not have access to this consultation.');
        $role = $access['role'];

        // Only this user's own forms. The other participant's rows are available
        // through the get-* endpoints, which return them as `other`.
        $meeting->load([
            'clinical'    => fn($q) => $q->forRole($role),
            'covidassess' => fn($q) => $q->forRole($role),
            'covidscreen' => fn($q) => $q->forRole($role),
            'diagassess'  => fn($q) => $q->forRole($role),
            'planmanage'  => fn($q) => $q->forRole($role),
            'phyexam'     => fn($q) => $q->forRole($role),
            'demoprof'    => fn($q) => $q->forRole($role),
        ]);

        // Doctors (the accepting side) can also read the requester's copy of each form,
        // read only. The requester (RHU) never receives the doctor's forms.
        $other = null;
        if ($role === 'accepter') {
            $other = [];
            $forms = [
                'demographic_profile' => \App\Models\DemoProfile::class,
                'clinical_history'    => \App\Models\ClinicalHistory::class,
                'covid_assessment'    => \App\Models\CovidAssessment::class,
                'covid_screening'     => \App\Models\CovidScreening::class,
                'diagnosis'           => \App\Models\DiagnosisAssessment::class,
                'plan_management'     => \App\Models\PlanManagement::class,
                'physical_exam'       => \App\Models\PhysicalExam::class,
            ];

            foreach ($forms as $key => $model) {
                $other[$key] = $model::where('meeting_id', $meeting->id)->forRole('requester')->first();
            }
        }

        return response()->json([
            'data' => [
                'my_role' => $role,
                'can_edit' => $access['can_edit'],
                'finished' => $access['finished'],
                'other' => $other,

                /* ===================== BASIC MEETING ===================== */
                'meetID' => $meeting->id,
                'patient_id' => $meeting->patient_id,
                'facID' => $meeting->facID ?? null,
                'case_no' => $meeting->demoprof->case_no ?? $meeting->id,
                'date_meeting' => $meeting->date_meeting,
                'date_meeting' => $meeting->date_meeting,
                'datetimemeet' => $meeting->date_meeting && $meeting->from_time ? $meeting->date_meeting . 'T' . $meeting->from_time : null,

                /* ===================== DOCTOR ===================== */
                'doctor' => [
                    'id' => $meeting->doctor->id ?? null,
                    'fname' => $meeting->doctor->fname ?? null,
                    'mname' => $meeting->doctor->mname ?? null,
                    'lname' => $meeting->doctor->lname ?? null,
                    'address' => $meeting->doctor_address, // accessor
                ],

                /* ===================== PATIENT ===================== */
                'patient' => [
                    'id' => $meeting->patient->id ?? null,
                    'pat_fname' => $meeting->patient->pat_fname ?? null,
                    'pat_mname' => $meeting->patient->pat_mname ?? null,
                    'pat_lname' => $meeting->patient->pat_lname ?? null,
                    'pat_mobile' => $meeting->patient->pat_mobile ?? null,
                    'pat_birthDate' => $meeting->patient->pat_birthDate ?? null,
                    'sex_code' => $meeting->patient->sex_code ?? null,
                    'civil_stat_code' => $meeting->patient->civil_stat_code ?? null,
                    'religion_code' => $meeting->patient->religion_code ?? null,
                    'educattainment' => $meeting->patient->educattainment ?? null,
                    'occupation_sp' => $meeting->patient->occupation_sp ?? null,
                    'monthly_income' => $meeting->patient->monthly_income ?? null,
                    'pat_philhealth' => $meeting->patient->pat_philhealth ?? null,
                    'type_of_membership' => $meeting->patient->type_of_membership ?? null,
                    'address' => $meeting->patient_address, // accessor
                ],

                /* ===================== DEMOGRAPHIC PROFILE ===================== */
                'demographic_profile' => $meeting->demoprof
                    ? [
                        'tele_partner_platform' => $meeting->demoprof->tele_partner_platform,
                        'prior_tele_proper' => $meeting->demoprof->prior_tele_proper,
                        'is_patient_accompanied' => $meeting->demoprof->is_patient_accompanied,
                        'case_no' => $meeting->demoprof->case_no,
                        'name_of_companion' => $meeting->demoprof->name_of_companion,
                        'relationship' => $meeting->demoprof->relationship,
                        'phone_no' => $meeting->demoprof->phone_no,
                    ]
                    : null,

                /* ===================== RELATED CLINICAL DATA ===================== */
                'clinical_history' => $meeting->clinical,
                'covid_assessment' => $meeting->covidassess,
                'covid_screening' => $meeting->covidscreen,
                'diagnosis' => $meeting->diagassess,
                'plan_management' => $meeting->planmanage,
                'physical_exam' => $meeting->phyexam,

                /* ===================== META ===================== */
                'encoded_by' => $meeting->encoded,
                'pending_meeting' => $meeting->pendmeet,
                'doctor_order' => $meeting->docorder,
            ],
        ]);
    }


    public function __construct(private TeleFormsStoreFetchService $fetchService)
    {
    }

    // ------------------ Demographic Profile ------------------
    public function getDP($meeting_id)
    {
        return $this->fetchService->getTeleform(DemoProfile::class, $meeting_id, 'Demographic Profile');
    }

    public function storeDP(Request $request)
    {
        return $this->fetchService->storeTeleform($request, DemoProfile::class, 'Demographic Profile');
    }

    // ------------------ Clinical History ------------------
    public function getCH($meeting_id)
    {
        return $this->fetchService->getTeleform(ClinicalHistory::class, $meeting_id, 'Clinical History');
    }

    public function storeCH(Request $request)
    {
        return $this->fetchService->storeTeleform($request, ClinicalHistory::class, 'Clinical History');
    }

    // ------------------ Physical Exam ------------------
    public function getPE($meeting_id)
    {
        return $this->fetchService->getTeleform(PhysicalExam::class, $meeting_id, 'Physical Exam');
    }

    public function storePE(Request $request)
    {
        return $this->fetchService->storeTeleform($request, PhysicalExam::class, 'Physical Exam');
    }

    // ------------------ Covid-19 Screening ------------------
    public function getCV($meeting_id)
    {
        return $this->fetchService->getTeleform(CovidScreening::class, $meeting_id, 'Covid-19 Screening');
    }

    public function storeCV(Request $request)
    {
        return $this->fetchService->storeTeleform($request, CovidScreening::class, 'Covid-19 Screening');
    }

    // ------------------ Clinical Assessment ------------------
    public function getCA($meeting_id)
    {
        return $this->fetchService->getTeleform(CovidAssessment::class, $meeting_id, 'Clinical Assessment');
    }

    public function storeCA(Request $request)
    {
        return $this->fetchService->storeTeleform($request, CovidAssessment::class, 'Clinical Assessment');
    }

    // ------------------ Diagnosis Assessment ------------------
    public function getDA($meeting_id)
    {
        return $this->fetchService->getTeleform(DiagnosisAssessment::class, $meeting_id, 'Diagnosis Assessment');
    }

    public function storeDA(Request $request)
    {
        return $this->fetchService->storeTeleform($request, DiagnosisAssessment::class, 'Diagnosis Assessment');
    }

    // ------------------ Plan of Management ------------------
    public function getPM($meeting_id)
    {
        return $this->fetchService->getTeleform(PlanManagement::class, $meeting_id, 'Plan of Management');
    }

    public function storePM(Request $request)
    {
        return $this->fetchService->storeTeleform($request, PlanManagement::class, 'Plan of Management');
    }

    // ------------------ Reference lists for the forms ------------------
    public function getFacilities()
    {
        return $this->list(Facility::orderBy('facilityname', 'asc')->get(['id', 'facilityname']));
    }

    public function getCountries()
    {
        return $this->list(Countries::orderBy('en_short_name', 'asc')->get(['num_code', 'en_short_name', 'nationality']));
    }

    public function getRegions()
    {
        return $this->list(Region::orderBy('reg_desc', 'asc')->get(['reg_psgc', 'reg_desc', 'reg_code']));
    }

    public function getProvinces()
    {
        return $this->list(Province::orderBy('prov_name')->get(['prov_code', 'prov_name', 'prov_psgc']));
    }

    public function getMunicipalCities()
    {
        // prov_psgc is what lets the client filter cities by the chosen province.
        return $this->list(MunicipalCity::orderBy('muni_name')->get(['muni_psgc', 'muni_name', 'zipcode', 'prov_psgc']));
    }

    public function getBarangays()
    {
        return $this->list(Barangay::orderBy('brg_name')->get(['brg_psgc', 'brg_name']));
    }

    private function list($rows)
    {
        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    /** Prescriptions for the plan of management form. */
    public function prescriptionList(Request $request)
    {
        $keyword = (string) $request->query('keyword', '');

        $data = Prescription::with('drugmed') // include relation for drug name
            ->where(function ($q) use ($keyword) {
                $q->where('presc_code', 'like', "%$keyword%")
                    ->orWhere('drug_id', 'like', "%$keyword%")
                    ->orWhere('type_of_medicine', 'like', "%$keyword%");
            })
            ->orderBy('presc_code', 'asc')
            ->get()
            ->map(fn ($presc) => [
                'presc_code' => $presc->presc_code,
                'type_of_medicine' => $presc->type_med(),
                'drugcode' => optional($presc->drugmed)->drugcode,
                'frequency' => $presc->freq(),
                'dose_regimen' => $presc->dose_reg(),
                'total_qty' => $presc->total_qty,
            ]);

        return response()->json($data);
    }

    /**
     * Accept (schedule) or decline a Pending request addressed to me.
     * On accept the requested slot is used unless the physician sends another
     * date/time; either way it must not clash with the physician's other
     * teleconsults or unavailability (other requests never block; accepting
     * declines the ones at an overlapping time). A reason is required to
     * decline. The status check, the booking and the status change happen in one
     * locked transaction; notifications go out only after it commits.
     */
    public function acceptDeclineMeeting($id, Request $req, PhysicianScheduleService $schedule)
    {
        $user = Auth::user();
        $userfac = $user->facility?->facilityname;
        $req->validate([
            'action' => ['required', 'in:Accept,Declined'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'time' => ['nullable', 'date_format:H:i'],
            'duration' => ['nullable', 'integer', 'min:5', 'max:240'],
            // The requester sees why their request was rejected (pending_meetings.remarks is varchar 255)
            'remarks' => ['nullable', 'required_if:action,Declined', 'string', 'max:255'],
        ], [
            'remarks.required_if' => 'Please give a reason for rejecting this request.',
        ]);

        $action = $req->action;
        $outcomes = app(RequestOutcomeService::class);
        // An unanswered request past its reply window can no longer be accepted
        $outcomes->expireStale($user->id);

        [$meet, $teleconsult, $lost] = DB::transaction(function () use ($id, $req, $user, $action, $schedule, $outcomes) {
            // Same per-physician lock as booking, so accepts, bookings and emergencies serialize
            User::whereKey($user->id)->lockForUpdate()->first();

            $meet = PendingMeeting::lockForUpdate()->find($id);
            if (!$meet || (int) $meet->doctor_id !== (int) $user->id) {
                abort(404, 'Request not found.');
            }
            if ($meet->status !== 'Pending') {
                $closedBecause = str_starts_with((string) $meet->remarks, RequestOutcomeService::WITHDRAWN_PREFIX)
                    ? 'The requester withdrew this request.'
                    : ($meet->remarks === RequestOutcomeService::RECONFIRM_EXPIRED_REMARK
                    ? 'No new time was chosen within ' . RequestOutcomeService::RECONFIRM_HOURS . ' hours, so this re-confirmation was closed. The requester has been asked to request another time.'
                    : (in_array($meet->remarks, [RequestOutcomeService::EXPIRED_REMARK, RequestOutcomeService::PASSED_REMARK], true)
                    ? 'This request expired without a reply and was closed. The requester has been asked to choose another time.'
                    : ($meet->remarks === RequestOutcomeService::LOST_REMARK
                        ? 'You already accepted another request for this time, so this one was closed.'
                        : 'This request was already ' . strtolower($meet->status) . '.')));
                abort(409, $closedBecause);
            }

            if ($action !== 'Accept') {
                // meet_id is kept, so a re-confirmation that is rejected stays linked to its on-hold teleconsult
                $meet->update(['status' => 'Declined', 'remarks' => $req->remarks]);

                return [$meet, null, collect()];
            }

            if ($req->filled('date_from') && $req->filled('time')) {
                $date = $req->date_from;
                $time = $req->time . ':00';
                $minutes = (int) ($req->duration ?: 30);
            } elseif ($meet->sched_date) {
                $date = Carbon::parse($meet->sched_date)->toDateString();
                $time = $meet->sched_from;
                $minutes = (int) Carbon::parse($meet->sched_from)->diffInMinutes(Carbon::parse($meet->sched_to));
            } else {
                throw ValidationException::withMessages(['time' => 'Pick a date and time for this teleconsultation.']);
            }

            $start = Carbon::parse($date . ' ' . $time);
            $end = $start->copy()->addMinutes($minutes);
            if ($start->isPast()) {
                throw ValidationException::withMessages(['time' => 'That time has already passed. Pick a later time.']);
            }
            if (!$end->isSameDay($start) && $end->format('H:i') !== '00:00') {
                throw ValidationException::withMessages(['time' => 'The teleconsultation must end on the same day.']);
            }
            if ($end->format('H:i') === '00:00') {
                $end = $start->copy()->setTime(23, 59);
            }
            $endtime = $end->format('H:i:s');

            $conflict = $schedule->conflictFor((int) $meet->doctor_id, $date, $time, $endtime, $meet->id);
            if ($conflict === 'unavailable') {
                throw ValidationException::withMessages([
                    'time' => 'You marked yourself unavailable at that time. Pick a different time or reject the request.',
                ]);
            }
            if ($conflict === 'booked') {
                throw ValidationException::withMessages([
                    'time' => 'You already have a teleconsultation at that time.',
                ]);
            }

            // A teleconsult put on hold by an emergency: re-confirm the same row, so
            // its forms and history stay attached. Only if it is still this
            // physician's consult for this patient; otherwise book a new one.
            $onHold = $meet->meet_id
                ? Teleconsult::withoutGlobalScope('notOnHold')
                    ->where('on_hold', 1)
                    ->where('doctor_id', $meet->doctor_id)
                    ->where('patient_id', $meet->patient_id)
                    ->find($meet->meet_id)
                : null;

            if ($onHold) {
                $onHold->update([
                    'date_meeting' => $date,
                    'from_time' => $time,
                    'to_time' => $endtime,
                    'title' => $meet->title,
                    'on_hold' => 0,
                    // New time: its reminder and "not started" notices go out again
                    'reminded_at' => null,
                    'late_notified_at' => null,
                    'busy_notified_at' => null,
                ]);
                $teleconsult = $onHold;
            } else {
                $teleconsult = Teleconsult::create([
                    'user_id' => $meet->user_id,
                    'doctor_id' => $meet->doctor_id,
                    'patient_id' => $meet->patient_id,
                    'date_meeting' => $date,
                    'from_time' => $time,
                    'to_time' => $endtime,
                    'title' => $meet->title,
                    'password' => 'doh' . Str::random(5),
                    'is_started' => 0,
                ]);
            }

            $meet->update(['status' => 'Accept', 'meet_id' => $teleconsult->id]);

            // The time is taken now: other requests for it are closed
            $lost = $outcomes->declineOverlapping($meet, $date, $time, $endtime);

            return [$meet, $teleconsult, $lost];
        });

        // Notify only after the commit; NotificationService never throws
        $doctorName = trim('Dr. ' . $user->fname . ' ' . $user->lname);
        if ($action == 'Accept') {
            app(NotificationService::class)->notify(
                (int) $meet->user_id,
                'accepted',
                'Teleconsultation Accepted',
                $doctorName . ' · ' . Carbon::parse($teleconsult->date_meeting)->format('M j') . ', ' . Carbon::parse($teleconsult->from_time)->format('g:i A'),
                '/homes?tab=join',
                ['request_id' => $meet->id, 'meet_id' => $teleconsult->id],
            );
            $outcomes->notifyLost($lost, $user);
        } else {
            app(NotificationService::class)->notify(
                (int) $meet->user_id,
                'declined',
                'Teleconsultation Request Declined',
                $doctorName . ': ' . $meet->remarks,
                '/homes?tab=requests',
                ['request_id' => $meet->id],
            );
        }

        return response()->json([
            'message' => $action == 'Accept' ? 'Teleconsultation scheduled.' : 'Request declined.',
            'meet_id' => $teleconsult?->id,
            // Other requests for the same time that were declined because of this accept
            'declined_others' => $lost->count(),
        ]);
    }

    public function mycalendarMeetings(Request $req)
    {
        $user = Auth::user();
        $data = Teleconsult::select('teleconsults.*', 'teleconsults.id as meetID', 'teleconsults.user_id as Creator', 'teleconsults.doctor_id as RequestTo', 'pat.pat_lname as patLname', 'pat.pat_fname as patFname', 'pat.pat_mname as patMname', 'pat.id as PatID')->leftJoin('tbl_master_patient as pat', 'teleconsults.patient_id', '=', 'pat.id');
        $data = $data
            ->with('doctor.facility')
            ->where(function ($q) use ($user) {
                $q->where('teleconsults.doctor_id', '=', $user->id)->orWhere('teleconsults.user_id', '=', $user->id);
            })
            ->orderBy('teleconsults.date_meeting', 'asc')
            ->get();
        $result = [];
        $join = '';
        foreach ($data as $value) {
            if ($value->RequestTo == $user->id) {
                $join = 'no';
            } elseif ($value->Creator == $user->id) {
                $join = 'yes';
            }
            $values = [
                'id' => $value->id,
                'title' => $value->title,
                'start' => $value->date_meeting . 'T' . $value->from_time,
                'end' => $value->date_meeting . 'T' . $value->to_time,
                'allow' => $join,
                'facility' => $value->doctor?->facility?->facilityname,
                'patient' => trim(($value->patFname ?? '') . ' ' . ($value->patMname ? $value->patMname . ' ' : '') . ($value->patLname ?? '')),
                'doctor' => $value->doctor ? trim(($value->doctor->fname ?? '') . ' ' . ($value->doctor->mname ? $value->doctor->mname . ' ' : '') . ($value->doctor->lname ?? '')) : null,
            ];
            array_push($result, $values);
        }

        return json_encode($result);
    }

    public function enterConsult(Request $req)
    {
        $tel = Teleconsult::find($req->consult_id);
        if (!$tel) {
            return $this->unavailableConsult($req->consult_id);
        }
        $this->participantsOnly($tel);

        return response()->json($tel);
    }

    /**
     * The signed pass into this consult's video call, and the relay settings for it
     * (CallAccessService). The call page asks for it before joining the room.
     */
    public function callAccess($id, CallAccessService $access)
    {
        $tel = Teleconsult::find($id);
        if (!$tel) {
            return $this->unavailableConsult($id);
        }
        $this->participantsOnly($tel);

        $token = $access->tokenFor($tel, (int) Auth::id());
        abort_if(!$token, 503, 'Video calls are not set up on this server (REALTIME_SECRET is missing).');

        return response()->json([
            'token' => $token,
            'ice_servers' => $access->iceServers((int) Auth::id()),
        ]);
    }

    public function startConsult(Request $req)
    {
        $user = Auth::user();
        $userfac = $user->facility?->facilityname;
        // Not started MISSED_HOURS after its time: it is closed, not started
        app(TeleconsultOutcomeService::class)->closeMissed($user->id);
        $tel = Teleconsult::find($req->consult_id);
        if (!$tel) {
            return $this->unavailableConsult($req->consult_id);
        }
        $this->participantsOnly($tel);

        $isPhysician = (int) $tel->doctor_id === (int) $user->id;

        // Closed without a real consultation: nothing to enter
        if ((int) $tel->is_finished && in_array($tel->outcome, ['no_show', 'interrupted'], true)) {
            return response()->json([
                'message' => $tel->outcome === 'no_show'
                    ? 'This teleconsultation was closed because the requester did not join.'
                    : 'This teleconsultation was closed because the physician left and did not return that day.',
                'finished' => true,
            ], 409);
        }

        if (!$isPhysician && $tel->paused_at) {
            return response()->json([
                'message' => 'The physician stepped away: ' . rtrim((string) $tel->pause_reason, '.') . '. You will be notified when they return.',
                'paused' => true,
            ], 409);
        }

        // Only the consult's physician starts it (also when they booked it themselves)
        if ($isPhysician) {
            $resumed = false;
            if (!$tel->start_time) {
                // Conditional (the global scope adds "not cancelled"), so a cancel
                // landing at the same moment either wins or loses cleanly
                $started = Teleconsult::whereKey($tel->id)->whereNull('start_time')
                    ->update(['is_started' => 1, 'start_time' => now()]);
                if (!$started && !Teleconsult::find($tel->id)) {
                    return $this->unavailableConsult($req->consult_id);
                }
            } elseif ($tel->paused_at) {
                $resumed = app(TeleconsultOutcomeService::class)->resume($tel);
            }
            if ((int) $tel->user_id !== (int) $user->id && !(int) $tel->is_finished) {
                app(NotificationService::class)->notify(
                    (int) $tel->user_id,
                    'started',
                    $resumed ? 'The physician is back' : 'Teleconsultation Started',
                    $tel->title . ($userfac ? ' · ' . $userfac : '') . ($resumed ? '. They are back in the call. Join now.' : '. Join now.'),
                    '/homes?tab=join',
                    ['meet_id' => $tel->id],
                );
            }
        } elseif ($tel->start_time && !(int) $tel->is_finished) {
            // The requester entered the call: no reminder, no no-show
            Teleconsult::whereKey($tel->id)->whereNull('joined_at')->update(['joined_at' => now()]);
        }

        return response()->json(Teleconsult::find($req->consult_id));
    }

    /**
     * Cancel a teleconsult before it starts ("Can't start" for the physician,
     * Cancel for the requester), with a reason the other side sees. With
     * reschedule=1 the physician instead moves it back to their Pending queue
     * to choose another time (as a day off does).
     */
    public function cancelConsult($id, Request $req, TeleconsultOutcomeService $consults)
    {
        $data = $req->validate([
            // Copied into request remarks (varchar 255) after "Cancelled by the physician: "
            'reason' => ['required', 'string', 'max:200'],
            'reschedule' => ['nullable', 'boolean'],
        ], [
            'reason.required' => 'Please give a reason.',
        ]);

        $result = $consults->cancel((int) $id, Auth::user(), $data['reason'], $req->boolean('reschedule'));

        return response()->json([
            'message' => $result['outcome'] === 'on_hold'
                ? 'Moved to your Pending requests. Choose another time there, or reject it.'
                : 'Teleconsultation cancelled. The other side has been notified.',
            'outcome' => $result['outcome'],
        ]);
    }

    /**
     * The physician leaves a started call with a reason the requester sees:
     * for now (paused; Resume from Start), or with continue_later=1 to continue
     * another day (back to their Pending queue to re-confirm a time).
     */
    public function leaveConsult($id, Request $req, TeleconsultOutcomeService $consults)
    {
        $data = $req->validate([
            // Copied into request remarks (varchar 255) after "Physician had to leave the call: "
            'reason' => ['required', 'string', 'max:200'],
            'continue_later' => ['nullable', 'boolean'],
        ], [
            'reason.required' => 'Please give a reason.',
        ]);

        $result = $consults->leave((int) $id, Auth::user(), $data['reason'], $req->boolean('continue_later'));

        return response()->json([
            'message' => $result['outcome'] === 'on_hold'
                ? 'Moved to your Pending requests. Choose another time there. The forms are kept.'
                : 'Paused. Use Resume under Start when you are back. If not resumed today, it is closed.',
            'outcome' => $result['outcome'],
        ]);
    }

    /** "Requester didn't join": the physician closes a call nobody joined. */
    public function noShowConsult($id, TeleconsultOutcomeService $consults)
    {
        $consults->markNoShow((int) $id, Auth::user());

        return response()->json([
            'message' => 'Closed: the requester did not join. They were asked to request another time. You can still write your notes in its forms.',
            'outcome' => 'no_show',
        ]);
    }

    /**
     * The requester withdraws their own Pending request, with a reason the
     * physician sees. Re-confirmations go through cancelConsult instead.
     */
    public function withdrawRequest($id, Request $req, RequestOutcomeService $outcomes)
    {
        $data = $req->validate([
            // Copied into remarks (varchar 255) after "Withdrawn by the requester: "
            'reason' => ['required', 'string', 'max:200'],
        ], [
            'reason.required' => 'Please give a reason.',
        ]);

        $outcomes->withdraw((int) $id, Auth::user(), $data['reason']);

        return response()->json(['message' => 'Request withdrawn. The physician has been notified.', 'outcome' => 'withdrawn']);
    }

    /** Only the physician and the requester enter, start or end a teleconsult. */
    private function participantsOnly(Teleconsult $tel): void
    {
        abort_if($tel->roleFor(Auth::id()) === null, 403, 'You are not part of this teleconsultation.');
    }

    /** Why a teleconsult can't be entered: cancelled (with the reason) or on hold. */
    private function unavailableConsult($id)
    {
        $tel = Teleconsult::withoutGlobalScopes()->find($id);
        // The reason is for its two participants only
        if ($tel?->isCancelled() && $tel->roleFor(Auth::id())) {
            return response()->json([
                'message' => 'This teleconsultation was cancelled: ' . rtrim((string) $tel->cancel_reason, '.') . '.',
                'cancelled' => true,
            ], 409);
        }

        return response()->json(['message' => 'This teleconsultation is not available. It may have been put on hold by the physician.'], 404);
    }

    public function stopConsult(Request $request)
    {
        $tel = Teleconsult::find($request->consult_id);
        if (!$tel) {
            return response()->json(['message' => 'Teleconsult not found'], 404);
        }
        $this->participantsOnly($tel);

        // Never started: there is nothing to finish. Without this, the requester leaving
        // the call page early would record a consultation that did not happen.
        if (!$tel->start_time && !(int) $tel->is_started && !(int) $tel->is_finished) {
            return response()->json(['message' => 'This teleconsultation has not started yet.', 'path' => null], 409);
        }

        // Closed already as nobody joined / never resumed: End on a stale call page
        // must not turn that into a held consultation
        if ((int) $tel->is_finished && in_array($tel->outcome, ['no_show', 'interrupted'], true)) {
            return response()->json(['message' => 'This teleconsultation was already closed.', 'path' => null]);
        }

        // Paused: only the physician decides (Resume, or End). The requester closing
        // their page meanwhile must not finish it.
        if ($tel->paused_at && (int) $tel->doctor_id !== (int) $request->user()?->id) {
            return response()->json(['message' => 'The physician stepped away and may still resume this teleconsultation.', 'paused' => true], 409);
        }

        $request->validate([
            'consult_id' => 'required|integer',
            'video' => 'nullable|file|mimes:webm,mp4,mov,avi|max:51200', // now optional
        ]);

        $path = null;
        if ($request->hasFile('video')) {
            // Not the public disk: this is a medical recording
            $path = $request->file('video')->store('consult_videos/' . $tel->id, 'local');
        }

        $tel->update([
            'is_finished' => 1,
            'finish_time' => now(),
            'outcome' => 'completed',
            // Ended by a person after all (it may have been closed automatically first)
            'auto_closed_at' => null,
            'paused_at' => null,
            'pause_reason' => null,
        ]);

        // Tell the other participant, so their teleconsultation list shows this as
        // finished without waiting for a manual refresh. Only the other one — the
        // person who just clicked End does not need telling.
        $endedBy = optional($request->user())->id;
        foreach (array_unique([$tel->user_id, $tel->doctor_id]) as $notifyId) {
            if ($notifyId && $notifyId !== $endedBy) {
                app(NotificationService::class)->notify(
                    (int) $notifyId,
                    'finished',
                    'Teleconsultation Finished',
                    $tel->title . ' has ended.',
                    '/homes',
                    ['meet_id' => $tel->id],
                );
            }
        }

        return response()->json([
            'message' => 'Consultation ended successfully',
            'path' => $path,
        ]);
    }
}
