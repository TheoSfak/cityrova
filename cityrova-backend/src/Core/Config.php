<?php

declare(strict_types=1);

namespace Cityrova\Core;

/** Lazy loader for config/*.php files with dot-notation access ("app.name"). */
final class Config
{
    /** @var array<string,array> */
    private static array $loaded = [];

    public static function get(string $key, mixed $default = null): mixed
    {
        $parts = explode('.', $key);
        $file = array_shift($parts);
        if (!array_key_exists($file, self::$loaded)) {
            $path = CITYROVA_ROOT . '/config/' . $file . '.php';
            self::$loaded[$file] = is_file($path) ? (require $path) : [];
        }
        $value = self::$loaded[$file];
        foreach ($parts as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    /** Forget every loaded file, so the next read sees a .env written during this request (the installer). */
    public static function reset(): void
    {
        self::$loaded = [];
    }

    /** Test helper: override a config value at runtime. */
    public static function set(string $key, mixed $value): void
    {
        $parts = explode('.', $key);
        self::get($parts[0]); // make sure the file is loaded
        $ref = &self::$loaded;
        foreach ($parts as $part) {
            if (!is_array($ref)) {
                $ref = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }
}
