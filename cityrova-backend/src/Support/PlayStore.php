<?php

declare(strict_types=1);

namespace Cityrova\Support;

/**
 * Google Play links. With a target, the Play Install Referrer carries "target_type:target_id"
 * so the app can open the shared walk/route/club on first launch (deferred deep linking).
 */
final class PlayStore
{
    private const TARGET_TYPES = ['route', 'walk', 'club', 'user', 'city', 'plan', 'tour', 'post', 'invite'];

    public static function url(?string $targetType = null, int|string|null $targetId = null): string
    {
        $query = ['id' => (string) config('app.android_package')];
        if ($targetType !== null && $targetId !== null && in_array($targetType, self::TARGET_TYPES, true)) {
            // Spec 5.3: referrer=target_type:target_id (read by the Play Install Referrer API on first launch)
            $query['referrer'] = $targetType . ':' . $targetId;
        }
        return 'https://play.google.com/store/apps/details?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
