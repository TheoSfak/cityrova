<?php

declare(strict_types=1);

namespace Cityrova\Core\Middleware;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Lang;
use Cityrova\Core\Http\Middleware;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Auth\TokenService;

/** Requires a valid Bearer access token; puts the user in $request->attributes['user']. */
final class ApiAuth implements Middleware
{
    public function __construct(private readonly bool $requireVerifiedEmail = false)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw HttpException::unauthorized();
        }
        $user = TokenService::authenticate($token);
        if ($this->requireVerifiedEmail && $user['email_verified_at'] === null) {
            throw new HttpException(403, 'EMAIL_NOT_VERIFIED', __('auth.email_not_verified'));
        }
        // Emails and pushes go out in the language the app was last used in.
        $lang = Lang::fromHeader($request->header('accept-language'));
        if ($lang !== null && ($user['locale'] ?? null) !== $lang) {
            Database::execute('UPDATE users SET locale = :l WHERE id = :id', ['l' => $lang, 'id' => (int) $user['id']]);
            $user['locale'] = $lang;
        }
        $request->attributes['user'] = $user;
        return $next($request);
    }
}
