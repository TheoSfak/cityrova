<?php

declare(strict_types=1);

return [
    'jwt_secret' => (string) env('JWT_SECRET', ''),
    'jwt_issuer' => (string) env('JWT_ISSUER', 'cityrova'),
    'access_ttl' => (int) env('JWT_ACCESS_TTL', 900),              // 15 minutes
    'refresh_ttl' => (int) env('REFRESH_TOKEN_TTL', 60 * 60 * 24 * 60), // 60 days
    'min_age' => 18,
    'password_min' => 10,
    'email_verification_ttl' => 60 * 60 * 48,
    'password_reset_ttl' => 60 * 60,
    'deletion_confirm_ttl' => 60 * 60 * 24,
    'deletion_grace_days' => (int) env('ACCOUNT_DELETION_GRACE_DAYS', 14),
    'admin_idle_timeout' => 60 * 60 * 2,

    // Google Sign-In: accepted OAuth client IDs (web client id used by the Android app), comma-separated
    'google_client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_CLIENT_IDS', ''))))),
    'google_jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs',

    // Legal document versions recorded in privacy_consents
    'terms_version' => '2026-12-12',
    'privacy_version' => '2026-12-06',
];
