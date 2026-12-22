<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * teleconsults.busy_notified_at: the requester was told the physician is in
 * another consultation (sent once; the physician's own "not started" nudge,
 * late_notified_at, waits until that call ends).
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_21_130000_add_busy_notified_at_to_teleconsults.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->timestamp('busy_notified_at')->nullable()->after('late_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropColumn('busy_notified_at');
        });
    }
};
