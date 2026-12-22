<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * teleconsults.auto_closed_at: a call that was started but never ended (browser
 * closed without End) was finished by the system (TeleconsultOutcomeService::
 * closeAbandoned). finish_time stays null there: the real end time is unknown.
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_21_140000_add_auto_closed_at_to_teleconsults.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->timestamp('auto_closed_at')->nullable()->after('cancel_reason');
        });
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropColumn('auto_closed_at');
        });
    }
};
