<?php

declare(strict_types=1);

namespace Cityrova\Core;

use Cityrova\Core\Http\Request;

/**
 * Synchronizer-token CSRF protection for every Pure PHP form (site + admin). The admin panel has a token of its own:
 * the site's is on pages that any script of the same address can read (the web app's too).
 */
final class Csrf
{
    private static string $key = '_csrf';

    /** Which token this request uses: called by VerifyCsrf before anything reads it. */
    public static function forPath(string $path): void
    {
        self::$key = $path === '/admin' || str_starts_with($path, '/admin/') ? '_csrf_admin' : '_csrf';
    }

    /** A fresh token, once someone has signed in. */
    public static function renew(): void
    {
        Session::forget(self::$key);
    }

    public static function token(): string
    {
        $token = Session::get(self::$key);
        if (!is_string($token) || $token === '') {
            $token = random_token(32);
            Session::put(self::$key, $token);
        }
        return $token;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }

    public static function verify(Request $request): bool
    {
        $sent = $request->body['_csrf'] ?? $request->header('x-csrf-token') ?? '';
        $expected = Session::get(self::$key);
        return is_string($sent) && is_string($expected) && $expected !== '' && hash_equals($expected, $sent);
    }
}
