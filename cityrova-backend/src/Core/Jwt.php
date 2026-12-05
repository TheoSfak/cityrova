<?php

declare(strict_types=1);

namespace Cityrova\Core;

use InvalidArgumentException;

/** HS256 JSON Web Tokens for short-lived API access tokens. */
final class Jwt
{
    private const LEEWAY = 30;

    public static function encode(array $payload, string $secret): string
    {
        self::assertSecret($secret);
        $header = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = self::b64(hash_hmac('sha256', $header . '.' . $body, $secret, true));
        return $header . '.' . $body . '.' . $sig;
    }

    /** @throws InvalidArgumentException on any failure */
    public static function decode(string $jwt, string $secret): array
    {
        self::assertSecret($secret);
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Malformed token');
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::unb64($h), true);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            throw new InvalidArgumentException('Unsupported algorithm');
        }
        $expected = hash_hmac('sha256', $h . '.' . $p, $secret, true);
        if (!hash_equals($expected, self::unb64($s))) {
            throw new InvalidArgumentException('Bad signature');
        }
        $payload = json_decode(self::unb64($p), true);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Bad payload');
        }
        $now = time();
        if (isset($payload['exp']) && $now - self::LEEWAY >= (int) $payload['exp']) {
            throw new InvalidArgumentException('Expired');
        }
        if (isset($payload['nbf']) && $now + self::LEEWAY < (int) $payload['nbf']) {
            throw new InvalidArgumentException('Not yet valid');
        }
        return $payload;
    }

    public static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function unb64(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Bad base64');
        }
        return $decoded;
    }

    private static function assertSecret(string $secret): void
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('JWT secret must be at least 32 bytes; set JWT_SECRET in .env');
        }
    }
}
