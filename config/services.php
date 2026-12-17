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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'stripe' => [
        'key' => env('STRIPE_PUBLIC_KEY'),
        'secret' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'geoapify' => [
        'api_key' => env('GEOAPIFY_API_KEY'),
    ],

    'google' => [
        'maps_api_key' => env('GOOGLE_API_KEY'),
    ],

    'google_play' => [
        'package_name' => env('GOOGLE_PLAY_PACKAGE_NAME'),
        'credentials' => (function () {
            $path = env(
                'GOOGLE_PLAY_CREDENTIALS',
                storage_path('app/google-service-account.json')
            );

            if (is_string($path) && !str_starts_with($path, DIRECTORY_SEPARATOR)) {
                return base_path($path);
            }

            return $path;
        })(),

        'pubsub_audience' => env('GOOGLE_PUBSUB_AUDIENCE'),

        'pubsub_service_account_email' => env(
            'GOOGLE_PUBSUB_SERVICE_ACCOUNT_EMAIL'
        ),
    ],

    'apple_storekit' => [
        'bundle_id'    => env('APPLE_STOREKIT_BUNDLE_ID'),
        'key_id'       => env('APPLE_STOREKIT_KEY_ID'),
        'issuer_id'    => env('APPLE_STOREKIT_ISSUER_ID'),
        'private_key'  => env('APPLE_STOREKIT_PRIVATE_KEY_PATH', storage_path('app/apple-iap-key.p8')),
        'environment'  => env('APPLE_STOREKIT_ENV', 'sandbox'), // 'sandbox' or 'production'
    ],

    'eventfrog' => [
        'base_url' => env('EVENTFROG_BASE_URL', 'https://api.eventfrog.net'),
        'api_key'  => env('EVENTFROG_API_KEY'),
        'country'  => env('EVENTFROG_DEFAULT_COUNTRY', 'CH'),
        'per_page' => (int) env('EVENTFROG_PER_PAGE', 200),
    ],

    'firebase' => [
        'project_id'  => env('FIREBASE_PROJECT_ID', 'joinpm-dev'),
        'credentials' => (function () {
            $path = env(
                'FIREBASE_CREDENTIALS',
                storage_path('app/joinpm-dev-firebase-adminsdk.json')
            );

            if (is_string($path) && !str_starts_with($path, DIRECTORY_SEPARATOR)) {
                return base_path($path);
            }

            return $path;
        })(),
    ],

    'spotify' => [
        'client_id'     => env('SPOTIFY_CLIENT_ID'),
        'client_secret' => env('SPOTIFY_CLIENT_SECRET'),
        'redirect_uri'  => env('SPOTIFY_REDIRECT_URI', 'https://swastechinfo.in/api/profile/music/spotify/callback'),
    ],

    'youtube' => [
        'client_id'     => env('YOUTUBE_CLIENT_ID'),
        'client_secret' => env('YOUTUBE_CLIENT_SECRET'),
        'redirect_uri'  => env('YOUTUBE_REDIRECT_URI', 'https://swastechinfo.in/api/profile/music/youtube/callback'),
    ],

];
