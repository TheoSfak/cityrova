<?php

declare(strict_types=1);

namespace Cityrova\Core\Http;

/** Streams a file from disk instead of holding it in memory. */
final class FileResponse extends Response
{
    public function __construct(private readonly string $path, string $contentType, int $maxAge = 3600)
    {
        parent::__construct('', 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'private, max-age=' . $maxAge,
        ]);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        readfile($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }
}
