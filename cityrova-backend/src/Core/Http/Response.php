<?php

declare(strict_types=1);

namespace Cityrova\Core\Http;

use Cityrova\Core\RequestContext;

class Response
{
    /** @var list<array{0:string, 1:string, 2:array}> name, value, setcookie() options */
    public array $cookies = [];

    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
    ) {
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8']
        );
    }

    /** Success envelope: { success: true, data, meta? } */
    public static function ok(mixed $data = null, int $status = 200, array $meta = []): self
    {
        $payload = ['success' => true, 'data' => $data];
        if ($meta) {
            $payload['meta'] = $meta;
        }
        return self::json($payload, $status);
    }

    /** Error envelope: { success: false, error: { code, message, request_id, fields? } } */
    public static function error(string $code, string $message, int $status, array $fields = []): self
    {
        $error = ['code' => $code, 'message' => $message, 'request_id' => RequestContext::id()];
        if ($fields) {
            $error['fields'] = $fields;
        }
        return self::json(['success' => false, 'error' => $error], $status);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self('', $status, ['Location' => $location]);
    }

    public static function text(string $text, int $status = 200, string $type = 'text/plain'): self
    {
        return new self($text, $status, ['Content-Type' => $type . '; charset=utf-8']);
    }

    /** RFC 4180 CSV download with formula-injection protection and UTF-8 BOM. */
    public static function csv(string $filename, array $columns, iterable $rows): self
    {
        $safeCell = static function (mixed $value): string {
            $s = $value === null ? '' : (string) $value;
            if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
                return "'" . $s;
            }
            return $s;
        };
        $fh = fopen('php://temp', 'r+b');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map($safeCell, $columns));
        foreach ($rows as $row) {
            fputcsv($fh, array_map($safeCell, $row));
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);
        $cleanName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'export.csv';
        return new self($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $cleanName . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withCookie(string $name, string $value, array $options): self
    {
        $this->cookies[] = [$name, $value, $options];
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            foreach ($this->cookies as [$name, $value, $options]) {
                setcookie($name, $value, $options);
            }
        }
        echo $this->body;
    }
}
