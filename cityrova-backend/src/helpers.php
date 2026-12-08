<?php

declare(strict_types=1);

use Cityrova\Core\Config;
use Cityrova\Core\Env;
use Cityrova\Core\Lang;
use Cityrova\Core\RequestContext;

function env(string $key, mixed $default = null): mixed
{
    return Env::get($key, $default);
}

function config(string $key, mixed $default = null): mixed
{
    return Config::get($key, $default);
}

/** HTML-escape for output in views. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A city's (or country's) name in the request's language; '' for none. */
function city_name(?array $city): string
{
    return $city ? \Cityrova\Modules\City\CityService::label($city) : '';
}

/** Site-relative URL that respects the deployment base path (e.g. /cityrova on XAMPP). */
function url(string $path = '/', array $query = []): string
{
    $base = rtrim((string) config('app.base_path', ''), '/');
    $path = '/' . ltrim($path, '/');
    $qs = $query ? '?' . http_build_query($query) : '';
    return $base . $path . $qs;
}

/** Absolute URL (for emails, Open Graph, QR codes). */
function absolute_url(string $path = '/', array $query = []): string
{
    // APP_URL already contains the base path (e.g. http://localhost/cityrova).
    $qs = $query ? '?' . http_build_query($query) : '';
    return rtrim((string) config('app.url'), '/') . '/' . ltrim($path, '/') . $qs;
}

function asset(string $path): string
{
    $file = CITYROVA_ROOT . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? (string) filemtime($file) : '1';
    return url('/assets/' . ltrim($path, '/'), ['v' => $v]);
}

/** Translate a key from lang/{locale}.php with :placeholder replacement. */
function __(string $key, array $replace = []): string
{
    return Lang::get($key, $replace);
}

/**
 * A site URL in one language: ?lang= is replaced, or dropped for the default language when $explicit
 * is false (canonical links); the language switch passes $explicit to override a remembered choice.
 */
function with_lang(string $url, string $lang, bool $explicit = false): string
{
    [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
    [$path, $query] = array_pad(explode('?', $base, 2), 2, '');
    parse_str((string) $query, $params);
    unset($params['lang']);
    if ($explicit || $lang !== (string) config('app.locale', 'el')) {
        $params['lang'] = $lang;
    }
    $qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    return $path . ($qs !== '' ? '?' . $qs : '') . ($fragment !== null ? '#' . $fragment : '');
}

function request_id(): string
{
    return RequestContext::id();
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function utc_plus(int $seconds): string
{
    return gmdate('Y-m-d H:i:s', time() + $seconds);
}

/** ISO-8601 UTC for API output. */
function iso8601(?string $mysqlUtc): ?string
{
    if ($mysqlUtc === null || $mysqlUtc === '') {
        return null;
    }
    return gmdate('Y-m-d\TH:i:s\Z', strtotime($mysqlUtc . ' UTC'));
}

function random_token(int $bytes = 32): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function token_hash(string $token): string
{
    return hash('sha256', $token);
}
