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

    /** @return list<string> */
    public static function supported(): array
    {
        return array_values((array) config('app.locales', ['el']));
    }

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::supported(), true);
    }

    /** Runs $fn in another locale (an email or push for a user who reads another language), then restores. */
    public static function using(?string $locale, callable $fn): mixed
    {
        $previous = self::locale();
        if (self::isSupported($locale)) {
            self::$locale = $locale;
        }
        try {
            return $fn();
        } finally {
            self::$locale = $previous;
        }
    }

    /** The best supported language in an Accept-Language header ("en-GB,en;q=0.9,el;q=0.8"), or null. */
    public static function fromHeader(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $best = null;
        $bestQ = 0.0;
        foreach (explode(',', $header) as $i => $part) {
            $pieces = explode(';', trim($part));
            $tag = strtolower(substr(trim($pieces[0]), 0, 2));
            $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (preg_match('/^\s*q=([01](?:\.\d{1,3})?)\s*$/', $param, $m)) {
                    $q = (float) $m[1];
                }
            }
            $q -= $i * 0.0001; // earlier wins a tie
            if ($q > $bestQ && self::isSupported($tag)) {
                [$best, $bestQ] = [$tag, $q];
            }
        }
        return $best;
    }

    /**
     * The language of one request. The API follows the app's Accept-Language. The site follows ?lang=
     * (remembered in a cookie by the caller), then that cookie, then the browser; admin stays Greek.
     */
    public static function forRequest(\Cityrova\Core\Http\Request $request): string
    {
        $default = (string) config('app.locale', 'el');
        if (str_starts_with($request->path, '/admin')) {
            return $default;
        }
        if ($request->isApi()) {
            return self::forHeader($request->header('accept-language'), $default);
        }
        $asked = $request->query['lang'] ?? null;
        if (self::isSupported($asked)) {
            return $asked;
        }
        $cookie = $request->cookies[self::COOKIE] ?? null;
        if (self::isSupported($cookie)) {
            return $cookie;
        }
        return self::forHeader($request->header('accept-language'), $default);
    }

    /**
     * The language for an Accept-Language header: Greek or English as asked; English for anyone whose
     * browser or phone asks for neither (a German or French visitor reads English better than Greek);
     * the default (Greek) only when nothing is asked, as for most crawlers.
     */
    public static function forHeader(?string $header, string $default = 'el'): string
    {
        if ($header === null || trim($header) === '') {
            return $default;
        }
        return self::fromHeader($header) ?? 'en';
    }

    public const COOKIE = 'crv_lang';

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
