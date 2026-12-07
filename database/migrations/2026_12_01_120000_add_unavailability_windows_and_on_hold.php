<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emergencies / unavailability.
 *
 * - physician_days_off.start_time / end_time: null = the whole day, otherwise only
 *   that time range. A date can now have several ranges, so the unique key goes.
 * - teleconsults.on_hold: an accepted teleconsult inside an unavailability window
 *   goes back to the physician's Pending queue to be re-confirmed or rejected.
 *   On-hold teleconsults are hidden everywhere (Teleconsult global scope) and
 *   come back, same row, when the physician accepts again.
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_01_120000_add_unavailability_windows_and_on_hold.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('physician_days_off', function (Blueprint $table) {
            $table->time('start_time')->nullable()->after('date');
            $table->time('end_time')->nullable()->after('start_time');
            $table->index(['user_id', 'date'], 'idx_physician_days_off_user_date');
        });

        Schema::table('physician_days_off', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'date']);
        });

        Schema::table('teleconsults', function (Blueprint $table) {
            $table->boolean('on_hold')->default(false)->after('is_finished');
        });
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropColumn('on_hold');
        });

        // The old one-row-per-date unique key is not restored: by now a date can
        // hold several time ranges, and re-adding it would fail on those rows.
        Schema::table('physician_days_off', function (Blueprint $table) {
            $table->dropColumn(['start_time', 'end_time']);
        });
    }
};
