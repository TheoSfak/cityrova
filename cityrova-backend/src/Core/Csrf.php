<?php

declare(strict_types=1);

namespace Cityrova\Core;

use Cityrova\Core\Http\Request;

/** Synchronizer-token CSRF protection for every Pure PHP form (site + admin). */
final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('_csrf');
        if (!is_string($token) || $token === '') {
            $token = random_token(32);
            Session::put('_csrf', $token);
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
        $expected = Session::get('_csrf');
        return is_string($sent) && is_string($expected) && $expected !== '' && hash_equals($expected, $sent);
    }
}
