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

    // Firebase Cloud Messaging (push notifications). The service account file is a
    // secret: keep it out of git (storage/app is ignored).
    'fcm' => [
        // Path to the service account JSON, absolute or relative to the project root
        'credentials' => (function () {
            $path = env('FIREBASE_CREDENTIALS', 'storage/app/firebase/service-account.json');

            return preg_match('#^([a-zA-Z]:)?[\\/]#', $path) ? $path : base_path($path);
        })(),
    ],

];
