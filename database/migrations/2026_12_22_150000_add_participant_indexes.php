<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Home, the calendar, slot checks and the every-minute follow-ups look consults up by
 * physician or requester, and the patient list by patient. Without these every lookup
 * reads the whole table. Adds indexes only; no data changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->index(['doctor_id', 'date_meeting'], 'teleconsults_doctor_date_index');
            $table->index(['user_id', 'date_meeting'], 'teleconsults_user_date_index');
            $table->index('patient_id', 'teleconsults_patient_index');
        });
        Schema::table('pending_meetings', function (Blueprint $table) {
            $table->index('user_id', 'pending_meetings_user_index');
            $table->index('patient_id', 'pending_meetings_patient_index');
        });
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropIndex('teleconsults_doctor_date_index');
            $table->dropIndex('teleconsults_user_date_index');
            $table->dropIndex('teleconsults_patient_index');
        });
        Schema::table('pending_meetings', function (Blueprint $table) {
            $table->dropIndex('pending_meetings_user_index');
            $table->dropIndex('pending_meetings_patient_index');
        });
    }
};
