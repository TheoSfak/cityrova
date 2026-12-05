<?php

declare(strict_types=1);

namespace Cityrova\Core\Http;

final class Request
{
    /** Route params, authenticated user, etc. */
    public array $attributes = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $headers = [],
        public readonly array $server = [],
        public readonly array $cookies = [],
        public readonly array $files = [],
    ) {
    }

    public static function capture(string $basePath): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $uri = rawurldecode($uri);
        $basePath = rtrim($basePath, '/');
        if ($basePath !== '' && str_starts_with($uri, $basePath)) {
            $uri = substr($uri, strlen($basePath));
        }
        // When served through the XAMPP root rewrite, strip a leading /public as well.
        if (str_starts_with($uri, '/public/') || $uri === '/public') {
            $uri = substr($uri, 7);
        }
        $path = '/' . trim($uri, '/');

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $h) {
            if (isset($_SERVER[$k])) {
                $headers[$h] = (string) $_SERVER[$k];
            }
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $body = $_POST;
        $contentType = $headers['content-type'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new HttpException(400, 'INVALID_JSON', __('errors.invalid_json'));
                }
                $body = $decoded;
            }
        }

        return new self($method, $path, $_GET, $body, $headers, $_SERVER, $_COOKIE, $_FILES);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization') ?? '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
            return $m[1];
        }
        return null;
    }

    public function ip(): string
    {
        $ip = (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
        $trusted = array_filter(array_map('trim', explode(',', (string) config('app.trusted_proxies', ''))));
        if ($trusted && in_array($ip, $trusted, true) && ($fwd = $this->header('x-forwarded-for'))) {
            $first = trim(explode(',', $fwd)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        return $ip;
    }

    public function userAgent(): string
    {
        return mb_substr((string) ($this->header('user-agent') ?? ''), 0, 255);
    }

    public function isApi(): bool
    {
        return str_starts_with($this->path, '/api/');
    }

    public function isAndroid(): bool
    {
        return stripos($this->userAgent(), 'Android') !== false;
    }

    public function param(string $name): ?string
    {
        $value = $this->attributes['params'][$name] ?? null;
        return $value === null ? null : (string) $value;
    }

    public function user(): ?array
    {
        return $this->attributes['user'] ?? null;
    }

    public function userId(): int
    {
        return (int) ($this->attributes['user']['id'] ?? 0);
    }
}
