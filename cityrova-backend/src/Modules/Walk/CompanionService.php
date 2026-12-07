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
use Cityrova\Support\Cursor;

/**
 * Co-Walking / «Tag Your Crew» (spec §4.3 A, CR-004). The owner tags Walking Buddies they walked
 * with; each one confirms or declines. Nothing about the tag is public until a buddy confirms, and
 * a confirmed companion appears only on the walk's single shared post (WalkPostService).
 */
final class CompanionService
{
    public const MAX_COMPANIONS = 10;
    public const WINDOW_DAYS = 7;

    /** POST /walk-sessions/{id}/companions {user_ids: [...]} */
    public static function tag(int $ownerId, int $sessionId, array $input): array
    {
        $session = WalkSessionService::owned($ownerId, $sessionId);
        self::requireTaggable($session);
        $ids = $input['user_ids'] ?? null;
        if (!is_array($ids) || !$ids) {
            throw new ValidationException(['user_ids' => __('validation.required')]);
        }
        $userIds = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new ValidationException(['user_ids' => __('validation.format')]);
            }
            if ((int) $id !== $ownerId) {
                $userIds[] = (int) $id;
            }
        }
        $userIds = array_values(array_unique($userIds));
        $existing = array_map('intval', array_column(Database::fetchAll(
            'SELECT companion_user_id FROM walk_session_companions WHERE session_id = :s',
            ['s' => $sessionId]
        ), 'companion_user_id'));
        $new = array_values(array_diff($userIds, $existing));
        $active = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM walk_session_companions WHERE session_id = :s AND status <> 'declined'",
            ['s' => $sessionId]
        );
        if ($active + count($new) > self::MAX_COMPANIONS) {
            throw new ValidationException(['user_ids' => __('walks.too_many_companions', ['max' => self::MAX_COMPANIONS])]);
        }
        foreach ($new as $userId) {
            if (GraphService::blockedEither($ownerId, $userId) || !GraphService::areBuddies($ownerId, $userId)
                || !Database::fetchValue("SELECT 1 FROM users WHERE id = :id AND status = 'active'", ['id' => $userId])) {
                throw new ValidationException(['user_ids' => __('walks.not_buddy')]);
            }
        }
        if ($new) {
            RateLimiter::enforce('cowalk-tag:' . $ownerId, 60, 3600);
        }
        foreach ($new as $userId) {
            Database::execute(
                "INSERT IGNORE INTO walk_session_companions (session_id, companion_user_id, status, created_at)
                 VALUES (:s, :u, 'invited', UTC_TIMESTAMP())",
                ['s' => $sessionId, 'u' => $userId]
            );
            NotificationService::notify($userId, 'cowalk_tag', $ownerId, ['session_id' => $sessionId]);
        }
        return self::list($ownerId, $sessionId);
    }

    /** GET /walk-sessions/{id}/companions — the owner's view of everyone tagged and their answer. */
    public static function list(int $ownerId, int $sessionId): array
    {
        WalkSessionService::owned($ownerId, $sessionId);
        $rows = Database::fetchAll(
            "SELECT c.* FROM walk_session_companions c JOIN users u ON u.id = c.companion_user_id AND u.status = 'active'
             WHERE c.session_id = :s" . GraphService::notBlockedSql('c.companion_user_id', $ownerId) . ' ORDER BY c.id',
            ['s' => $sessionId] + GraphService::notBlockedParams($ownerId)
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['companion_user_id'], $rows));
        return array_values(array_filter(array_map(static fn (array $c): ?array => isset($cards[(int) $c['companion_user_id']]) ? [
            'user' => $cards[(int) $c['companion_user_id']],
            'status' => $c['status'],
            'tagged_at' => iso8601($c['created_at']),
            'responded_at' => iso8601($c['responded_at']),
        ] : null, $rows)));
    }

    /** PUT /walk-sessions/{id}/companions/me {decision: accept|decline} — the tagged buddy answers. */
    public static function respond(int $userId, int $sessionId, array $input): array
    {
        $decision = (string) ($input['decision'] ?? '');
        if (!in_array($decision, ['accept', 'decline'], true)) {
            throw new ValidationException(['decision' => __('validation.in')]);
        }
        $row = Database::fetch(
            'SELECT c.*, s.user_id AS owner_id FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
             WHERE c.session_id = :s AND c.companion_user_id = :u',
            ['s' => $sessionId, 'u' => $userId]
        );
        if (!$row || GraphService::blockedEither($userId, (int) $row['owner_id'])) {
            throw HttpException::notFound(__('walks.no_tag'));
        }
        $status = $decision === 'accept' ? 'accepted' : 'declined';
        if ($row['status'] !== $status) {
            if ($status === 'accepted' && !GraphService::areBuddies($userId, (int) $row['owner_id'])) {
                throw HttpException::notFound(__('walks.no_tag'));
            }
            Database::execute(
                'UPDATE walk_session_companions SET status = :st, responded_at = UTC_TIMESTAMP() WHERE id = :id',
                ['st' => $status, 'id' => (int) $row['id']]
            );
            if ($status === 'accepted') {
                NotificationService::notify((int) $row['owner_id'], 'cowalk_accepted', $userId, ['session_id' => $sessionId]);
            }
            WalkPostService::sync($sessionId);
            if ($status === 'accepted') {
                \Cityrova\Modules\Points\PointsService::coWalkAccepted($sessionId, $userId);
            }
        }
        return ['status' => $status, 'post_id' => WalkPostService::postIdFor($sessionId)];
    }

    /** DELETE /walk-sessions/{id}/companions/{userId} — the owner removes a tag. */
    public static function remove(int $ownerId, int $sessionId, int $userId): void
    {
        WalkSessionService::owned($ownerId, $sessionId);
        Database::execute(
            'DELETE FROM walk_session_companions WHERE session_id = :s AND companion_user_id = :u',
            ['s' => $sessionId, 'u' => $userId]
        );
        WalkPostService::sync($sessionId);
    }

    /** GET /me/cowalk-tags — walks other people tagged me in, waiting for my answer by default. */
    public static function myTags(int $userId, string $status, mixed $cursor, mixed $limit): array
    {
        if (!in_array($status, ['invited', 'accepted', 'declined'], true)) {
            throw new ValidationException(['status' => __('validation.in')]);
        }
        $limit = Cursor::limit($limit, 20, 50);
        $rows = Database::fetchAll(
            "SELECT c.id, c.session_id, c.status, c.created_at, s.user_id AS owner_id, s.started_at, s.status AS walk_status,
                    s.distance_meters, s.active_duration_seconds
             FROM walk_session_companions c
             JOIN walking_sessions s ON s.id = c.session_id
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             WHERE c.companion_user_id = :u AND c.status = :st AND c.id < :c"
            . GraphService::notBlockedSql('s.user_id', $userId) .
            ' ORDER BY c.id DESC LIMIT ' . ($limit + 1),
            ['u' => $userId, 'st' => $status, 'c' => Cursor::decode($cursor)] + GraphService::notBlockedParams($userId)
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['owner_id'], $rows));
        $items = array_map(static fn (array $r): array => [
            'session_id' => (int) $r['session_id'],
            'owner' => $cards[(int) $r['owner_id']] ?? UserCards::unknown((int) $r['owner_id']),
            'status' => $r['status'],
            'started_at' => iso8601($r['started_at']),
            // Stats only once the walk is processed; never a route or a place.
            'distance_meters' => $r['walk_status'] === 'completed' ? (int) $r['distance_meters'] : null,
            'duration_seconds' => $r['walk_status'] === 'completed' ? (int) $r['active_duration_seconds'] : null,
            'tagged_at' => iso8601($r['created_at']),
        ], $rows);
        return [$items, $next];
    }

    /**
     * GET /walk-sessions/{id}/companions/suggestions — buddies who were going to a group walk that
     * overlaps this walk in time, with the owner also going.
     */
    public static function suggestions(int $ownerId, int $sessionId): array
    {
        $session = WalkSessionService::owned($ownerId, $sessionId);
        $end = $session['finished_at'] ?? now_utc();
        $rows = Database::fetchAll(
            "SELECT DISTINCT p2.user_id, e.title
             FROM walk_event_participants p1
             JOIN walk_events e ON e.id = p1.event_id AND e.status IN ('scheduled','completed')
             JOIN walk_event_participants p2 ON p2.event_id = e.id AND p2.status = 'going' AND p2.user_id <> :o1
             WHERE p1.user_id = :o2 AND p1.status = 'going'
               AND e.starts_at <= :end AND e.ends_at >= :start
               AND p2.user_id NOT IN (SELECT companion_user_id FROM walk_session_companions WHERE session_id = :s)
               AND EXISTS (SELECT 1 FROM user_follows f1 WHERE f1.follower_user_id = :o3 AND f1.followed_user_id = p2.user_id AND f1.status = 'accepted')
               AND EXISTS (SELECT 1 FROM user_follows f2 WHERE f2.follower_user_id = p2.user_id AND f2.followed_user_id = :o4 AND f2.status = 'accepted')"
            . GraphService::notBlockedSql('p2.user_id', $ownerId) . ' LIMIT 20',
            [
                'o1' => $ownerId, 'o2' => $ownerId, 'o3' => $ownerId, 'o4' => $ownerId, 's' => $sessionId,
                'start' => $session['started_at'], 'end' => $end,
            ] + GraphService::notBlockedParams($ownerId)
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            if (isset($cards[$id]) && !isset($out[$id])) {
                $out[$id] = ['user' => $cards[$id], 'walk_event_title' => $r['title']];
            }
        }
        return array_values($out);
    }

    /** Blocking: tags between the two people go away in both directions. */
    public static function forgetBetween(int $a, int $b): void
    {
        $sessions = array_map('intval', array_column(Database::fetchAll(
            'SELECT c.session_id FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
             WHERE (s.user_id = :a AND c.companion_user_id = :b) OR (s.user_id = :b2 AND c.companion_user_id = :a2)',
            ['a' => $a, 'b' => $b, 'b2' => $b, 'a2' => $a]
        ), 'session_id'));
        if (!$sessions) {
            return;
        }
        Database::execute(
            'DELETE c FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
             WHERE (s.user_id = :a AND c.companion_user_id = :b) OR (s.user_id = :b2 AND c.companion_user_id = :a2)',
            ['a' => $a, 'b' => $b, 'b2' => $b, 'a2' => $a]
        );
        foreach (array_unique($sessions) as $sessionId) {
            WalkPostService::sync($sessionId);
        }
    }

    private static function requireTaggable(array $session): void
    {
        if (in_array($session['status'], ['cancelled', 'failed'], true)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        if ($session['status'] === 'completed' && $session['validation_status'] !== 'valid') {
            throw new HttpException(422, 'WALK_NOT_SHAREABLE', __('walks.not_shareable'));
        }
        if ($session['finished_at'] !== null && strtotime($session['finished_at'] . ' UTC') < time() - self::WINDOW_DAYS * 86400) {
            throw new HttpException(409, 'TAG_WINDOW_CLOSED', __('walks.tag_window'));
        }
    }
}
