<?php

declare(strict_types=1);

return [
    'driver' => (string) env('MAIL_DRIVER', 'log'), // log | smtp
    'from_address' => (string) env('MAIL_FROM_ADDRESS', 'no-reply@cityrova.gr'),
    'from_name' => (string) env('MAIL_FROM_NAME', 'CITYROVA'),
    'smtp' => [
        'host' => (string) env('SMTP_HOST', ''),
        'port' => (int) env('SMTP_PORT', 587),
        'encryption' => (string) env('SMTP_ENCRYPTION', 'tls'), // tls | ssl | none
        'username' => (string) env('SMTP_USERNAME', ''),
        'password' => (string) env('SMTP_PASSWORD', ''),
    ],
];
