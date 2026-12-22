<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a teleconsult ended, and what happened inside the call:
 *   outcome              completed | no_show | interrupted | missed | cancelled | auto_closed
 *                        (null on rows from before this column)
 *   joined_at            the requester entered the call (start-consult after it started)
 *   waiting_notified_at  the requester was told the physician is waiting for them
 *   paused_at            the physician left the call for now, meaning to come back today
 *   pause_reason         why, shown to the requester
 *   resumed_at           the physician came back; "in a call" and "never ended" count from here
 *
 * Calls in progress when this runs are marked joined, so none of them is closed
 * as a no-show just because joining was not tracked yet.
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_22_120000_add_call_outcomes_to_teleconsults.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->string('outcome', 20)->nullable()->after('auto_closed_at');
            $table->timestamp('joined_at')->nullable()->after('outcome');
            $table->timestamp('waiting_notified_at')->nullable()->after('joined_at');
            $table->timestamp('paused_at')->nullable()->after('waiting_notified_at');
            $table->string('pause_reason', 255)->nullable()->after('paused_at');
            $table->timestamp('resumed_at')->nullable()->after('pause_reason');
        });

        DB::table('teleconsults')->whereNotNull('start_time')->whereNull('joined_at')
            ->update(['joined_at' => DB::raw('start_time')]);
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropColumn(['outcome', 'joined_at', 'waiting_notified_at', 'paused_at', 'pause_reason', 'resumed_at']);
        });
    }
};
