<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Media\MediaService;

/**
 * Walk Moments (spec §4.3 B): a photo and/or a short note with a vibe tag, added during a walk or
 * on its summary. Photos go through the normal media pipeline, so they are re-encoded without EXIF
 * before anyone sees them. The phone's position is kept rounded to 4 decimals (~11 m) for the
 * owner; everyone else only ever gets a pin snapped onto the shareable polyline, and no pin at all
 * when the moment was taken away from it (near home, inside a privacy zone, in the masked ends).
 */
final class MomentService
{
    public const VIBES = ['coffee_walk', 'sunset', 'dog_walk', 'photo_hunt', 'deep_talk', 'sea_breeze', 'city_lights', 'nature'];
    public const MAX_PER_WALK = 30;
    /** A pin is shown only when the moment is at most this far from the shareable path. */
    public const PIN_MAX_METERS = 40.0;
    /** Moments can be added up to this many days after the walk ended. */
    public const WINDOW_DAYS = 7;

    public static function create(int $userId, int $sessionId, array $input): array
    {
        $session = WalkSessionService::owned($userId, $sessionId);
        self::requireOpen($session);
        $data = Validator::validate($input, [
            'media_id' => 'nullable|int',
            'vibe_tag' => 'nullable|in:' . implode(',', self::VIBES),
            'caption' => 'nullable|string|max:280',
            'taken_at' => 'nullable|string|max:40',
        ]);
        $caption = isset($data['caption']) ? trim((string) $data['caption']) : '';
        $mediaId = $data['media_id'] ?? null;
        if ($mediaId === null && $caption === '') {
            throw new ValidationException(['caption' => __('walks.moment_empty')]);
        }
        [$lat, $lng] = self::position($input);
        if ($mediaId !== null) {
            MediaService::requireOwned($userId, $mediaId, 'media_id');
            if (MediaService::attached([$mediaId])) {
                throw new ValidationException(['media_id' => __('media.already_used')]);
            }
        }
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM walk_moments WHERE session_id = :s', ['s' => $sessionId]);
        if ($count >= self::MAX_PER_WALK) {
            throw new ValidationException(['moments' => __('walks.moment_limit', ['max' => self::MAX_PER_WALK])]);
        }
        RateLimiter::enforce('moment:' . $userId, 60, 3600);

        $id = Database::insert(
            'INSERT INTO walk_moments (session_id, user_id, media_id, vibe_tag, caption, approx_lat, approx_lng, taken_at, created_at)
             VALUES (:s, :u, :m, :v, :c, :la, :lo, :t, UTC_TIMESTAMP())',
            [
                's' => $sessionId, 'u' => $userId, 'm' => $mediaId, 'v' => $data['vibe_tag'] ?? null,
                'c' => $caption !== '' ? $caption : null, 'la' => $lat, 'lo' => $lng,
                't' => self::takenAt($data['taken_at'] ?? null, $session),
            ]
        );
        return self::toOwnerApi(Database::fetch('SELECT * FROM walk_moments WHERE id = :id', ['id' => $id]));
    }

    /** The owner's own list, with the rounded position they recorded. */
    public static function list(int $userId, int $sessionId): array
    {
        WalkSessionService::owned($userId, $sessionId);
        return array_map([self::class, 'toOwnerApi'], self::rows([$sessionId])[$sessionId] ?? []);
    }

    public static function delete(int $userId, int $sessionId, int $momentId): void
    {
        WalkSessionService::owned($userId, $sessionId);
        $moment = Database::fetch(
            'SELECT * FROM walk_moments WHERE id = :id AND session_id = :s',
            ['id' => $momentId, 's' => $sessionId]
        ) ?? throw HttpException::notFound();
        Database::execute('DELETE FROM walk_moments WHERE id = :id', ['id' => $momentId]);
        if ($moment['media_id'] !== null) {
            MediaService::purge([(int) $moment['media_id']]);
        }
    }

    /**
     * Moments as others see them: photo, vibe, caption and a pin on the shareable line (or null).
     * @param array<int,list<string>> $shareableBySession session id => encoded shareable pieces
     * @return array<int,list<array>> session id => moments
     */
    public static function publicFor(array $shareableBySession): array
    {
        $sessionIds = array_keys($shareableBySession);
        $rows = self::rows($sessionIds);
        $out = [];
        foreach ($rows as $sessionId => $moments) {
            $pieces = array_map([Geo::class, 'decode'], $shareableBySession[$sessionId] ?? []);
            foreach ($moments as $m) {
                $out[$sessionId][] = self::toPublicApi($m, $pieces);
            }
        }
        return $out;
    }

    /** @param list<list<array{0:float,1:float}>> $pieces decoded shareable pieces */
    public static function toPublicApi(array $m, array $pieces): array
    {
        $pin = null;
        if ($m['approx_lat'] !== null && $m['approx_lng'] !== null && $pieces) {
            $pin = Geo::snap((float) $m['approx_lat'], (float) $m['approx_lng'], $pieces, self::PIN_MAX_METERS);
        }
        return [
            'id' => (int) $m['id'],
            'vibe_tag' => $m['vibe_tag'],
            'caption' => $m['caption'],
            'photo' => $m['media_id'] !== null ? MediaService::toApi(MediaService::find((int) $m['media_id'])) : null,
            'pin' => $pin ? ['lat' => $pin[0], 'lng' => $pin[1]] : null,
            'taken_at' => iso8601($m['taken_at']),
        ];
    }

    public static function toOwnerApi(array $m): array
    {
        return [
            'id' => (int) $m['id'],
            'session_id' => (int) $m['session_id'],
            'vibe_tag' => $m['vibe_tag'],
            'caption' => $m['caption'],
            'photo' => $m['media_id'] !== null ? MediaService::toApi(MediaService::find((int) $m['media_id'])) : null,
            'position' => $m['approx_lat'] !== null ? ['lat' => (float) $m['approx_lat'], 'lng' => (float) $m['approx_lng']] : null,
            'taken_at' => iso8601($m['taken_at']),
            'created_at' => iso8601($m['created_at']),
        ];
    }

    /** The most frequent vibe tag of a walk (for cards), or null. */
    public static function mainVibe(array $moments): ?string
    {
        $counts = array_count_values(array_filter(array_column($moments, 'vibe_tag'), 'is_string'));
        arsort($counts);
        return $counts ? (string) array_key_first($counts) : null;
    }

    /** @return array<int,list<array>> */
    private static function rows(array $sessionIds): array
    {
        $sessionIds = array_values(array_unique(array_map('intval', $sessionIds)));
        if (!$sessionIds) {
            return [];
        }
        [$in, $params] = Database::in($sessionIds, 'wm');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT m.* FROM walk_moments m
             LEFT JOIN media_files f ON f.id = m.media_id
             WHERE m.session_id IN ({$in}) AND (m.media_id IS NULL OR (f.deleted_at IS NULL AND f.status <> 'failed'))
             ORDER BY m.session_id, m.taken_at, m.id",
            $params
        ) as $row) {
            $out[(int) $row['session_id']][] = $row;
        }
        return $out;
    }

    private static function requireOpen(array $session): void
    {
        if (in_array($session['status'], ['cancelled', 'failed'], true)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        if ($session['finished_at'] !== null && strtotime($session['finished_at'] . ' UTC') < time() - self::WINDOW_DAYS * 86400) {
            throw new HttpException(409, 'MOMENT_WINDOW_CLOSED', __('walks.moment_window'));
        }
    }

    /** @return array{0:?string,1:?string} rounded to 4 decimals, or nulls */
    private static function position(array $input): array
    {
        $lat = $input['lat'] ?? null;
        $lng = $input['lng'] ?? null;
        if ($lat === null && $lng === null) {
            return [null, null];
        }
        if ((!is_int($lat) && !is_float($lat)) || $lat < -90 || $lat > 90) {
            throw new ValidationException(['lat' => __('validation.format')]);
        }
        if ((!is_int($lng) && !is_float($lng)) || $lng < -180 || $lng > 180) {
            throw new ValidationException(['lng' => __('validation.format')]);
        }
        return [number_format(round((float) $lat, 4), 4, '.', ''), number_format(round((float) $lng, 4), 4, '.', '')];
    }

    private static function takenAt(?string $value, array $session): string
    {
        $start = strtotime($session['started_at'] . ' UTC');
        $end = $session['finished_at'] !== null ? strtotime($session['finished_at'] . ' UTC') : time();
        $ts = time();
        if ($value !== null && $value !== '') {
            try {
                if (!preg_match('/(Z|[+-]\d{2}:\d{2})$/', $value)) {
                    throw new \Exception('no offset');
                }
                $ts = (new \DateTimeImmutable($value))->getTimestamp();
            } catch (\Exception) {
                throw new ValidationException(['taken_at' => __('walks.bad_time')]);
            }
        }
        // A photo from the summary screen is pinned to the walk's time span, not to "now".
        return gmdate('Y-m-d H:i:s', max($start, min($end, $ts)));
    }
}
