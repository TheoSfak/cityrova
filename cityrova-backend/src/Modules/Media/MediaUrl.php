<?php

declare(strict_types=1);

namespace Cityrova\Modules\Media;

/**
 * Short-lived signed URLs for media. They are issued only after the caller has been
 * authorised to see the content (post, avatar…), so <img> tags in the app and on the
 * website work without sending a bearer token. Expiry is rounded up to the hour so
 * that URLs stay cache-friendly.
 */
final class MediaUrl
{
    public const VARIANTS = ['full', 'thumb'];

    public static function sign(int $mediaId, string $variant = 'full', int $ttlSeconds = 21600): string
    {
        $expires = (int) (ceil((time() + $ttlSeconds) / 3600) * 3600);
        return absolute_url('/media/' . $mediaId . '/' . $variant, [
            'e' => $expires,
            's' => self::signature($mediaId, $variant, $expires),
        ]);
    }

    public static function verify(int $mediaId, string $variant, int $expires, string $signature): bool
    {
        return in_array($variant, self::VARIANTS, true)
            && $expires >= time()
            && hash_equals(self::signature($mediaId, $variant, $expires), $signature);
    }

    /** @return array{full:string,thumb:string} */
    public static function pair(int $mediaId, int $ttlSeconds = 21600): array
    {
        return ['full' => self::sign($mediaId, 'full', $ttlSeconds), 'thumb' => self::sign($mediaId, 'thumb', $ttlSeconds)];
    }

    private static function signature(int $mediaId, string $variant, int $expires): string
    {
        $key = hash_hmac('sha256', 'cityrova-media-v1', (string) config('auth.jwt_secret'), true);
        return substr(rtrim(strtr(base64_encode(hash_hmac('sha256', $mediaId . '|' . $variant . '|' . $expires, $key, true)), '+/', '-_'), '='), 0, 32);
    }
}
