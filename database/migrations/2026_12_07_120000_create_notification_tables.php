<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firebase notifications (replacing Pusher).
 *
 * - device_tokens: FCM registration tokens per user and device (web browser or
 *   Android app). A user gets a push on every device they signed in on.
 * - user_notifications: the notification history behind the bell, so it is the
 *   same on every device, with read/unread.
 * - teleconsults.reminded_at: when the "starting soon" reminder went out, so it
 *   is sent once.
 *
 * Run on its own (the shared database has unrelated pending migrations):
 *   php artisan migrate --path=database/migrations/2026_12_07_120000_create_notification_tables.php
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->index();
            $table->string('token', 512);
            $table->string('token_hash', 64)->unique(); // sha256 of token, for a short unique key
            $table->string('platform', 20)->default('web'); // web | android
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('type', 50);      // request, accepted, declined, reconfirm, started, finished, reminder
            $table->string('title', 255);
            $table->string('body', 500)->nullable();
            $table->string('link', 255)->nullable(); // in-app path to open on click, e.g. /homes?tab=pending
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'read_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('teleconsults', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable()->after('on_hold');
        });
    }

    public function down(): void
    {
        Schema::table('teleconsults', function (Blueprint $table) {
            $table->dropColumn('reminded_at');
        });
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('device_tokens');
    }
};
