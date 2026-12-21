<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accepted teleconsults that never happen.
 *
 * - late_notified_at: the "not started yet" nudge went out (once per consult).
 * - cancelled_at / cancelled_by / cancel_reason: cancelled before it started,
 *   by a participant ("Can't start" / Cancel) or by the system when it was not
 *   started within TeleconsultOutcomeService::MISSED_HOURS (cancelled_by null).
 *   Cancelled consults are hidden from slot checks, reminders, calendars and
 *   start/join by Teleconsult's global scope 'notCancelled'.
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_21_120000_add_cancellation_to_teleconsults.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->timestamp('late_notified_at')->nullable()->after('reminded_at');
            $table->timestamp('cancelled_at')->nullable()->after('late_notified_at');
            $table->unsignedBigInteger('cancelled_by')->nullable()->after('cancelled_at');
            $table->string('cancel_reason', 255)->nullable()->after('cancelled_by');
        });
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropColumn(['late_notified_at', 'cancelled_at', 'cancelled_by', 'cancel_reason']);
        });
    }
};
