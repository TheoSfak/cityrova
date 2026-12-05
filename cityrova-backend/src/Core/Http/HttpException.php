<?php

declare(strict_types=1);

namespace Cityrova\Core\Http;

use RuntimeException;

/** An error that maps 1:1 to the API error envelope (and to web error pages). */
class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(?string $message = null): self
    {
        return new self(404, 'NOT_FOUND', $message ?? __('errors.not_found'));
    }

    public static function forbidden(?string $message = null): self
    {
        return new self(403, 'FORBIDDEN', $message ?? __('errors.forbidden'));
    }

    public static function unauthorized(?string $message = null): self
    {
        return new self(401, 'UNAUTHENTICATED', $message ?? __('errors.unauthenticated'));
    }

    public static function tooManyRequests(int $retryAfter): self
    {
        return new self(429, 'RATE_LIMITED', __('errors.rate_limited'), [], ['Retry-After' => (string) $retryAfter]);
    }
}
