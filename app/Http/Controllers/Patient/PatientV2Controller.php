<?php

namespace App\Http\Controllers\Patient;

use App\Http\Controllers\Controller;
use App\Models\PatientV2;
use App\Models\Teleconsult;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The patient master list. Every method is limited to the patients the signed-in
 * user may see (PatientV2::visibleTo, set by PATIENT_ACCESS); changing one is limited
 * further, to the facility that added them (PatientV2::editableBy).
 */
class PatientV2Controller extends Controller
{
    /** What the list and its pickers show. The full record comes from show(). */
    private const LIST_COLUMNS = [
        'id', 'pat_fname', 'pat_mname', 'pat_lname', 'pat_birthDate', 'sex_code',
        'civil_stat_code', 'pat_mobile', 'pat_image', 'bgycode',
    ];

    /**
     * Columns the client may write. Everything else (id, encoder, entry dates, sync
     * flags) is set here on the server or not at all.
     */
    private const WRITABLE = [
        'prefix_code', 'pat_lname', 'pat_fname', 'pat_mname', 'suffix_code', 'sex_code',
        'pat_birthDate', 'pat_birthplace', 'civil_stat_code', 'maiden_lastname', 'maiden_middlename',
        'educattainment', 'occupation_code', 'date_of_effectivity', 'occupation_sp', 'phic_employer_no',
        'phic_employer_name', 'monthly_income', 'nationality', 'tax_id_num', 'religion_code',
        'IndigenousGroup', 'ethnic_code', 'bloodtype_code', 'mot_fname', 'mot_lname', 'mot_mname',
        'mot_birthdate', 'country_code', 'pat_str', 'regcode', 'provcode', 'citycode', 'bgycode',
        'zipcode', 'patient_address', 'pat_email', 'pat_mobile', 'pat_landline', 'family_member_code',
        'family_member_sp', 'fhNumber', 'nhts', 'hhnumber', 'cct_nhts', 'fsNumber', 'phic_member',
        'pat_philhealth', 'pat_philhealth_dep', 'philhealth_status_code', 'pDependentType_code',
        'pMemberLname', 'pMemberFname', 'pMemberMname', 'pMemberBdate', 'pMemberSuffix', 'pMemberSex',
        'type_of_membership', 'phil_sub_code', 'PCB_nhts', 'enlist_date', 'Patient_Type', 'uploaded',
        'date_uploaded', 'validated', 'phic_stat', 'master_patient_perm_id', 'pat_temp_id',
        'PHIEsubmitted_date', 'PHIESYNC',
    ];

    /** sort= values of the list => what they order by. */
    private const SORTS = [
        'name' => ['pat_lname', 'pat_fname'],
        'sex_code' => ['sex_code'],
        'brg_name' => ['bgycode'],
        'newest' => ['id'],
    ];

    /**
     * A page of patients: page, per_page (max 100), search (name, barangay, mobile
     * or patient number), sort and desc.
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'in:' . implode(',', array_keys(self::SORTS))],
            'desc' => ['nullable', 'boolean'],
        ]);

        $query = PatientV2::query()->visibleTo($request->user())
            ->select(self::LIST_COLUMNS)
            ->with('barangay:brg_psgc,brg_name');

        // Every word must match something, so "dela cruz juan" and "juan cruz" both work
        foreach (preg_split('/[\s,]+/', trim($data['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            // The list shows "JUAN M.": the full stop isn't part of the name
            $word = rtrim($word, '.');
            if ($word === '') {
                continue;
            }
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $query->where(function ($q) use ($like) {
                // The name columns are varbinary, which compares case-sensitively
                foreach (['pat_fname', 'pat_mname', 'pat_lname'] as $column) {
                    $q->orWhereRaw("CONVERT($column USING utf8mb4) LIKE ?", [$like]);
                }
                $q->orWhere('pat_mobile', 'like', $like)
                    ->orWhere('pat_temp_id', 'like', $like)
                    ->orWhereHas('barangay', fn ($b) => $b->where('brg_name', 'like', $like));
            });
        }

        $direction = $request->boolean('desc') ? 'desc' : 'asc';
        $sort = $data['sort'] ?? null;
        foreach (self::SORTS[$sort] ?? [] as $column) {
            $query->orderBy($column, $direction);
        }
        $query->orderByDesc('id'); // newest first by default, and a stable order between pages

        $page = $query->paginate((int) ($data['per_page'] ?? 25));
        $page->getCollection()->each(fn ($p) => $this->withBarangayName($p));

        return response()->json([
            'data' => $page->items(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ]);
    }

    /** One patient's full record. */
    public function show(Request $request, $id)
    {
        $patient = PatientV2::with('barangay:brg_psgc,brg_name')->visibleTo($request->user())->find($id);
        if (!$patient) {
            return response()->json(['status' => 'error', 'message' => 'Patient not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->withBarangayName($patient),
            'can_edit' => PatientV2::editableBy($request->user())->whereKey($patient->id)->exists(),
        ]);
    }

    /**
     * The patient's consultations, newest first, for the profile's Teleconsultations
     * tab. can_open: this user may read its forms (the same rule as Teleconsult::accessFor).
     */
    public function consultations(Request $request, $id)
    {
        $user = $request->user();
        if (!PatientV2::visibleTo($user)->whereKey($id)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Patient not found'], 404);
        }

        // They may open the patient, so a doctor may read every one of these
        $isDoctor = Teleconsult::isDoctorAccount($user);

        $consults = Teleconsult::withoutGlobalScope('notCancelled')
            ->with(['doctor:id,fname,mname,lname,doc_cat_id', 'doctor.doccat:id,category_name'])
            ->where('patient_id', $id)
            ->orderByDesc('date_meeting')->orderByDesc('from_time')
            ->get(['id', 'title', 'date_meeting', 'from_time', 'to_time', 'is_finished', 'cancelled_at', 'doctor_id', 'user_id'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'title' => $c->title,
                'date_meeting' => $c->date_meeting,
                'from_time' => $c->from_time,
                'to_time' => $c->to_time,
                'is_finished' => $c->is_finished,
                'cancelled' => $c->isCancelled(),
                'doctor' => $c->doctor,
                'can_open' => !$c->isCancelled() && ($isDoctor || $c->roleFor($user->id) !== null),
            ]);

        return response()->json(['status' => 'success', 'data' => $consults]);
    }

    /** Add a patient, or with an id update one. */
    public function storeOrUpdate(Request $request)
    {
        $request->validate([
            'id' => 'nullable|integer',
            'regcode' => 'required|string|max:2',
            'provcode' => 'required|string|max:4',
            'citycode' => 'required|string|max:6',
            'bgycode' => 'required|string|max:9',
            'pat_fname' => 'required|string',
            'pat_lname' => 'required|string',
            'pat_mname' => 'required|string',
            'sex_code' => 'required',
            'pat_birthDate' => 'required|date',
            'pat_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        // One save at a time per user, so a double click can't add the same patient twice
        return DB::transaction(function () use ($request) {
            User::whereKey($request->user()->id)->lockForUpdate()->first();

            return $this->save($request);
        });
    }

    private function save(Request $request)
    {
        $user = $request->user();
        if ($request->filled('id')) {
            $patient = PatientV2::query()->visibleTo($user)->find($request->input('id'));
            if (!$patient) {
                return response()->json(['message' => 'Patient not found'], 404);
            }
            if (!PatientV2::editableBy($user)->whereKey($patient->id)->exists()) {
                return response()->json(['message' => 'Only the facility that added this patient can change their details.'], 403);
            }
        } else {
            if ($this->alreadyListed($request)) {
                return response()->json(['message' => 'Patient already exists in list'], 409);
            }
            $patient = new PatientV2();
            // Who added them and where. Kept on later edits: the facility decides who sees them.
            $patient->userid = $user->id;
            $patient->facility_id = $user->facility_id ?: null;
            $patient->date_entered = now()->toDateString();
            $patient->time_entered = now()->toTimeString();
        }

        $patient->fill($request->only(self::WRITABLE));
        if ($request->hasFile('pat_image')) {
            $patient->pat_image = $this->storePhoto($request->file('pat_image'), $patient->pat_image);
        }

        $patient->date_updated = now()->toDateString();
        $patient->time_updated = now()->toTimeString();

        // NOT NULL columns without a default
        $patient->fsNumber = $patient->fsNumber ?? '';
        $patient->phic_member = $patient->phic_member ?? '0';
        $patient->uploaded = $patient->uploaded ?? '0';
        $patient->validated = $patient->validated ?? '0';
        $patient->phic_stat = $patient->phic_stat ?? '0';
        $patient->PCB_nhts = $patient->PCB_nhts ?? '0';
        $patient->save();

        return response()->json([
            'status' => true,
            'message' => 'Patient successfully saved.',
            'data' => $patient,
        ]);
    }

    /** Same first, middle and last name as a patient this user can already see. */
    private function alreadyListed(Request $request): bool
    {
        $query = PatientV2::query()->visibleTo($request->user());
        foreach (['pat_fname', 'pat_mname', 'pat_lname'] as $column) {
            $query->whereRaw("LOWER(TRIM(CONVERT($column USING utf8mb4))) = ?", [mb_strtolower(trim($request->input($column)))]);
        }

        return $query->exists();
    }

    /** Saves the photo under public/ and removes the one it replaces. */
    private function storePhoto($file, ?string $old): string
    {
        $folder = 'images/profilepictures/';

        // The extension comes from the file's content: the uploader's file name could
        // end in .html, which the browser would then run as a page of this site
        $name = time() . '_' . uniqid() . '.' . $file->extension();
        $file->move(public_path($folder), $name);

        if ($old && str_starts_with($old, $folder) && is_file(public_path($folder . basename($old)))) {
            @unlink(public_path($folder . basename($old)));
        }

        return $folder . $name;
    }

    /** The list shows brg_name; the relation itself is not sent. */
    private function withBarangayName(PatientV2 $patient): PatientV2
    {
        $patient->setAttribute('brg_name', $patient->barangay?->brg_name);

        return $patient->unsetRelation('barangay');
    }
}
