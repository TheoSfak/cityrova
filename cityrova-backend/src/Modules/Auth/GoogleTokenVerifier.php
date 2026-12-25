<?php

declare(strict_types=1);

namespace Cityrova\Modules\Auth;

use Cityrova\Core\Jwt;
use RuntimeException;

/**
 * Server-side verification of Google Sign-In id_tokens (RS256) against Google's JWKS.
 * Checks signature, issuer, audience (our OAuth client ids), expiry and email_verified.
 */
final class GoogleTokenVerifier
{
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /** @var null|callable():array Test hook that returns a JWKS array */
    public static $jwksProvider = null;

    /**
     * @return array{sub:string,email:string,email_verified:bool,name:?string,nonce:?string}
     * @throws RuntimeException when the token is not acceptable
     */
    public static function verify(string $idToken): array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed id_token');
        }
        $header = json_decode(Jwt::unb64($parts[0]), true);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256' || empty($header['kid'])) {
            throw new RuntimeException('Unsupported id_token header');
        }
        $jwk = self::findKey((string) $header['kid']);
        $pem = self::jwkToPem((string) $jwk['n'], (string) $jwk['e']);
        $ok = openssl_verify($parts[0] . '.' . $parts[1], Jwt::unb64($parts[2]), $pem, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new RuntimeException('Invalid id_token signature');
        }
        $claims = json_decode(Jwt::unb64($parts[1]), true);
        if (!is_array($claims)) {
            throw new RuntimeException('Invalid id_token payload');
        }
        if (!in_array($claims['iss'] ?? '', self::ISSUERS, true)) {
            throw new RuntimeException('Wrong issuer');
        }
        $audiences = (array) config('auth.google_client_ids', []);
        if (!$audiences || !in_array($claims['aud'] ?? '', $audiences, true)) {
            throw new RuntimeException('Wrong audience');
        }
        $now = time();
        if ((int) ($claims['exp'] ?? 0) < $now - 30 || (int) ($claims['iat'] ?? 0) > $now + 300) {
            throw new RuntimeException('Expired id_token');
        }
        $verified = ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? '') === 'true';
        if (empty($claims['sub']) || empty($claims['email']) || !$verified) {
            throw new RuntimeException('Google account email is not verified');
        }
        return [
            'sub' => (string) $claims['sub'],
            'email' => mb_strtolower((string) $claims['email']),
            'email_verified' => true,
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
            'nonce' => isset($claims['nonce']) ? (string) $claims['nonce'] : null,
        ];
    }

    private static function findKey(string $kid): array
    {
        foreach ([false, true] as $forceRefresh) {
            foreach (self::jwks($forceRefresh)['keys'] ?? [] as $key) {
                if (($key['kid'] ?? null) === $kid && ($key['kty'] ?? null) === 'RSA') {
                    return $key;
                }
            }
        }
        throw new RuntimeException('Unknown signing key');
    }

    private static function jwks(bool $forceRefresh): array
    {
        if (self::$jwksProvider !== null) {
            return (self::$jwksProvider)();
        }
        $cache = CITYROVA_ROOT . '/storage/cache/google_jwks.json';
        if (!$forceRefresh && is_file($cache)) {
            $cached = json_decode((string) file_get_contents($cache), true);
            if (is_array($cached) && ($cached['expires_at'] ?? 0) > time()) {
                return $cached['jwks'];
            }
        }
        $ch = curl_init((string) config('auth.google_jwks_url'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        if ($raw === false || $status !== 200) {
            throw new RuntimeException('Could not fetch Google signing keys');
        }
        $headers = substr((string) $raw, 0, $headerSize);
        $jwks = json_decode(substr((string) $raw, $headerSize), true);
        if (!is_array($jwks) || empty($jwks['keys'])) {
            throw new RuntimeException('Bad JWKS response');
        }
        $maxAge = preg_match('/max-age=(\d+)/i', $headers, $m) ? (int) $m[1] : 3600;
        @file_put_contents($cache, json_encode(['expires_at' => time() + $maxAge, 'jwks' => $jwks]));
        return $jwks;
    }

    /** Builds a PEM SubjectPublicKeyInfo from RSA modulus/exponent (base64url). */
    public static function jwkToPem(string $n, string $e): string
    {
        $modulus = Jwt::unb64($n);
        $exponent = Jwt::unb64($e);
        $int = static function (string $bytes): string {
            if (ord($bytes[0]) > 0x7f) {
                $bytes = "\x00" . $bytes;
            }
            return "\x02" . self::derLength(strlen($bytes)) . $bytes;
        };
        $rsaPublicKey = "\x30" . self::derLength(strlen($int($modulus) . $int($exponent))) . $int($modulus) . $int($exponent);
        $bitString = "\x03" . self::derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $spki = "\x30" . self::derLength(strlen($algorithm . $bitString)) . $algorithm . $bitString;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
