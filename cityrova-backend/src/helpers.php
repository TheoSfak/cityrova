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

/** The path of the page being shown, without the deployment's base path or a query: "/clubs/heraklion". */
function page_path(): string
{
    $path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
    $base = rtrim((string) config('app.base_path', ''), '/');
    return '/' . ltrim($base !== '' && str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : $path, '/');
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

/**
 * The CITYROVA mark, inline: two paths leave two homes, meet, and go on side by side: the Y of CITY.
 * 'light' for light backgrounds (pink and sea lanes, navy homes), 'dark' for dark ones (pink and lemon,
 * chalk homes), 'icon' for the app icon on its navy tile. The same drawing as public/assets/img/brand/.
 */
function brand_mark(string $tone = 'light', string $class = ''): string
{
    [$second, $home] = $tone === 'light' ? ['#1C7C8C', '#14324A'] : ['#F2C230', '#EEF2EF'];
    $box = $tone === 'icon' ? '0 0 100 100' : '18 12 64 75';
    $tile = $tone === 'icon' ? '<rect width="100" height="100" rx="22" fill="#14324A"/>' : '';
    return '<svg viewBox="' . $box . '"' . ($class !== '' ? ' class="' . e($class) . '"' : '') . ' aria-hidden="true" focusable="false">' . $tile
        . '<path d="M24 18C24 37 44 39 44 53V82" fill="none" stroke="#E0457E" stroke-width="11" stroke-linecap="round"/>'
        . '<path d="M76 18C76 37 56 39 56 53V82" fill="none" stroke="' . $second . '" stroke-width="11" stroke-linecap="round"/>'
        . '<circle cx="24" cy="18" r="6" fill="' . $home . '"/><circle cx="76" cy="18" r="6" fill="' . $home . '"/></svg>';
}

/** The CITYROVA wordmark with the mark as its Y. Screen readers hear "CITYROVA" from the link around it. */
function brand_wordmark(string $tone = 'light'): string
{
    return '<span class="brand-word" aria-hidden="true">CIT' . brand_mark($tone, 'brand-word__y') . 'ROVA</span>';
}

/** The full logo: the wordmark, and under it "Walk. Discover. Connect." spread to the wordmark's width. */
function brand_lockup(string $tone = 'light'): string
{
    return '<span class="brand-lockup" aria-hidden="true">' . brand_wordmark($tone)
        . '<span class="brand-lockup__tag"><span>Walk.</span> <span>Discover.</span> <span>Connect.</span></span></span>';
}
