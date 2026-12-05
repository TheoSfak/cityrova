<?php

declare(strict_types=1);

namespace Cityrova\Core;

/** Minimal .env loader. Real environment variables always win over the file. */
final class Env
{
    /** @var array<string,string> */
    private static array $vars = [];

    public static function load(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $val = trim(substr($line, $pos + 1));
            $quoted = strlen($val) >= 2
                && (($val[0] === '"' && str_ends_with($val, '"')) || ($val[0] === "'" && str_ends_with($val, "'")));
            if ($quoted) {
                $val = substr($val, 1, -1);
            } else {
                $hash = strpos($val, ' #');
                if ($hash !== false) {
                    $val = rtrim(substr($val, 0, $hash));
                }
            }
            self::$vars[$key] = $val;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);
        if ($value === false) {
            $value = self::$vars[$key] ?? null;
        }
        if ($value === null) {
            return $default;
        }
        return match (strtolower($value)) {
            'true' => true,
            'false' => false,
            'null' => null,
            '' => $default ?? '',
            default => $value,
        };
    }
}
