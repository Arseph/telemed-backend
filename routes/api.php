<?php

use App\Http\Controllers\Patient\MedicalHistoryController as PatientMedicalHistoryController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PwResetCtrl;
use App\Http\Controllers\Patient\PatientV2Controller;
use App\Http\Controllers\Manage\UserController;
use App\Http\Controllers\ProfileCtrl;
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

    // Medical history for the patient profile. The ICD-10 lookups are reference data, also used by the consultation form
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

    // Patients: limited to those the user may see (PATIENT_ACCESS)
    Route::get('/patients', [PatientV2Controller::class, 'index']);
    Route::post('/patients/store-or-update', [PatientV2Controller::class, 'storeOrUpdate']);
    Route::get('/patients/{id}', [PatientV2Controller::class, 'show']);
    Route::get('/patients/{id}/consultations', [PatientV2Controller::class, 'consultations'])->whereNumber('id');

    // Teleconsult
    Route::match(['GET', 'POST'], '/teleconsultation', [TeleController::class, 'index']);
    Route::match(['GET', 'POST'], '/sched-pending', [TeleController::class, 'schedTeleStore']);
    Route::get('/meeting-infoV2', [TeleController::class, 'meetingInfoV2']);
    Route::post('/accept-decline-meeting/{id}', [TeleController::class, 'acceptDeclineMeeting']);
    Route::get('/my-calendar-meetings', [TeleController::class, 'mycalendarMeetings']);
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
    // Signed pass into the video call, and its relay settings
    Route::get('/teleconsultation/{id}/call-access', [TeleController::class, 'callAccess'])->whereNumber('id');
    // "Can't start" (physician) / Cancel (requester), before the consult starts
    Route::post('/teleconsultation/{id}/cancel', [TeleController::class, 'cancelConsult'])->whereNumber('id');
    // Started: the physician leaves for now / to another day, or closes it as nobody joined
    Route::post('/teleconsultation/{id}/leave', [TeleController::class, 'leaveConsult'])->whereNumber('id');
    Route::post('/teleconsultation/{id}/no-show', [TeleController::class, 'noShowConsult'])->whereNumber('id');
    // The requester withdraws a Pending request they sent
    Route::post('/requests/{id}/withdraw', [TeleController::class, 'withdrawRequest'])->whereNumber('id');
    Route::post('/stop-consult', [TeleController::class, 'stopConsult']);

});
