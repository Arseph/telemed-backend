<?php

use App\Http\Controllers\Patient\MedicalHistoryController as PatientMedicalHistoryController;
use App\Http\Controllers\Admin\HomeController as AdminHomeController;
use App\Http\Controllers\Admin\ManageController as AdminManageController;
use App\Http\Controllers\Admin\TeleController as AdminTeleController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PwResetCtrl;
use App\Http\Controllers\Doctor\HomeController as DoctorHomeController;
use App\Http\Controllers\Doctor\IssueConcernCtrl;
use App\Http\Controllers\Doctor\ManageController as DoctorManageController;
use App\Http\Controllers\Doctor\PatientController as DoctorPatientController;
use App\Http\Controllers\Patient\PatientV2Controller;
use App\Http\Controllers\Doctor\TeleConsultController as DoctorTeleConsultController;
use App\Http\Controllers\Manage\DtrController;
use App\Http\Controllers\Manage\UserController;
use App\Http\Controllers\Patient\HomeController as PatientHomeController;
use App\Http\Controllers\Patient\PatientController as PatientPatientController;
use App\Http\Controllers\ProfileCtrl;
use App\Http\Controllers\Superadmin\AuditTrailCtrl;
use App\Http\Controllers\Superadmin\DiagnosisController as SuperadminDiagnosisController;
use App\Http\Controllers\Superadmin\DocumentCtrl;
use App\Http\Controllers\Superadmin\DrugsMedsCtrl;
use App\Http\Controllers\Superadmin\HomeController as SuperadminHomeController;
use App\Http\Controllers\Superadmin\LabRequestCtrl;
use App\Http\Controllers\Superadmin\ManageController as SuperadminManageController;
use App\Http\Controllers\Tele\TeleController;
use App\Http\Controllers\Tele\DashboardController;
use App\Http\Controllers\Tele\ScheduleController;
use App\Http\Controllers\Notification\UserNotificationController;
use App\Http\Controllers\Feedback\FeedbackController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::group(['prefix' => 'auth'], function () {
    Route::post('dbms/login', [AuthController::class, 'dbmslogin']);
    Route::post('password/email', [PwResetCtrl::class, 'sendResetLink']);
    Route::post('password/reset', [PwResetCtrl::class, 'resetPassword']);
    Route::post('login', [AuthController::class, 'login']);
    // Logout and validate-token need the token itself: outside auth:sanctum they could
    // never see it, so logout did not revoke anything.
    Route::group(['middleware' => 'auth:sanctum'], function () {
        Route::get('logout', [AuthController::class, 'logout']);
        Route::get('validate-token', [AuthController::class, 'validateToken']);
    });
    // Route::group(['middleware' => 'auth:sanctum'], function () {
        // Manage Users — office network + account managers only
        Route::group(['middleware' => ['lan.only', 'auth:sanctum', 'account.manager']], function () {
            Route::get('users', [UserController::class, 'users']);
            Route::post('users', [UserController::class, 'store']);
            Route::delete('/users/{id}', [UserController::class, 'destroy']);
            Route::post('/users/{id}', [UserController::class, 'update']);
            Route::post('/users/{id}/deactivate', [UserController::class, 'deactivate']);
            Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword']);
        });
        // Route::get('users', [AuthController::class, 'users']);
        Route::get('dtr', [DtrController::class, 'dtr']);
    // });
});

Route::group(['prefix' => 'employee'], function () {
    Route::group(['middleware' => 'auth:sanctum'], function () {
        Route::get('me', [ProfileCtrl::class, 'me']);
        Route::get('profile-pic', [ProfileCtrl::class, 'profile']);
        Route::post('store/profile', [ProfileCtrl::class, 'storeProfile']);
        Route::post('store/profile-pic', [ProfileCtrl::class, 'storeProfilePic']);
        Route::post('store/security', [ProfileCtrl::class, 'storeSecurity']);
    });
});

Route::group(['middleware' => 'auth:sanctum'], function () {
    // Superadmin Module
    Route::get('superadmin', [SuperadminHomeController::class, 'index']);
    Route::get('/users', [SuperadminManageController::class, 'indexUser']);
    Route::group(['middleware' => ['lan.only', 'account.manager']], function () {
        Route::post('/user-deactivate/{id}', [SuperadminManageController::class, 'deactivateUser']);
        Route::post('/user-store', [SuperadminManageController::class, 'storeUser']);
    });
    Route::get('/facilities', [SuperadminManageController::class, 'indexFacility']);
    Route::get('/facilities/{id}/{type}', [SuperadminManageController::class, 'getMunandBrgy']);
    Route::post('/facility-store', [SuperadminManageController::class, 'storeFacility']);
    Route::post('/facility-delete/{id}', [SuperadminManageController::class, 'deleteFacility']);
    Route::get('/provinces', [SuperadminManageController::class, 'indexProvince']);
    Route::post('/province-store', [SuperadminManageController::class, 'storeProvince']);
    Route::post('/province-delete/{id}', [SuperadminManageController::class, 'deleteProvince']);
    Route::match(['GET', 'POST'], '/municipality/{province_id}/{province_name}', [SuperadminManageController::class, 'viewMunicipality']);
    Route::post('/municipality-store', [SuperadminManageController::class, 'storeMunicipality']);
    Route::post('/municipality-delete/{id}', [SuperadminManageController::class, 'deleteMunicipality']);
    Route::match(['GET', 'POST'], '/barangay/{prov_id}/{prov_name}/{mun_id}/{mun_name}', [SuperadminManageController::class, 'viewBarangay']);
    Route::post('/barangay-store', [SuperadminManageController::class, 'storeBarangay']);
    Route::post('/barangay-delete/{id}', [SuperadminManageController::class, 'deleteBarangay']);
    Route::match(['GET', 'POST'], '/diagnosis', [SuperadminDiagnosisController::class, 'indexDiagnosis']);
    Route::get('/diagnosis/{id}/maincat', [SuperadminDiagnosisController::class, 'getSubCategory']);
    Route::post('/superadmin-diagnosis-store', [SuperadminDiagnosisController::class, 'storeDiagnosis']);
    Route::post('/diagnosis-delete/{id}', [SuperadminDiagnosisController::class, 'deleteDiagnosis']);
    Route::match(['GET', 'POST'], '/diagnosis-main-category', [SuperadminDiagnosisController::class, 'indexDiagMainCat']);
    Route::post('/main-cat-store', [SuperadminDiagnosisController::class, 'storeMainCat']);
    Route::post('/main-cat-delete/{id}', [SuperadminDiagnosisController::class, 'deleteMainCat']);
    Route::match(['GET', 'POST'], '/diagnosis-sub-category', [SuperadminDiagnosisController::class, 'indexDiagSubCat']);
    Route::post('/sub-cat-store', [SuperadminDiagnosisController::class, 'storeSubCat']);
    Route::post('/sub-cat-delete/{id}', [SuperadminDiagnosisController::class, 'deleteSubCat']);
    Route::get('/doctor-option/{id}', [SuperadminManageController::class, 'getDoctors']);
    Route::get('/audit-trail', [SuperadminManageController::class, 'indexAudit']);
    Route::get('/doctor-category', [SuperadminManageController::class, 'indexTeleCat']);
    Route::post('/doctor-category-store', [SuperadminManageController::class, 'storeDoccat']);
    Route::post('/doctor-category-delete/{id}', [SuperadminManageController::class, 'deleteDoccat']);
    Route::post('/zoom-credential', [SuperadminManageController::class, 'zoomCredit']);

    // Admin statistics dashboard (superadmin only, checked in the controller)
    Route::get('dashboard/stats', [DashboardController::class, 'stats']);

    // Physician availability and scheduling
    Route::get('schedule', [ScheduleController::class, 'show']);
    Route::put('schedule/availability', [ScheduleController::class, 'saveAvailability']);
    Route::post('schedule/days-off', [ScheduleController::class, 'addDayOff']);
    Route::delete('schedule/days-off/{id}', [ScheduleController::class, 'removeDayOff'])->whereNumber('id');
    Route::get('schedule/slots', [ScheduleController::class, 'slots']);
    Route::get('schedule/physicians', [ScheduleController::class, 'availablePhysicians']);
    Route::get('schedule/physicians/{id}', [ScheduleController::class, 'physicianSchedule'])->whereNumber('id');

    // Notifications: Firebase device tokens and the bell's history
    Route::post('notifications/token', [UserNotificationController::class, 'registerToken']);
    Route::delete('notifications/token', [UserNotificationController::class, 'unregisterToken']);
    Route::get('notifications', [UserNotificationController::class, 'index']);
    Route::post('notifications/read', [UserNotificationController::class, 'markRead']);
    Route::post('notifications/read-all', [UserNotificationController::class, 'markAllRead']);
    Route::delete('notifications/{id}', [UserNotificationController::class, 'destroy'])->whereNumber('id');

    // App feedback: everyone sends and sees their own; superadmin/admin review all
    Route::get('feedback', [FeedbackController::class, 'index']);
    Route::get('feedback/summary', [FeedbackController::class, 'summary']);
    Route::post('feedback', [FeedbackController::class, 'store'])->middleware('throttle:10,1');
    Route::patch('feedback/{id}', [FeedbackController::class, 'update'])->whereNumber('id');
    Route::delete('feedback/{id}', [FeedbackController::class, 'destroy'])->whereNumber('id');

    // Admin Module
    Route::get('admin/support', [AdminHomeController::class, 'index']);
    Route::get('/admin-facility', [AdminManageController::class, 'AdminFacility']);
    Route::post('/update-facility', [AdminManageController::class, 'updateFacility']);
    Route::match(['GET', 'POST'], '/admin-patient', [AdminManageController::class, 'patientList']);
    Route::get('/admin-patient-meeting-info', [AdminManageController::class, 'meetingInfo']);
    Route::get('/admin-join-meeting', [AdminTeleController::class, 'joinMeeting']);
    Route::get('/admin-doctors', [AdminManageController::class, 'indexDoctors']);

    // Doctor Module
    Route::get('doctor', [DoctorHomeController::class, 'index']);
    Route::get('home/chart', [DoctorHomeController::class, 'chart']);
    Route::match(['GET', 'POST'], 'doctor/patient/list', [DoctorPatientController::class, 'patientList']);
    Route::match(['GET', 'POST'], 'doctor/patient/update', [DoctorPatientController::class, 'patientUpdate']);
    Route::get('location/barangay/{muncity_id}', [DoctorPatientController::class, 'getBaranggays']);
    Route::match(['GET', 'POST'], '/patient-store', [DoctorPatientController::class, 'storePatient']);
    Route::post('/patient-delete/{id}', [DoctorPatientController::class, 'deletePatient']);
    Route::get('/patient-information/{id}', [DoctorPatientController::class, 'patientInformation']);
    Route::post('/webex-token', [DoctorTeleConsultController::class, 'storeToken']);
    Route::post('/patient-accept/{id}', [DoctorPatientController::class, 'acceptPatient']);
    Route::post('/patient-consult-info/{id}', [DoctorPatientController::class, 'patientConsultInfo']);
    Route::get('/tele-details', [DoctorPatientController::class, 'teleDetails']);
    Route::match(['GET', 'POST'], 'doctor/prescription', [DoctorManageController::class, 'prescription']);
    Route::post('/prescription-store', [DoctorManageController::class, 'prescriptionStore']);
    Route::post('/prescription-delete/{id}', [DoctorManageController::class, 'prescriptionDelete']);
    Route::match(['GET', 'POST'], 'doctor/order', [DoctorManageController::class, 'doctorOrder']);
    Route::post('/docorder-store', [DoctorManageController::class, 'doctorOrderStore']);
    Route::post('/docorder-delete/{id}', [DoctorManageController::class, 'docorderDelete']);
    Route::post('/medical-history-store', [DoctorPatientController::class, 'medHisStore']);
    Route::get('/medical-history-info', [DoctorPatientController::class, 'medHisData']);

    // Medical history for the patient profile. The two routes above are dead —
    // their controller imports AppMedicalHistory / AppDiagnosis, which no
    // longer exist, and they return Session flash rather than JSON.
    // The ICD-10 lookups are reference data, also used by the consultation form
    // (form4), so they stay open to every signed-in user.
    Route::get('/diagnosis-search', [PatientMedicalHistoryController::class, 'searchDiagnosis']);
    Route::get('/diagnosis-main-categories', [PatientMedicalHistoryController::class, 'mainCategories']);
    Route::get('/diagnosis-sub-categories-by-main', [PatientMedicalHistoryController::class, 'subCategories']);

    // The patient's medical history, problem list and snapshots: doctors only.
    Route::middleware('doctor')->group(function () {
        Route::get('/medical-history/{patient_id}', [PatientMedicalHistoryController::class, 'show']);
        Route::post('/medical-history', [PatientMedicalHistoryController::class, 'store']);

        // Problem list: the conditions a patient carries, one row each.
        Route::get('/patient-problems/{patient_id}', [PatientMedicalHistoryController::class, 'problems']);
        Route::post('/patient-problems', [PatientMedicalHistoryController::class, 'storeProblem']);
        Route::delete('/patient-problems/{id}', [PatientMedicalHistoryController::class, 'destroyProblem']);

        // Point-in-time history. Pass meeting_id to see the state at a consultation.
        Route::get('/medical-history-snapshots/{patient_id}', [PatientMedicalHistoryController::class, 'snapshots']);
        Route::get('/medical-history-snapshot/{id}', [PatientMedicalHistoryController::class, 'showSnapshot']);
    });
    Route::get('/get-patient-eref', [DoctorPatientController::class, 'getPatientEref']);
    Route::post('/doc-cat-complete-profile', [DoctorManageController::class, 'doccatcomplete']);

    // Patient Module
    Route::get('patient', [PatientHomeController::class, 'index']);
    Route::get('/patient/clinical/{id}', [PatientPatientController::class, 'clinical']);
    Route::post('/clinical-store', [PatientPatientController::class, 'clinicalStore']);
    Route::get('/patient/covid/{id}', [PatientPatientController::class, 'covid']);
    Route::post('/covid-store', [PatientPatientController::class, 'covidStore']);
    Route::post('/assess-store', [PatientPatientController::class, 'assessStore']);
    Route::get('/patient/diagnosis/{id}', [PatientPatientController::class, 'diagnosis']);
    Route::post('/diagnosis-store', [PatientPatientController::class, 'diagnosisStore']);
    Route::get('/patient/plan/{id}', [PatientPatientController::class, 'plan']);
    Route::post('/plan-store', [PatientPatientController::class, 'planStore']);
    Route::post('/demographic-store', [PatientPatientController::class, 'demographicStore']);
    Route::post('/physical-exam-store', [PatientPatientController::class, 'phyExamStore']);
    Route::get('/clinical-info', [PatientPatientController::class, 'clinicalInfo']);
    //patient v2
    Route::get('/patients', [PatientV2Controller::class, 'index']);
    Route::post('/patients/store-or-update', [PatientV2Controller::class, 'storeOrUpdate']);
    Route::get('/patients/{id}', [PatientV2Controller::class, 'show']);

    // JM superadmin Drugs/Meds
    Route::get('drugsmeds/', [DrugsMedsCtrl::class, 'index']);
    Route::post('drugsmeds/', [DrugsMedsCtrl::class, 'index']);
    Route::post('drugmeds/drugsmeds_body', [DrugsMedsCtrl::class, 'drugsmedsBody']);
    Route::post('drugsmeds/drugsmeds/delete', [DrugsMedsCtrl::class, 'drugsmedsDelete']);
    Route::post('drugsmeds/drugsmeds/add', [DrugsMedsCtrl::class, 'drugsmedsOptions']);
    Route::get('drugsmeds/unitofmes', [DrugsMedsCtrl::class, 'unitofmesIndex']);
    Route::post('drugsmeds/unitofmes', [DrugsMedsCtrl::class, 'unitofmesIndex']);
    Route::post('drugmeds/unitofmes_body', [DrugsMedsCtrl::class, 'unitofmesBody']);
    Route::post('drugsmeds/unitofmes/add', [DrugsMedsCtrl::class, 'unitofmesOptions']);
    Route::post('drugmeds/unitofmes/delete', [DrugsMedsCtrl::class, 'unitofmesDelete']);
    Route::get('drugsmeds/subcategory', [DrugsMedsCtrl::class, 'subcatIndex']);
    Route::post('drugsmeds/subcategory', [DrugsMedsCtrl::class, 'subcatIndex']);
    Route::post('drugmeds/subcat_body', [DrugsMedsCtrl::class, 'subcatBody']);
    Route::post('drugsmeds/subcat/add', [DrugsMedsCtrl::class, 'subcatOptions']);
    Route::post('drugsmeds/subcat/delete', [DrugsMedsCtrl::class, 'subcatDelete']);

    // Document type
    Route::get('document/type', [DocumentCtrl::class, 'index']);
    Route::post('document/type', [DocumentCtrl::class, 'index']);
    Route::post('superadmin/doc_type/body', [DocumentCtrl::class, 'doctypeBody']);
    Route::post('superadmin/doc_type/add', [DocumentCtrl::class, 'doctypeOptions']);
    Route::post('superadmin/doc_type/delete', [DocumentCtrl::class, 'doctypeDelete']);

    // Lab Request
    Route::get('superadmin/lab_request', [LabRequestCtrl::class, 'index']);
    Route::post('superadmin/lab_request', [LabRequestCtrl::class, 'index']);
    Route::post('superadmin/lab_request/body', [LabRequestCtrl::class, 'labrequestBody']);
    Route::post('superadmin/lab_request/add', [LabRequestCtrl::class, 'labrequestOptions']);
    Route::post('superadmin/lab_request/delete', [LabRequestCtrl::class, 'labrequestDelete']);

    // Audit Trail
    Route::get('superadim/audit-trail', [AuditTrailCtrl::class, 'index']);
    Route::post('superadim/audit-trail', [AuditTrailCtrl::class, 'index']);

    // Issue and Concern
    Route::match(['get', 'post'], 'doctor/issuesconcern', [IssueConcernCtrl::class, 'index']);
    Route::get('issue/concern/{meet_id}/{issue_from}', [IssueConcernCtrl::class, 'IssueAndConcern']);
    Route::post('issue/concern/submit', [IssueConcernCtrl::class, 'issueSubmit']);

    // Teleconsult
    Route::get('/start-zoom-meeting', [DoctorTeleConsultController::class, 'zoomMeeting']);
    Route::get('/getToken', [TeleController::class, 'zoomToken']);
    Route::match(['GET', 'POST'], '/teleconsultation', [TeleController::class, 'index']);
    Route::match(['GET', 'POST'], '/sched-pending', [TeleController::class, 'schedTeleStore']);
    Route::get('/join-meeting/{id}', [TeleController::class, 'indexCall']);
    Route::get('/start-meeting/{id}', [TeleController::class, 'indexCall']);
    Route::get('/validate-datetime', [TeleController::class, 'validateDateTime']);
    Route::get('/admin-meeting-info', [TeleController::class, 'adminMeetingInfo']);
    Route::get('/meeting-info', [TeleController::class, 'meetingInfo']);
    Route::get('/meeting-infoV2', [TeleController::class, 'meetingInfoV2']);
    Route::get('/get-pending-meeting/{id}', [TeleController::class, 'getPendingMeeting']);
    Route::post('/accept-decline-meeting/{id}', [TeleController::class, 'acceptDeclineMeeting']);
    Route::get('/doctor-order-info', [TeleController::class, 'getDocOrder']);
    Route::post('/lab-request-doctor-order', [TeleController::class, 'labreqStore']);
    Route::get('/refresh-token', [TeleController::class, 'refreshToken']);
    Route::get('/thank-you-page', [TeleController::class, 'thankYouPage']);
    Route::get('/calendar-meetings', [TeleController::class, 'calendarMeetings']);
    Route::get('/my-calendar-meetings', [TeleController::class, 'mycalendarMeetings']);
    Route::get('/get-doctors-facility', [TeleController::class, 'getDoctorsFacility']);
    Route::get('/teleconsultation/details/{id}', [TeleController::class, 'teleconsultDetails']);
    Route::post('/accept-notif-meeting', [TeleController::class, 'acceptNotifMeeting']);
    Route::post('/create-meeting', [TeleController::class, 'createMeeting']);
    Route::get('/get-prescription-details', [TeleController::class, 'getPrescription']);
    Route::post('/decline-tele/{id}', [TeleController::class, 'declineTele']);
    //new controller routes for forms
    Route::get('/get-demoprofile/{meeting_id}', [TeleController::class, 'getDP']); // fetch DP
    Route::post('/save-demoprofile', [TeleController::class, 'storeDP']); //save dp
    Route::get('/get-clinicalhistory/{meeting_id}', [TeleController::class, 'getCH']); // fetch ch
    Route::post('/save-clinicalhistory', [TeleController::class, 'storeCH']); //save ch
    Route::get('/get-physicalexam/{meeting_id}', [TeleController::class, 'getPE']); // fetch pe
    Route::post('/save-physicalexam', [TeleController::class, 'storePE']); //save pe
    Route::get('/tele/facilities', [TeleController::class, 'getFacilities']); //fetch facility list
    Route::get('/get-covidscreening/{meeting_id}', [TeleController::class, 'getCV']); // fetch cv
    Route::post('/save-covidscreening', [TeleController::class, 'storeCV']); //save cv
    Route::get('/tele/countries', [TeleController::class, 'getCountries']); //fetch country list
    Route::get('/tele/regions', [TeleController::class, 'getRegions']); //fetch region list
    Route::get('/tele/provinces', [TeleController::class, 'getProvinces']);
    Route::get('/tele/cities', [TeleController::class, 'getMunicipalCities']);
    Route::get('/tele/barangays', [TeleController::class, 'getBarangays']);
    Route::get('/get-covidassessment/{meeting_id}', [TeleController::class, 'getCA']); // fetch ca
    Route::post('/save-covidassessment', [TeleController::class, 'storeCA']); //save ca
    Route::get('/get-diagnosisassessment/{meeting_id}', [TeleController::class, 'getDA']); // fetch da
    Route::post('/save-diagnosisassessment', [TeleController::class, 'storeDA']); //save da
    Route::get('/get-planofmanagement/{meeting_id}', [TeleController::class, 'getPM']); // fetch pm
    Route::post('/save-planofmanagement', [TeleController::class, 'storePM']); //save pm
    Route::get('/get-prescriptions', [TeleController::class, 'prescriptionList']); //presctiption list

    //NEW
    Route::get('/enter-consult', [TeleController::class, 'enterConsult']);
    Route::get('/start-consult', [TeleController::class, 'startConsult']);
    // "Can't start" (physician) / Cancel (requester), before the consult starts
    Route::post('/teleconsultation/{id}/cancel', [TeleController::class, 'cancelConsult'])->whereNumber('id');
    // Started: the physician leaves for now / to another day, or closes it as nobody joined
    Route::post('/teleconsultation/{id}/leave', [TeleController::class, 'leaveConsult'])->whereNumber('id');
    Route::post('/teleconsultation/{id}/no-show', [TeleController::class, 'noShowConsult'])->whereNumber('id');
    // The requester withdraws a Pending request they sent
    Route::post('/requests/{id}/withdraw', [TeleController::class, 'withdrawRequest'])->whereNumber('id');
    Route::post('/stop-consult', [TeleController::class, 'stopConsult']);

});
