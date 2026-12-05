<?php

declare(strict_types=1);

namespace Cityrova\Core;

/** Flat key → string dictionaries in lang/{locale}.php (Greek default, English-ready). */
final class Lang
{
    private static ?string $locale = null;

    /** @var array<string,array<string,string>> */
    private static array $dictionaries = [];

    public static function locale(): string
    {
        return self::$locale ??= (string) config('app.locale', 'el');
    }

    public static function setLocale(string $locale): void
    {
        if (in_array($locale, (array) config('app.locales', ['el']), true)) {
            self::$locale = $locale;
        }
    }

    public static function get(string $key, array $replace = []): string
    {
        $text = self::dictionary(self::locale())[$key]
            ?? self::dictionary((string) config('app.fallback_locale', 'el'))[$key]
            ?? $key;
        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }
        return $text;
    }

    private static function dictionary(string $locale): array
    {
        if (!isset(self::$dictionaries[$locale])) {
            $file = CITYROVA_ROOT . '/lang/' . $locale . '.php';
            self::$dictionaries[$locale] = is_file($file) ? (require $file) : [];
        }
        return self::$dictionaries[$locale];
    }
}
