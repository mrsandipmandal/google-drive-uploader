<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Google Drive Credentials Path
    |--------------------------------------------------------------------------
    |
    | Path to your OAuth2 credentials.json or Service Account JSON key file.
    |
    */
    'credentials_path' => env('GOOGLE_DRIVE_CREDENTIALS_PATH', storage_path('app/google-drive/credentials.json')),

    /*
    |--------------------------------------------------------------------------
    | Google Drive Token Path
    |--------------------------------------------------------------------------
    |
    | Path to store the OAuth2 token.json file (not required for Service Accounts).
    |
    */
    'token_path' => env('GOOGLE_DRIVE_TOKEN_PATH', storage_path('app/google-drive/token.json')),

    /*
    |--------------------------------------------------------------------------
    | Signed URL Secret
    |--------------------------------------------------------------------------
    |
    | Secret key used for HMAC/AES-256-GCM signed URL generation and verification.
    |
    */
    'signing_secret' => env('GDRIVE_SIGNING_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Metadata Cache TTL
    |--------------------------------------------------------------------------
    |
    | In-memory metadata cache lifetime in seconds (set to 0 to disable).
    |
    */
    'metadata_cache_ttl' => (int) env('GOOGLE_DRIVE_METADATA_CACHE_TTL', 300),
];
