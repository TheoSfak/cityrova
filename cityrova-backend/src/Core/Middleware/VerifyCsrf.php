<?php

declare(strict_types=1);

namespace Cityrova\Core\Middleware;

use Cityrova\Core\Csrf;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Middleware;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Session;

/** Starts the session and rejects state-changing web requests without a valid CSRF token. */
final class VerifyCsrf implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        Session::start();
        Csrf::forPath($request->path);
        if (!in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true) && !Csrf::verify($request)) {
            throw new HttpException(403, 'CSRF_MISMATCH', __('errors.csrf'));
        }
        return $next($request);
    }
}
