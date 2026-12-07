<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Physician availability and scheduling.
 *
 * - physician_availabilities: a physician's recurring weekly hours, split into
 *   slots of slot_minutes (e.g. Monday 08:00-12:00 in 30-minute slots).
 * - physician_days_off: whole dates a physician is not available (leave, holidays).
 * - pending_meetings.sched_*: the slot the requester picked. A Pending request
 *   holds its slot until it is accepted or declined.
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_01_090000_create_physician_schedule_tables.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('physician_availabilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            // 0 = Sunday ... 6 = Saturday (Carbon dayOfWeek)
            $table->unsignedTinyInteger('day_of_week');
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('slot_minutes')->default(30);
            $table->timestamps();

            $table->index(['user_id', 'day_of_week']);
        });

        Schema::create('physician_days_off', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->date('date');
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'date']);
        });

        Schema::table('pending_meetings', function (Blueprint $table) {
            $table->date('sched_date')->nullable()->after('title');
            $table->time('sched_from')->nullable()->after('sched_date');
            $table->time('sched_to')->nullable()->after('sched_from');

            $table->index(['doctor_id', 'sched_date'], 'idx_pending_meetings_doctor_sched');
        });
    }

    public function down(): void
    {
        Schema::table('pending_meetings', function (Blueprint $table) {
            $table->dropIndex('idx_pending_meetings_doctor_sched');
            $table->dropColumn(['sched_date', 'sched_from', 'sched_to']);
        });

        Schema::dropIfExists('physician_days_off');
        Schema::dropIfExists('physician_availabilities');
    }
};
