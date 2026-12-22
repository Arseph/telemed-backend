<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Patient Access
    |--------------------------------------------------------------------------
    |
    | Which patients a signed-in user can list and open (PatientV2::visibleTo). It
    | covers their medical history and consultation forms too, which only doctors (and
    | a consultation's own two participants, for its forms) can read:
    |
    | facility  patients added by their own facility, patients in an accepted or
    |           finished consultation of theirs or in a request still waiting for an
    |           answer, and patients whose encoder's account no longer exists
    | all       every patient
    |
    | Either way, only the facility that added a patient can change their details, and
    | only doctors of that facility or of the consultation can change their history.
    | Superadmin and admin accounts are not limited by facility.
    |
    */

    'patient_access' => env('PATIENT_ACCESS', 'facility'),

];
