<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Jellyfin Server Connection Configuration
    |--------------------------------------------------------------------------
    */
    'url' => rtrim(env('JELLYFIN_SERVER_URL', 'http://localhost:8096'), '/'),
    'public_url' => rtrim(env('JELLYFIN_PUBLIC_URL') ?: env('JELLYFIN_SERVER_URL', 'http://localhost:8096'), '/'),
    'api_key' => env('JELLYFIN_API_KEY', ''),
    'user_id' => env('JELLYFIN_USER_ID', ''),

    /*
    |--------------------------------------------------------------------------
    | MediaBrowser Authorization Header Metadata
    |--------------------------------------------------------------------------
    */
    'client_name' => env('JELLYFIN_CLIENT_NAME', 'VideoTV'),
    'device_name' => env('JELLYFIN_DEVICE_NAME', 'Web'),
    'device_id' => env('JELLYFIN_DEVICE_ID', 'videotv-web-client-01'),
    'version' => env('JELLYFIN_VERSION', '1.0.0'),

    /*
    |--------------------------------------------------------------------------
    | HTTP Client Settings
    |--------------------------------------------------------------------------
    */
    'timeout' => (int) env('JELLYFIN_TIMEOUT', 15),
    'retries' => (int) env('JELLYFIN_RETRIES', 3),
    'retry_sleep' => (int) env('JELLYFIN_RETRY_SLEEP', 200), // ms

    /*
    |--------------------------------------------------------------------------
    | Streaming & Quality Settings (4K / HD / Legacy Compatibility)
    |--------------------------------------------------------------------------
    */
    'max_streaming_bitrate' => (int) env('JELLYFIN_MAX_STREAMING_BITRATE', 80000000),
    'default_hls_bitrate' => (int) env('JELLYFIN_DEFAULT_HLS_BITRATE', 20000000),
    'compat_hls_bitrate' => (int) env('JELLYFIN_COMPAT_HLS_BITRATE', 12000000),
];
