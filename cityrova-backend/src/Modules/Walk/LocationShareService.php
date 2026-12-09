<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Ping\PingService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * "Show where I am" outside a recorded walk (Stage B). Two kinds of share, both off until the person
 * turns them on, and both ending on their own:
 *  - to friends: chosen Walking Buddies, for 15 minutes to 12 hours;
 *  - to meet up: the other people of a walk invite, for an hour, or until the two are within 40 m.
 *
 * Privacy rules (the same as for a shared walk):
 *  - the phone sends its position only while it shares with someone, and only one position per person is
 *    kept: it is overwritten each time and deleted once the person shares with nobody;
 *  - viewers get it rounded to 4 decimals (~11 m), never a line, and nothing inside a privacy zone;
 *  - a recorded walk's latest point is used too, when it is newer, so a share keeps going while walking;
 *  - shares end when the owner stops them, the viewer hides them, the time runs out, the invite closes,
 *    either person blocks the other, or they stop being buddies (no position is shown from then on).
 */
final class LocationShareService
{
    public const MAX_VIEWERS = 10;
    public const MIN_MINUTES = 15;
    public const MAX_MINUTES = 720;
    public const MEET_MINUTES = 60;
    /** Two people sharing in the same invite and this close have met: their meet-up shares end. */
    public const MEET_RADIUS_M = 40;
    /** How often the phone sends its position while sharing, and viewers ask for it. */
    public const UPLOAD_MS = 10000;
    public const POLL_MS = 10000;
    private const STALE_SECONDS = 180;
    private const MAX_ACCURACY_M = 75;

    // ------------------------------------------------------------------ the owner

    /** GET /location-shares — what I am sharing now. */
    public static function mine(int $ownerId): array
    {
        $rows = Database::fetchAll(
            'SELECT viewer_user_id, ping_id, created_at, expires_at, last_viewed_at FROM location_shares
             WHERE owner_user_id = :o AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY id',
            ['o' => $ownerId]
        );
        $friends = array_values(array_filter($rows, static fn ($r) => $r['ping_id'] === null));
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['viewer_user_id'], $friends));
        $pings = [];
        foreach ($rows as $r) {
            if ($r['ping_id'] !== null) {
                $pings[(int) $r['ping_id']] = ['ping_id' => (int) $r['ping_id'], 'expires_at' => iso8601($r['expires_at'])];
            }
        }
        return [
            'sharing' => $rows !== [],
            'friends' => $friends ? [
                'expires_at' => iso8601(max(array_column($friends, 'expires_at'))),
                'viewers' => array_map(static fn (array $r): array => [
                    'user' => $cards[(int) $r['viewer_user_id']] ?? UserCards::unknown((int) $r['viewer_user_id']),
                    'since' => iso8601($r['created_at']),
                    'last_viewed_at' => iso8601($r['last_viewed_at']),
                ], $friends),
            ] : null,
            'pings' => array_values($pings),
            'upload_every_ms' => self::UPLOAD_MS,
        ];
    }

    /** PUT /location-shares {viewer_ids:[…], minutes} — the full list of friends; [] stops sharing with friends. */
    public static function shareWithFriends(int $ownerId, array $input): array
    {
        $ids = $input['viewer_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > self::MAX_VIEWERS
            || array_filter($ids, static fn ($v) => !is_int($v) && !(is_string($v) && ctype_digit($v))) !== []) {
            throw new ValidationException(['viewer_ids' => __('live.viewers_invalid', ['max' => self::MAX_VIEWERS])]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $minutes = $input['minutes'] ?? 60;
        if ($ids !== [] && (!is_int($minutes) || $minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES)) {
            throw new ValidationException(['minutes' => __('location.minutes_invalid')]);
        }
        foreach ($ids as $viewerId) {
            if ($viewerId === $ownerId || !GraphService::areBuddies($ownerId, $viewerId) || GraphService::blockedEither($ownerId, $viewerId)) {
                throw new ValidationException(['viewer_ids' => __('live.buddies_only')]);
            }
        }
        RateLimiter::enforce('location-share:' . $ownerId, 30, 3600);

        $current = array_map('intval', array_column(Database::fetchAll(
            'SELECT viewer_user_id FROM location_shares
             WHERE owner_user_id = :o AND ping_id IS NULL AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            ['o' => $ownerId]
        ), 'viewer_user_id'));
        $added = array_values(array_diff($ids, $current));
        $removed = array_values(array_diff($current, $ids));
        $kept = array_values(array_intersect($current, $ids));
        Database::transaction(static function () use ($ownerId, $added, $removed, $kept, $minutes): void {
            foreach ($removed as $viewerId) {
                self::end('owner_user_id = :o AND viewer_user_id = :v AND ping_id IS NULL', ['o' => $ownerId, 'v' => $viewerId], 'stopped');
            }
            foreach ($kept as $viewerId) {
                Database::execute(
                    'UPDATE location_shares SET expires_at = UTC_TIMESTAMP() + INTERVAL :m MINUTE
                     WHERE owner_user_id = :o AND viewer_user_id = :v AND ping_id IS NULL AND ended_at IS NULL',
                    ['m' => $minutes, 'o' => $ownerId, 'v' => $viewerId]
                );
            }
            foreach ($added as $viewerId) {
                Database::execute(
                    'INSERT INTO location_shares (owner_user_id, viewer_user_id, ping_id, created_at, expires_at)
                     VALUES (:o, :v, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL :m MINUTE)',
                    ['o' => $ownerId, 'v' => $viewerId, 'm' => $minutes]
                );
            }
        });
        foreach ($added as $viewerId) {
            NotificationService::notify($viewerId, 'location_shared', $ownerId, ['minutes' => $minutes]);
        }
        self::forgetIfIdle($ownerId);
        return self::mine($ownerId);
    }

    /** DELETE /location-shares — stop every share at once (friends and meet-ups). */
    public static function stopAll(int $ownerId): array
    {
        self::end('owner_user_id = :o', ['o' => $ownerId], 'stopped');
        self::forgetIfIdle($ownerId);
        return self::mine($ownerId);
    }

    /**
     * POST /me/position {lat, lng, accuracy} — the phone's position while it shares. Kept only while the
     * person shares with someone; otherwise nothing is stored and the answer tells the phone to stop.
     */
    public static function report(int $ownerId, array $input): array
    {
        $lat = $input['lat'] ?? null;
        $lng = $input['lng'] ?? null;
        $acc = $input['accuracy'] ?? null;
        $errors = [];
        if (!is_int($lat) && !is_float($lat) || $lat < -90 || $lat > 90) {
            $errors['lat'] = __('validation.format');
        }
        if (!is_int($lng) && !is_float($lng) || $lng < -180 || $lng > 180) {
            $errors['lng'] = __('validation.format');
        }
        if ($acc !== null && (!is_int($acc) && !is_float($acc) || $acc < 0)) {
            $errors['accuracy'] = __('validation.format');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        RateLimiter::enforce('position:' . $ownerId, 30, 60);
        if (!self::isSharing($ownerId)) {
            self::forgetIfIdle($ownerId);
            return ['sharing' => false, 'met_with' => []];
        }
        Database::execute(
            'INSERT INTO user_positions (user_id, latitude, longitude, accuracy_m, recorded_at)
             VALUES (:u, :la, :ln, :a, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE latitude = VALUES(latitude), longitude = VALUES(longitude),
                 accuracy_m = VALUES(accuracy_m), recorded_at = VALUES(recorded_at)',
            ['u' => $ownerId, 'la' => (float) $lat, 'ln' => (float) $lng, 'a' => $acc === null ? null : min(65535, (int) round((float) $acc))]
        );
        $met = self::checkMet($ownerId, (float) $lat, (float) $lng, $acc === null ? null : (float) $acc);
        return [
            'sharing' => self::isSharing($ownerId),
            'met_with' => array_values(UserCards::load($met)),
            'upload_every_ms' => self::UPLOAD_MS,
        ];
    }

    // ------------------------------------------------------------------ the viewer

    /** GET /shared-locations — friends showing me where they are now (not meet-ups, which live in their invite). */
    public static function index(int $viewerId): array
    {
        $rows = self::visible($viewerId, 'l.ping_id IS NULL');
        if ($rows) {
            Database::execute(
                'UPDATE location_shares SET last_viewed_at = UTC_TIMESTAMP()
                 WHERE viewer_user_id = :v AND ping_id IS NULL AND ended_at IS NULL',
                ['v' => $viewerId]
            );
        }
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $owner = (int) $r['owner_user_id'];
            if (isset($seen[$owner])) {
                continue;
            }
            $seen[$owner] = true;
            $out[] = self::present($r);
        }
        return $out;
    }

    /** DELETE /shared-locations/{userId} — the viewer hides this friend's share. */
    public static function dismiss(int $viewerId, int $ownerId): void
    {
        self::end('owner_user_id = :o AND viewer_user_id = :v AND ping_id IS NULL', ['o' => $ownerId, 'v' => $viewerId], 'dismissed');
        self::forgetIfIdle($ownerId);
    }

    // ------------------------------------------------------------------ meeting up in a walk invite

    /** GET /pings/{id}/meet — who of this invite shows me where they are, and whether I show them. */
    public static function meet(int $viewerId, int $pingId): array
    {
        [$ping, $open, $people] = PingService::meetContext($viewerId, $pingId);
        $others = array_values(array_diff($people, [$viewerId]));
        $mine = Database::fetch(
            'SELECT MAX(expires_at) AS until FROM location_shares
             WHERE owner_user_id = :o AND ping_id = :p AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            ['o' => $viewerId, 'p' => $pingId]
        );
        $sharing = $open && $mine && $mine['until'] !== null;
        // People who answered after I started sharing are added quietly.
        if ($sharing && $others) {
            self::shareInPing($viewerId, $pingId, $others, (string) $mine['until'], false);
        }
        $rows = $others ? self::visible($viewerId, 'l.ping_id = :pid', ['pid' => $pingId]) : [];
        $rows = array_values(array_filter($rows, static fn ($r) => in_array((int) $r['owner_user_id'], $others, true)));
        if ($rows) {
            Database::execute(
                'UPDATE location_shares SET last_viewed_at = UTC_TIMESTAMP() WHERE viewer_user_id = :v AND ping_id = :p AND ended_at IS NULL',
                ['v' => $viewerId, 'p' => $pingId]
            );
        }
        $metIds = array_map('intval', array_column(Database::fetchAll(
            "SELECT DISTINCT IF(owner_user_id = :v1, viewer_user_id, owner_user_id) AS other FROM location_shares
             WHERE ping_id = :p AND ended_reason = 'met' AND (owner_user_id = :v2 OR viewer_user_id = :v3)",
            ['p' => $pingId, 'v1' => $viewerId, 'v2' => $viewerId, 'v3' => $viewerId]
        ), 'other'));
        return [
            'ping_id' => $pingId,
            'open' => $open,
            'can_share' => $open && self::meetRecipients($viewerId, $others) !== [],
            'sharing' => $sharing,
            'expires_at' => $sharing ? iso8601($mine['until']) : null,
            'people' => array_map(static fn (array $r): array => self::present($r), $rows),
            'met_with' => array_values(UserCards::load(array_values(array_intersect($metIds, $others)))),
            'meet_radius_m' => self::MEET_RADIUS_M,
            'poll_after_ms' => self::POLL_MS,
        ];
    }

    /** POST /pings/{id}/meet — show the invite's other people where I am, for an hour or until we meet. */
    public static function startMeet(int $viewerId, int $pingId): array
    {
        [$ping, $open, $people] = PingService::meetContext($viewerId, $pingId);
        if (!$open) {
            throw new HttpException(409, 'PING_CLOSED', __('pings.closed'));
        }
        $recipients = self::meetRecipients($viewerId, array_values(array_diff($people, [$viewerId])));
        if (!$recipients) {
            throw new HttpException(409, 'MEET_NOBODY', __('location.meet_nobody'));
        }
        RateLimiter::enforce('location-meet:' . $viewerId, 20, 3600);
        $until = gmdate('Y-m-d H:i:s', time() + self::MEET_MINUTES * 60);
        $added = self::shareInPing($viewerId, $pingId, $recipients, $until, true);
        foreach ($added as $id) {
            NotificationService::notify($id, 'location_shared', $viewerId, ['ping_id' => $pingId]);
        }
        return self::meet($viewerId, $pingId);
    }

    /** DELETE /pings/{id}/meet — stop showing this invite's people where I am. */
    public static function stopMeet(int $viewerId, int $pingId): array
    {
        PingService::meetContext($viewerId, $pingId);
        self::end('owner_user_id = :o AND ping_id = :p', ['o' => $viewerId, 'p' => $pingId], 'stopped');
        self::forgetIfIdle($viewerId);
        return self::meet($viewerId, $pingId);
    }

    // ------------------------------------------------------------------ endings

    /** The invite was cancelled or ended. */
    public static function endForPing(int $pingId): void
    {
        $owners = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT owner_user_id FROM location_shares WHERE ping_id = :p AND ended_at IS NULL',
            ['p' => $pingId]
        ), 'owner_user_id'));
        self::end('ping_id = :p', ['p' => $pingId], 'ping_closed');
        foreach ($owners as $o) {
            self::forgetIfIdle($o);
        }
    }

    /** Someone took back their answer to an invite: shares between them and its people end. */
    public static function endForPingUser(int $pingId, int $userId): void
    {
        self::end('ping_id = :p AND (owner_user_id = :u1 OR viewer_user_id = :u2)', ['p' => $pingId, 'u1' => $userId, 'u2' => $userId], 'stopped');
        self::forgetIfIdle($userId);
    }

    /** A block either way ends every share between the two people. */
    public static function endBetween(int $a, int $b): void
    {
        self::end(
            '((owner_user_id = :a1 AND viewer_user_id = :b1) OR (owner_user_id = :b2 AND viewer_user_id = :a2))',
            ['a1' => $a, 'b1' => $b, 'b2' => $b, 'a2' => $a],
            'blocked'
        );
        self::forgetIfIdle($a);
        self::forgetIfIdle($b);
    }

    /** Account deletion. */
    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM location_shares WHERE owner_user_id = :u1 OR viewer_user_id = :u2', ['u1' => $userId, 'u2' => $userId]);
        Database::execute('DELETE FROM user_positions WHERE user_id = :u', ['u' => $userId]);
    }

    /** Worker housekeeping: end shares whose time or invite is over, and forget positions nobody may see. */
    public static function housekeeping(): void
    {
        Database::execute(
            "UPDATE location_shares SET ended_at = expires_at, ended_reason = 'expired'
             WHERE ended_at IS NULL AND expires_at <= UTC_TIMESTAMP()"
        );
        Database::execute(
            "UPDATE location_shares l JOIN walk_pings p ON p.id = l.ping_id
             SET l.ended_at = UTC_TIMESTAMP(), l.ended_reason = 'ping_closed'
             WHERE l.ended_at IS NULL AND (p.status <> 'active' OR p.expires_at <= UTC_TIMESTAMP())"
        );
        Database::execute(
            'DELETE FROM user_positions WHERE NOT EXISTS (
                SELECT 1 FROM location_shares l WHERE l.owner_user_id = user_positions.user_id
                  AND l.ended_at IS NULL AND l.expires_at > UTC_TIMESTAMP())'
        );
        Database::execute('DELETE FROM location_shares WHERE ended_at IS NOT NULL AND ended_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
    }

    // ------------------------------------------------------------------ internals

    private static function isSharing(int $ownerId): bool
    {
        return (bool) Database::fetchValue(
            'SELECT 1 FROM location_shares WHERE owner_user_id = :o AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1',
            ['o' => $ownerId]
        );
    }

    /** Deletes the stored position of someone who no longer shares with anyone. */
    private static function forgetIfIdle(int $userId): void
    {
        if (!self::isSharing($userId)) {
            Database::execute('DELETE FROM user_positions WHERE user_id = :u', ['u' => $userId]);
        }
    }

    private static function end(string $where, array $params, string $reason): void
    {
        Database::execute(
            "UPDATE location_shares SET ended_at = UTC_TIMESTAMP(), ended_reason = :why WHERE ended_at IS NULL AND {$where}",
            $params + ['why' => $reason]
        );
    }

    /** Of the invite's other people, those I may show where I am: current buddies, not blocked either way. */
    private static function meetRecipients(int $viewerId, array $others): array
    {
        return array_values(array_filter($others, static fn (int $id): bool =>
            GraphService::areBuddies($viewerId, $id) && !GraphService::blockedEither($viewerId, $id)
            && (bool) Database::fetchValue("SELECT 1 FROM users WHERE id = :u AND status = 'active'", ['u' => $id])));
    }

    /** Opens (or extends to $until) shares from me to these people in the invite; returns those newly added. */
    private static function shareInPing(int $ownerId, int $pingId, array $recipients, string $until, bool $extend): array
    {
        $recipients = self::meetRecipients($ownerId, $recipients);
        $current = array_map('intval', array_column(Database::fetchAll(
            'SELECT viewer_user_id FROM location_shares
             WHERE owner_user_id = :o AND ping_id = :p AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            ['o' => $ownerId, 'p' => $pingId]
        ), 'viewer_user_id'));
        // Someone I already met is not shared with again in the same invite unless I start over.
        $met = $extend ? [] : array_map('intval', array_column(Database::fetchAll(
            "SELECT viewer_user_id FROM location_shares WHERE owner_user_id = :o AND ping_id = :p AND ended_reason IN ('met','stopped','dismissed')",
            ['o' => $ownerId, 'p' => $pingId]
        ), 'viewer_user_id'));
        $added = array_values(array_diff($recipients, $current, $met));
        foreach ($added as $viewerId) {
            Database::execute(
                'INSERT INTO location_shares (owner_user_id, viewer_user_id, ping_id, created_at, expires_at)
                 VALUES (:o, :v, :p, UTC_TIMESTAMP(), :until)',
                ['o' => $ownerId, 'v' => $viewerId, 'p' => $pingId, 'until' => $until]
            );
        }
        if ($extend && $current) {
            Database::execute(
                'UPDATE location_shares SET expires_at = :until WHERE owner_user_id = :o AND ping_id = :p AND ended_at IS NULL',
                ['until' => $until, 'o' => $ownerId, 'p' => $pingId]
            );
        }
        return $added;
    }

    /**
     * After a new position: someone sharing with me in the same invite, whose position is fresh, accurate
     * and within MEET_RADIUS_M of mine, has met me. Both directions of that meet-up share end.
     */
    private static function checkMet(int $ownerId, float $lat, float $lng, ?float $acc): array
    {
        if ($acc !== null && $acc > 50) {
            return [];
        }
        $rows = Database::fetchAll(
            'SELECT DISTINCT l.ping_id, l.owner_user_id AS other, up.latitude, up.longitude, up.accuracy_m
             FROM location_shares l
             JOIN location_shares mine ON mine.ping_id = l.ping_id AND mine.owner_user_id = :o1 AND mine.viewer_user_id = l.owner_user_id
                  AND mine.ended_at IS NULL AND mine.expires_at > UTC_TIMESTAMP()
             JOIN user_positions up ON up.user_id = l.owner_user_id AND up.recorded_at >= UTC_TIMESTAMP() - INTERVAL 2 MINUTE
             WHERE l.viewer_user_id = :o2 AND l.ping_id IS NOT NULL AND l.ended_at IS NULL AND l.expires_at > UTC_TIMESTAMP()',
            ['o1' => $ownerId, 'o2' => $ownerId]
        );
        $met = [];
        foreach ($rows as $r) {
            if ($r['accuracy_m'] !== null && (int) $r['accuracy_m'] > 50) {
                continue;
            }
            if (Geo::distance($lat, $lng, (float) $r['latitude'], (float) $r['longitude']) > self::MEET_RADIUS_M) {
                continue;
            }
            $other = (int) $r['other'];
            self::end(
                'ping_id = :p AND ((owner_user_id = :a1 AND viewer_user_id = :b1) OR (owner_user_id = :b2 AND viewer_user_id = :a2))',
                ['p' => (int) $r['ping_id'], 'a1' => $ownerId, 'b1' => $other, 'b2' => $other, 'a2' => $ownerId],
                'met'
            );
            $met[] = $other;
            self::forgetIfIdle($other);
        }
        if ($met) {
            self::forgetIfIdle($ownerId);
        }
        return array_values(array_unique($met));
    }

    /** Active shares to the viewer whose owner is still an active buddy and not blocked either way. */
    private static function visible(int $viewerId, string $extraWhere, array $extraParams = []): array
    {
        return Database::fetchAll(
            "SELECT l.owner_user_id, l.ping_id, l.created_at, l.expires_at
             FROM location_shares l
             JOIN users u ON u.id = l.owner_user_id AND u.status = 'active'
             WHERE l.viewer_user_id = :v AND l.ended_at IS NULL AND l.expires_at > UTC_TIMESTAMP() AND {$extraWhere}
               AND EXISTS (SELECT 1 FROM user_follows f1 WHERE f1.follower_user_id = :v1 AND f1.followed_user_id = l.owner_user_id AND f1.status = 'accepted')
               AND EXISTS (SELECT 1 FROM user_follows f2 WHERE f2.follower_user_id = l.owner_user_id AND f2.followed_user_id = :v2 AND f2.status = 'accepted')"
            . GraphService::notBlockedSql('l.owner_user_id', $viewerId) .
            ' ORDER BY l.created_at DESC LIMIT 50',
            ['v' => $viewerId, 'v1' => $viewerId, 'v2' => $viewerId] + $extraParams + GraphService::notBlockedParams($viewerId)
        );
    }

    /** The owner's freshest position: the one the phone sent, or the latest point of a walk being recorded. */
    private static function latest(int $ownerId): ?array
    {
        $best = Database::fetch(
            'SELECT latitude, longitude, accuracy_m, recorded_at FROM user_positions WHERE user_id = :u',
            ['u' => $ownerId]
        );
        if ($best && $best['accuracy_m'] !== null && (int) $best['accuracy_m'] > self::MAX_ACCURACY_M) {
            $best = null;
        }
        $walk = Database::fetch(
            "SELECT p.latitude, p.longitude, p.horizontal_accuracy_m AS accuracy_m, p.recorded_at
             FROM walking_sessions s
             JOIN walking_points p ON p.session_id = s.id
             WHERE s.user_id = :u AND s.status IN ('recording','paused')
               AND s.last_activity_at >= UTC_TIMESTAMP() - INTERVAL " . CheerService::LIVE_MINUTES . ' MINUTE
               AND (p.horizontal_accuracy_m IS NULL OR p.horizontal_accuracy_m <= :acc)
             ORDER BY p.recorded_at DESC, p.sequence_number DESC LIMIT 1',
            ['u' => $ownerId, 'acc' => self::MAX_ACCURACY_M]
        );
        if ($walk && (!$best || strtotime($walk['recorded_at'] . ' UTC') > strtotime($best['recorded_at'] . ' UTC'))) {
            $best = $walk;
        }
        return $best ?: null;
    }

    private static function present(array $row): array
    {
        $ownerId = (int) $row['owner_user_id'];
        $point = self::latest($ownerId);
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
        $walking = (bool) Database::fetchValue(
            "SELECT 1 FROM walking_sessions WHERE user_id = :u AND status = 'recording'
               AND last_activity_at >= UTC_TIMESTAMP() - INTERVAL " . CheerService::LIVE_MINUTES . ' MINUTE LIMIT 1',
            ['u' => $ownerId]
        );
        return [
            'user' => UserCards::one($ownerId) ?? UserCards::unknown($ownerId),
            'ping_id' => $row['ping_id'] === null ? null : (int) $row['ping_id'],
            'since' => iso8601($row['created_at']),
            'expires_at' => iso8601($row['expires_at']),
            'walking' => $walking,
            // live | stale (last seen a few minutes ago) | hidden (inside a privacy zone) | waiting (nothing sent yet)
            'state' => $state,
            'position' => $position,
        ];
    }
}
