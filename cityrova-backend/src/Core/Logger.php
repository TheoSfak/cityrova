<?php

declare(strict_types=1);

namespace Cityrova\Core;

/**
 * JSON-lines logger under storage/logs. Sensitive keys are scrubbed so that
 * passwords, tokens and coordinates never land in log files.
 */
final class Logger
{
    private const SENSITIVE = [
        'password', 'password_confirmation', 'current_password', 'token', 'id_token', 'refresh_token',
        'access_token', 'authorization', 'secret', 'latitude', 'longitude', 'lat', 'lng', 'date_of_birth',
    ];

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function scrub(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::scrub($value);
            }
        }
        return $context;
    }

    private static function write(string $level, string $message, array $context): void
    {
        $line = json_encode([
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'request_id' => RequestContext::id(),
            'message' => $message,
            'context' => self::scrub($context),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $dir = CITYROVA_ROOT . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
