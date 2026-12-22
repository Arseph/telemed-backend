<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Live "check now" signal through the socket.io server (signaling-server), for
    // browsers without push. Both sides must share the same secret; empty = off.
    'realtime' => [
        'url' => env('REALTIME_URL', 'http://127.0.0.1:3000'),
        'secret' => env('REALTIME_SECRET'),
    ],

    // TURN relay for video calls (CallAccessService). Set TURN_SECRET when coturn uses
    // use-auth-secret, else TURN_USERNAME and TURN_CREDENTIAL.
    'turn' => [
        'url' => env('TURN_URL'),
        'secret' => env('TURN_SECRET'),
        'username' => env('TURN_USERNAME'),
        'credential' => env('TURN_CREDENTIAL'),
    ],

    // Firebase Cloud Messaging (push notifications). The service account is a
    // secret: it lives in .env only. The private key keeps its "\n" escapes there.
    'fcm' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'client_email' => env('FIREBASE_CLIENT_EMAIL'),
        'private_key' => env('FIREBASE_PRIVATE_KEY'),

        // Optional fallback: path to the service account JSON file, absolute or
        // relative to the project root (used only when the values above are empty)
        'credentials' => (function () {
            $path = env('FIREBASE_CREDENTIALS');
            if (!$path) {
                return null;
            }

            return preg_match('#^([a-zA-Z]:)?[\\/]#', $path) ? $path : base_path($path);
        })(),
    ],

];
