<?php

declare(strict_types=1);

namespace Cityrova\Core\Middleware;

use Cityrova\Core\Http\Middleware;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\RateLimiter;

/** Coarse per-IP (and per-user when authenticated) request throttle. */
final class ThrottleRequests implements Middleware
{
    public function __construct(
        private readonly string $name,
        private readonly int $maxHits,
        private readonly int $windowSeconds,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $who = $request->userId() > 0 ? 'u' . $request->userId() : 'ip' . $request->ip();
        RateLimiter::enforce('throttle:' . $this->name . ':' . $who, $this->maxHits, $this->windowSeconds);
        return $next($request);
    }
}
