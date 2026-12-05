<?php

declare(strict_types=1);

return [
    // none | log (writes storage/push/push.log, for development) | fcm (Firebase Cloud Messaging HTTP v1)
    'driver' => (string) env('PUSH_DRIVER', 'log'),
    'fcm_project_id' => (string) env('FCM_PROJECT_ID', ''),
    // Path to the Firebase service-account JSON, kept outside public/ and out of git.
    'fcm_credentials' => (string) env('FCM_CREDENTIALS', ''),
];
