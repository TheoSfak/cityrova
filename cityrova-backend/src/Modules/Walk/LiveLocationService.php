<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * Live Location Sharing (Phase 8): "walk me home". Off by default; the walker turns it on for one
 * walk and picks which Walking Buddies may follow along.
 *
 * Privacy rules:
 *  - viewers get only the walk's latest uploaded point (the phone uploads every ~20 s), rounded to
 *    4 decimals (~11 m), never the line walked and never anything stored separately;
 *  - while that point is inside one of the walker's privacy zones the viewer gets no position at all;
 *  - a share ends when the walker turns it off or removes the viewer, when the walk finishes, is
 *    cancelled or goes quiet, when either person blocks the other, or when they stop being buddies;
 *  - strangers, blocked users and people the walk was not shared with get 404, as if no walk existed.
 */
final class LiveLocationService
{
    public const MAX_VIEWERS = 10;
    public const POLL_MS = 20000;
    /** A point older than this is shown as "last seen", not as the current position. */
    private const STALE_SECONDS = 180;
    /** Points less accurate than this are not shown (an indoor fix can be hundreds of metres off). */
    private const MAX_ACCURACY_M = 75;

    /** GET /walk-sessions/{id}/live-location — the walker's own view: who can see them now. */
    public static function viewers(int $ownerId, int $sessionId): array
    {
        $session = WalkSessionService::owned($ownerId, $sessionId);
        $rows = Database::fetchAll(
            'SELECT viewer_user_id, created_at, last_viewed_at FROM live_location_shares
             WHERE session_id = :s AND ended_at IS NULL ORDER BY id',
            ['s' => $sessionId]
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['viewer_user_id'], $rows));
        return [
            'session_id' => $sessionId,
            'active' => self::isOpen($session) && $rows !== [],
            'viewers' => array_map(static fn (array $r): array => [
                'user' => $cards[(int) $r['viewer_user_id']] ?? UserCards::unknown((int) $r['viewer_user_id']),
                'since' => iso8601($r['created_at']),
                'last_viewed_at' => iso8601($r['last_viewed_at']),
            ], $rows),
        ];
    }

    /**
     * PUT /walk-sessions/{id}/live-location {viewer_ids:[…]} — the full list; [] stops sharing.
     * Someone in it who is no longer a buddy is left out and named in skipped_ids, so that one person's
     * unfollow never keeps the others from seeing the walk. A list with nobody left in it is refused.
     */
    public static function share(int $ownerId, int $sessionId, array $input): array
    {
        $session = WalkSessionService::owned($ownerId, $sessionId);
        if (!self::isOpen($session)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        $ids = $input['viewer_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > self::MAX_VIEWERS
            || array_filter($ids, static fn ($v) => !is_int($v) && !(is_string($v) && ctype_digit($v))) !== []) {
            throw new ValidationException(['viewer_ids' => __('live.viewers_invalid', ['max' => self::MAX_VIEWERS])]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $allowed = array_values(array_filter($ids, static fn (int $viewerId): bool => $viewerId !== $ownerId
            && GraphService::areBuddies($ownerId, $viewerId) && !GraphService::blockedEither($ownerId, $viewerId)));
        $skipped = array_values(array_diff($ids, $allowed));
        if ($ids !== [] && $allowed === []) {
            throw new ValidationException(['viewer_ids' => __('live.buddies_only')]);
        }
        $ids = $allowed;
        RateLimiter::enforce('live-share:' . $ownerId, 30, 3600);

        $current = array_map('intval', array_column(Database::fetchAll(
            'SELECT viewer_user_id FROM live_location_shares WHERE session_id = :s AND ended_at IS NULL',
            ['s' => $sessionId]
        ), 'viewer_user_id'));
        $added = array_values(array_diff($ids, $current));
        $removed = array_values(array_diff($current, $ids));
        Database::transaction(static function () use ($sessionId, $ownerId, $added, $removed): void {
            foreach ($removed as $viewerId) {
                Database::execute(
                    'UPDATE live_location_shares SET ended_at = UTC_TIMESTAMP() WHERE session_id = :s AND viewer_user_id = :v',
                    ['s' => $sessionId, 'v' => $viewerId]
                );
            }
            foreach ($added as $viewerId) {
                Database::execute(
                    'INSERT INTO live_location_shares (session_id, owner_user_id, viewer_user_id, created_at)
                     VALUES (:s, :o, :v, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE ended_at = NULL, created_at = UTC_TIMESTAMP(), last_viewed_at = NULL',
                    ['s' => $sessionId, 'o' => $ownerId, 'v' => $viewerId]
                );
            }
        });
        foreach ($added as $viewerId) {
            NotificationService::notify($viewerId, 'live_location_shared', $ownerId, ['session_id' => $sessionId]);
        }
        return self::viewers($ownerId, $sessionId) + ['skipped_ids' => $skipped];
    }

    /** GET /live-locations — walks shared with me right now, each with its latest allowed position. */
    public static function index(int $viewerId): array
    {
        return array_map(static fn (array $row): array => self::present($row), self::visibleShares($viewerId));
    }

    /** GET /live-locations/{sessionId} — one shared walk (the map screen polls this). */
    public static function show(int $viewerId, int $sessionId): array
    {
        $rows = self::visibleShares($viewerId, $sessionId);
        if (!$rows) {
            throw HttpException::notFound(__('live.not_shared'));
        }
        Database::execute(
            'UPDATE live_location_shares SET last_viewed_at = UTC_TIMESTAMP() WHERE session_id = :s AND viewer_user_id = :v',
            ['s' => $sessionId, 'v' => $viewerId]
        );
        return self::present($rows[0]);
    }

    /** DELETE /live-locations/{sessionId} — the viewer stops following this walk. */
    public static function dismiss(int $viewerId, int $sessionId): void
    {
        Database::execute(
            'UPDATE live_location_shares SET ended_at = UTC_TIMESTAMP() WHERE session_id = :s AND viewer_user_id = :v AND ended_at IS NULL',
            ['s' => $sessionId, 'v' => $viewerId]
        );
    }

    /** The walk finished or was cancelled. */
    public static function endForSession(int $sessionId): void
    {
        Database::execute('UPDATE live_location_shares SET ended_at = UTC_TIMESTAMP() WHERE session_id = :s AND ended_at IS NULL', ['s' => $sessionId]);
    }

    /** A block either way ends shares between the two people at once (an unblock does not bring them back). */
    public static function endBetween(int $a, int $b): void
    {
        Database::execute(
            'UPDATE live_location_shares SET ended_at = UTC_TIMESTAMP() WHERE ended_at IS NULL
               AND ((owner_user_id = :a1 AND viewer_user_id = :b1) OR (owner_user_id = :b2 AND viewer_user_id = :a2))',
            ['a1' => $a, 'b1' => $b, 'b2' => $b, 'a2' => $a]
        );
    }

    /** Worker housekeeping: close shares whose walk is no longer live. */
    public static function housekeeping(): int
    {
        return Database::execute(
            "UPDATE live_location_shares l JOIN walking_sessions s ON s.id = l.session_id
             SET l.ended_at = UTC_TIMESTAMP()
             WHERE l.ended_at IS NULL AND (s.status NOT IN ('recording','paused')
                OR s.last_activity_at < UTC_TIMESTAMP() - INTERVAL " . CheerService::LIVE_MINUTES . ' MINUTE)'
        );
    }

    // ------------------------------------------------------------------ internals

    private static function isOpen(array $session): bool
    {
        return in_array($session['status'], ['recording', 'paused'], true);
    }

    /** Active shares to the viewer whose walk is live and whose walker is still a buddy, not blocked. */
    private static function visibleShares(int $viewerId, ?int $sessionId = null): array
    {
        $params = ['v' => $viewerId, 'v1' => $viewerId, 'v2' => $viewerId] + GraphService::notBlockedParams($viewerId);
        $where = '';
        if ($sessionId !== null) {
            $where = ' AND l.session_id = :sid';
            $params['sid'] = $sessionId;
        }
        return Database::fetchAll(
            "SELECT l.session_id, l.owner_user_id, s.status, s.started_at, s.live_distance_meters
             FROM live_location_shares l
             JOIN walking_sessions s ON s.id = l.session_id AND s.status IN ('recording','paused')
                  AND s.last_activity_at >= UTC_TIMESTAMP() - INTERVAL " . CheerService::LIVE_MINUTES . " MINUTE
             JOIN users u ON u.id = l.owner_user_id AND u.status = 'active'
             WHERE l.viewer_user_id = :v AND l.ended_at IS NULL{$where}
               AND EXISTS (SELECT 1 FROM user_follows f1 WHERE f1.follower_user_id = :v1 AND f1.followed_user_id = l.owner_user_id AND f1.status = 'accepted')
               AND EXISTS (SELECT 1 FROM user_follows f2 WHERE f2.follower_user_id = l.owner_user_id AND f2.followed_user_id = :v2 AND f2.status = 'accepted')"
            . GraphService::notBlockedSql('l.owner_user_id', $viewerId) .
            ' ORDER BY l.created_at DESC LIMIT 20',
            $params
        );
    }

    private static function present(array $row): array
    {
        $sessionId = (int) $row['session_id'];
        $ownerId = (int) $row['owner_user_id'];
        $point = Database::fetch(
            'SELECT latitude, longitude, recorded_at, horizontal_accuracy_m FROM walking_points
             WHERE session_id = :s AND (horizontal_accuracy_m IS NULL OR horizontal_accuracy_m <= :acc)
             ORDER BY recorded_at DESC, sequence_number DESC LIMIT 1',
            ['s' => $sessionId, 'acc' => self::MAX_ACCURACY_M]
        );
        $position = null;
        $state = 'waiting';
        if ($point) {
            $lat = (float) $point['latitude'];
            $lng = (float) $point['longitude'];
            $hidden = false;
            foreach (PrivacyZoneService::activeCircles($ownerId) as $zone) {
                if (Geo::distance($lat, $lng, $zone['lat'], $zone['lng']) <= $zone['radius']) {
                    $hidden = true;
                    break;
                }
            }
            $at = strtotime($point['recorded_at'] . ' UTC');
            if ($hidden) {
                $state = 'hidden';
            } else {
                $state = time() - $at > self::STALE_SECONDS ? 'stale' : 'live';
                $position = [
                    'lat' => round($lat, 4),
                    'lng' => round($lng, 4),
                    'recorded_at' => gmdate('Y-m-d\TH:i:s\Z', $at),
                ];
            }
        }
        return [
            'session_id' => $sessionId,
            'walker' => UserCards::one($ownerId) ?? UserCards::unknown($ownerId),
            'walk_state' => $row['status'] === 'paused' ? 'paused' : 'walking',
            'started_at' => iso8601($row['started_at']),
            'distance_meters' => (int) (round(((int) $row['live_distance_meters']) / 100) * 100),
            // live | stale (last seen a few minutes ago) | hidden (inside a privacy zone) | waiting (no fix yet)
            'state' => $state,
            'position' => $position,
            'poll_after_ms' => self::POLL_MS,
        ];
    }
}
