<?php

declare(strict_types=1);

return [
    'name' => 'CITYROVA',
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    // Absolute public URL including any base path, e.g. http://localhost/cityrova or https://cityrova.gr
    'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/'),
    // Path prefix when not served from the domain root (XAMPP: /cityrova). Empty in production.
    'base_path' => rtrim((string) env('APP_BASE_PATH', ''), '/'),
    'secure_cookies' => (bool) env('SECURE_COOKIES', false),
    'trusted_proxies' => (string) env('TRUSTED_PROXIES', ''),
    'locale' => 'el',
    'fallback_locale' => 'el',
    'locales' => ['el', 'en'],

    // Android / Google Play funnel
    'android_package' => (string) env('ANDROID_PACKAGE', 'gr.cityrova.app'),
    // Comma-separated SHA-256 signing certificate fingerprints for assetlinks.json
    'android_cert_fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANDROID_SHA256_FINGERPRINTS', ''))))),

    // iOS Universal Links: comma-separated TEAMID.bundle ids for apple-app-site-association
    'ios_app_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('IOS_APP_IDS', ''))))),

    // Extra hosts the Android App Links are declared for (comma-separated; APP_URL's host is always one)
    'link_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_LINK_HOSTS', ''))))),

    // Strict CORS for the Capacitor app WebView origins (comma-separated)
    'cors_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'CORS_ALLOWED_ORIGINS',
        'https://localhost,http://localhost,capacitor://localhost'
    ))))),

    'support_email' => (string) env('SUPPORT_EMAIL', 'support@cityrova.gr'),
    'privacy_email' => (string) env('PRIVACY_EMAIL', 'privacy@cityrova.gr'),
    'legal_entity' => (string) env('LEGAL_ENTITY_NAME', 'CITYROVA'),
    'legal_address' => (string) env('LEGAL_ADDRESS', ''),
];
