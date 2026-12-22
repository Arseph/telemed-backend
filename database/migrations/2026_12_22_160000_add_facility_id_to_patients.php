<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * The facility a patient belongs to, which decides who sees and edits them
 * (PatientV2::editableBy). It used to be worked out from tbl_master_patient.userid, but
 * that was overwritten by whoever saved the patient last, and says nothing once that
 * account is deleted. userid is left as it is.
 *
 * Existing patients are filled in by patients:fill-facility. Run that command once more
 * after the new code is live: the old code adds patients without a facility.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_master_patient', function (Blueprint $table) {
            $table->integer('facility_id')->nullable()->after('userid');
            $table->index('facility_id', 'tbl_master_patient_facility_index');
        });

        Artisan::call('patients:fill-facility');
        echo Artisan::output();
    }

    public function down(): void
    {
        Schema::table('tbl_master_patient', function (Blueprint $table) {
            $table->dropIndex('tbl_master_patient_facility_index');
            $table->dropColumn('facility_id');
        });
    }
};
