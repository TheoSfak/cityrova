<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * Live Cheers (spec §4.3 E, CR-005): when a walker opts in, their Walking Buddies see
 * "X is walking now (2.3 km)" and can send a cheer. No position of any kind is ever part of this:
 * the banner carries a name, a rounded distance and the walk's start time only.
 */
final class CheerService
{
    public const TYPES = ['bravo', 'clap', 'fire', 'heart'];
    /** A recording walk with no upload for this long no longer shows as live. */
    public const LIVE_MINUTES = 20;
    public const MIN_GAP_SECONDS = 30;
    public const MAX_PER_SENDER = 30;

    /** GET /live-walks — buddies walking right now with cheers on. */
    public static function liveWalks(int $viewerId): array
    {
        $rows = Database::fetchAll(
            "SELECT s.id, s.user_id, s.status, s.started_at, s.live_distance_meters, s.cheer_count
             FROM walking_sessions s
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             WHERE s.status IN ('recording','paused') AND s.live_cheers_enabled = 1
               AND s.last_activity_at >= UTC_TIMESTAMP() - INTERVAL " . self::LIVE_MINUTES . " MINUTE
               AND EXISTS (SELECT 1 FROM user_follows f1 WHERE f1.follower_user_id = :v1 AND f1.followed_user_id = s.user_id AND f1.status = 'accepted')
               AND EXISTS (SELECT 1 FROM user_follows f2 WHERE f2.follower_user_id = s.user_id AND f2.followed_user_id = :v2 AND f2.status = 'accepted')"
            . GraphService::notBlockedSql('s.user_id', $viewerId) .
            ' ORDER BY s.started_at DESC LIMIT 50',
            ['v1' => $viewerId, 'v2' => $viewerId] + GraphService::notBlockedParams($viewerId)
        );
        if (!$rows) {
            return [];
        }
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        [$in, $params] = Database::in(array_map(static fn ($r) => (int) $r['id'], $rows), 'lw');
        $mine = [];
        foreach (Database::fetchAll(
            "SELECT session_id, COUNT(*) AS n, MAX(created_at) AS last FROM walk_cheers
             WHERE sender_user_id = :v AND session_id IN ({$in}) GROUP BY session_id",
            $params + ['v' => $viewerId]
        ) as $c) {
            $mine[(int) $c['session_id']] = $c;
        }
        return array_map(static function (array $s) use ($cards, $mine): array {
            $id = (int) $s['id'];
            $last = isset($mine[$id]) ? strtotime($mine[$id]['last'] . ' UTC') : 0;
            $sent = (int) ($mine[$id]['n'] ?? 0);
            return [
                'session_id' => $id,
                'walker' => $cards[(int) $s['user_id']] ?? UserCards::unknown((int) $s['user_id']),
                'state' => $s['status'] === 'paused' ? 'paused' : 'walking',
                'started_at' => iso8601($s['started_at']),
                // Rounded to 100 m: enough for "2.3 km", too coarse to follow anyone along a street.
                'distance_meters' => (int) (round(((int) $s['live_distance_meters']) / 100) * 100),
                'cheer_count' => (int) $s['cheer_count'],
                'my_cheers' => $sent,
                'can_cheer' => $sent < self::MAX_PER_SENDER && time() - $last >= self::MIN_GAP_SECONDS,
            ];
        }, $rows);
    }

    /** POST /walk-sessions/{id}/cheers */
    public static function cheer(int $senderId, int $sessionId, array $input): array
    {
        $type = (string) ($input['type'] ?? 'bravo');
        if (!in_array($type, self::TYPES, true)) {
            throw new ValidationException(['type' => __('validation.in')]);
        }
        $session = WalkSessionService::find($sessionId);
        // Strangers, blocked users and the walker themself cannot tell a walk exists.
        if (!$session || (int) $session['user_id'] === $senderId
            || GraphService::blockedEither($senderId, (int) $session['user_id'])
            || !GraphService::areBuddies($senderId, (int) $session['user_id'])) {
            throw HttpException::notFound();
        }
        if (!self::isLive($session)) {
            throw new HttpException(409, 'WALK_NOT_LIVE', __('walks.not_live'));
        }
        $mine = Database::fetch(
            'SELECT COUNT(*) AS n, MAX(created_at) AS last FROM walk_cheers WHERE session_id = :s AND sender_user_id = :u',
            ['s' => $sessionId, 'u' => $senderId]
        );
        if ((int) $mine['n'] >= self::MAX_PER_SENDER) {
            throw new HttpException(429, 'CHEER_LIMIT', __('walks.cheer_limit'));
        }
        if ($mine['last'] !== null && time() - strtotime($mine['last'] . ' UTC') < self::MIN_GAP_SECONDS) {
            throw new HttpException(429, 'CHEER_TOO_SOON', __('walks.cheer_too_soon'));
        }
        RateLimiter::enforce('cheer:' . $senderId, 120, 3600);
        Database::transaction(static function () use ($sessionId, $senderId, $type): void {
            Database::insert(
                'INSERT INTO walk_cheers (session_id, sender_user_id, cheer_type, created_at) VALUES (:s, :u, :t, UTC_TIMESTAMP())',
                ['s' => $sessionId, 'u' => $senderId, 't' => $type]
            );
            Database::execute('UPDATE walking_sessions SET cheer_count = cheer_count + 1 WHERE id = :id', ['id' => $sessionId]);
        });
        // Discreet: one unread notification per buddy and walk, however many cheers they send.
        $unread = Database::fetchValue(
            "SELECT 1 FROM notifications WHERE user_id = :u AND event_type = 'walk_cheer' AND actor_user_id = :a
               AND read_at IS NULL AND JSON_VALUE(payload_json, '$.session_id') = :s LIMIT 1",
            ['u' => (int) $session['user_id'], 'a' => $senderId, 's' => (string) $sessionId]
        );
        if (!$unread) {
            NotificationService::notify((int) $session['user_id'], 'walk_cheer', $senderId, ['session_id' => $sessionId, 'cheer_type' => $type]);
        }
        // The sender's cheers count now; the walker's own count once the walk is processed (no badges mid-walk).
        AchievementService::check($senderId);
        return ['sent' => true, 'cheer_count' => (int) Database::fetchValue('SELECT cheer_count FROM walking_sessions WHERE id = :id', ['id' => $sessionId])];
    }

    /** PATCH /walk-sessions/{id} {live_cheers_enabled} — switch the banner on or off mid-walk. */
    public static function setLive(int $userId, int $sessionId, array $input): array
    {
        $session = WalkSessionService::owned($userId, $sessionId);
        if (!array_key_exists('live_cheers_enabled', $input)) {
            return WalkSessionService::toApi($session);
        }
        $enabled = in_array($input['live_cheers_enabled'], [true, 1, '1', 'true'], true);
        if (!in_array($session['status'], ['recording', 'paused'], true)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        if ($enabled && !(int) Database::fetchValue('SELECT allow_live_cheers FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId])) {
            throw new HttpException(422, 'CHEERS_DISABLED', __('walks.cheers_disabled'));
        }
        Database::execute(
            'UPDATE walking_sessions SET live_cheers_enabled = :e, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['e' => $enabled ? 1 : 0, 'id' => $sessionId]
        );
        return WalkSessionService::toApi(WalkSessionService::find($sessionId));
    }

    /** The latest cheers on the walker's own walk (sender, type, time), blocked senders left out. */
    public static function recent(int $ownerId, int $sessionId, int $limit = 20): array
    {
        $rows = Database::fetchAll(
            'SELECT c.sender_user_id, c.cheer_type, c.created_at FROM walk_cheers c
             WHERE c.session_id = :s' . GraphService::notBlockedSql('c.sender_user_id', $ownerId) .
            ' ORDER BY c.id DESC LIMIT ' . max(1, min(50, $limit)),
            ['s' => $sessionId] + GraphService::notBlockedParams($ownerId)
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['sender_user_id'], $rows));
        return array_map(static fn (array $c): array => [
            'sender' => $cards[(int) $c['sender_user_id']] ?? UserCards::unknown((int) $c['sender_user_id']),
            'type' => $c['cheer_type'],
            'created_at' => iso8601($c['created_at']),
        ], $rows);
    }

    public static function isLive(array $session): bool
    {
        return in_array($session['status'], ['recording', 'paused'], true)
            && (int) $session['live_cheers_enabled'] === 1
            && strtotime($session['last_activity_at'] . ' UTC') >= time() - self::LIVE_MINUTES * 60;
    }
}
