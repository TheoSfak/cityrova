<?php

declare(strict_types=1);

namespace Cityrova\Modules\Moderation;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Auth\TokenService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\RouteService;

/**
 * User reports and the moderation actions taken on them. Content with several open reports
 * from different people is flagged automatically so it rises to the top of the queue.
 */
final class ReportService
{
    public const TARGETS = ['user', 'post', 'comment', 'club', 'ping', 'ping_message', 'route', 'event', 'event_message', 'dm_message', 'challenge', 'tour'];
    public const REASONS = ['spam', 'harassment', 'hate', 'violence', 'nudity', 'unsafe_location', 'impersonation', 'underage', 'other'];
    public const AUTO_FLAG_THRESHOLD = 3;

    public static function create(int $reporterId, array $input): array
    {
        $data = Validator::validate($input, [
            'target_type' => 'required|in:' . implode(',', self::TARGETS),
            'target_id' => 'required|int',
            'reason' => 'required|in:' . implode(',', self::REASONS),
            'details' => 'nullable|string|max:1000',
        ]);
        $targetUserId = self::resolveTarget($reporterId, $data['target_type'], $data['target_id']);
        if ($targetUserId === $reporterId) {
            throw new ValidationException(['target_id' => __('reports.own_content')]);
        }
        $existing = Database::fetchValue(
            'SELECT id FROM user_reports WHERE reporter_user_id = :r AND target_type = :t AND target_id = :i AND status = \'open\'',
            ['r' => $reporterId, 't' => $data['target_type'], 'i' => $data['target_id']]
        );
        if ($existing === null) {
            RateLimiter::enforce('report:' . $reporterId, 20, 3600);
            // The text as it is now, so an edit or delete afterwards cannot hide it from moderators.
            $snapshot = self::contentRow($data['target_type'], $data['target_id'])['text'] ?? null;
            $existing = Database::insert(
                'INSERT INTO user_reports (reporter_user_id, target_type, target_id, target_user_id, reason, details, content_snapshot, status, created_at)
                 VALUES (:r, :t, :i, :tu, :reason, :d, :snap, \'open\', UTC_TIMESTAMP())',
                [
                    'r' => $reporterId, 't' => $data['target_type'], 'i' => $data['target_id'], 'tu' => $targetUserId,
                    'reason' => $data['reason'], 'd' => $data['details'] ?? null,
                    'snap' => $snapshot !== null ? mb_substr((string) $snapshot, 0, 2000) : null,
                ]
            );
            self::autoFlag($data['target_type'], $data['target_id']);
        }
        return ['id' => (int) $existing, 'status' => 'open', 'message' => __('reports.received')];
    }

    /** Checks the target exists and the reporter can see it; returns the owner's user id. */
    private static function resolveTarget(int $viewerId, string $type, int $id): ?int
    {
        $owner = match ($type) {
            'user' => GraphService::requireTarget($viewerId, $id)['id'],
            'post' => PostService::requireVisible($viewerId, $id)['user_id'],
            'comment' => (function () use ($viewerId, $id) {
                $c = Database::fetch('SELECT post_id, user_id FROM comments WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
                if (!$c) {
                    throw HttpException::notFound();
                }
                PostService::requireVisible($viewerId, (int) $c['post_id']);
                return $c['user_id'];
            })(),
            'club' => ClubService::requireActive($id)['creator_user_id'],
            'ping' => Database::fetchValue('SELECT user_id FROM walk_pings WHERE id = :id', ['id' => $id]) ?? throw HttpException::notFound(),
            // A public route (its /r/ page) or a featured one on the city map: whatever the reporter can open.
            'route' => (function () use ($viewerId, $id) {
                if (!RouteService::publicById($id)) {
                    CuratedRouteService::show($viewerId, $id);
                }
                return Database::fetchValue('SELECT user_id FROM walking_routes WHERE id = :id', ['id' => $id]);
            })(),
            'ping_message' => Database::fetchValue('SELECT sender_user_id FROM walk_ping_messages WHERE id = :id AND deleted_at IS NULL', ['id' => $id]) ?? throw HttpException::notFound(),
            'event' => EventService::requireVisible($viewerId, $id)['organizer_user_id'],
            'event_message' => (function () use ($viewerId, $id) {
                $m = Database::fetch('SELECT event_id, sender_user_id FROM walk_event_messages WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
                if (!$m || !EventService::isGoing((int) $m['event_id'], $viewerId)) {
                    throw HttpException::notFound();
                }
                return $m['sender_user_id'];
            })(),
            // Only someone in the conversation can report a direct message, and only that message reaches moderators.
            'dm_message' => (\Cityrova\Modules\Message\DirectMessageService::messageForMember($viewerId, $id) ?? throw HttpException::notFound())['sender_user_id'],
            'challenge' => (\Cityrova\Modules\Challenge\ChallengeService::visibleTo($viewerId, $id) ?? throw HttpException::notFound())['creator_user_id'],
            'tour' => \Cityrova\Modules\Walk\TourService::show($viewerId, $id)['author']['id'],
        };
        return $owner !== null ? (int) $owner : null;
    }

    private static function autoFlag(string $type, int $id): void
    {
        $table = match ($type) {
            'post' => 'posts',
            'comment' => 'comments',
            default => null,
        };
        if ($table === null) {
            return;
        }
        $reporters = (int) Database::fetchValue(
            'SELECT COUNT(DISTINCT reporter_user_id) FROM user_reports WHERE target_type = :t AND target_id = :i AND status = \'open\'',
            ['t' => $type, 'i' => $id]
        );
        if ($reporters >= self::AUTO_FLAG_THRESHOLD) {
            Database::execute("UPDATE {$table} SET moderation_status = 'flagged' WHERE id = :id AND moderation_status = 'visible'", ['id' => $id]);
        }
    }

    // ------------------------------------------------------------------ admin queue

    /** Open reports grouped by target, most-reported first. */
    public static function queue(string $status = 'open', int $limit = 50, ?string $type = null, ?string $reason = null): array
    {
        $status = in_array($status, ['open', 'actioned', 'dismissed'], true) ? $status : 'open';
        $clauses = ['status = :s'];
        $params = ['s' => $status];
        if ($type !== null && in_array($type, self::TARGETS, true)) {
            $clauses[] = 'target_type = :t';
            $params['t'] = $type;
        }
        if ($reason !== null && in_array($reason, self::REASONS, true)) {
            $clauses[] = 'reason = :r';
            $params['r'] = $reason;
        }
        $whereSql = implode(' AND ', $clauses);
        $rows = Database::fetchAll(
            "SELECT target_type, target_id, MAX(target_user_id) AS target_user_id, COUNT(*) AS reports,
                    GROUP_CONCAT(DISTINCT reason ORDER BY reason) AS reasons, MIN(id) AS first_id, MAX(created_at) AS last_at
             FROM user_reports WHERE {$whereSql}
             GROUP BY target_type, target_id
             ORDER BY reports DESC, last_at DESC LIMIT " . max(1, min(200, $limit)),
            $params
        );
        return array_map(static fn (array $r): array => $r + ['preview' => self::preview($r['target_type'], (int) $r['target_id'])], $rows);
    }

    public static function reportsFor(string $type, int $id): array
    {
        return Database::fetchAll(
            'SELECT r.*, p.username AS reporter_username FROM user_reports r
             LEFT JOIN user_profiles p ON p.user_id = r.reporter_user_id
             WHERE r.target_type = :t AND r.target_id = :i ORDER BY r.id DESC LIMIT 100',
            ['t' => $type, 'i' => $id]
        );
    }

    /** Short text that lets a moderator judge the content without leaving the queue. */
    public static function preview(string $type, int $id): array
    {
        $row = self::contentRow($type, $id);
        $owner = $row && $row['user_id'] ? Database::fetch(
            'SELECT u.id, u.status, p.username FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id WHERE u.id = :id',
            ['id' => (int) $row['user_id']]
        ) : null;
        return [
            'text' => $row ? mb_substr((string) $row['text'], 0, 500) : null,
            'state' => $row['state'] ?? 'missing',
            'owner' => $owner,
        ];
    }

    /** The reported content's current text, state and owner. @return ?array{text: mixed, state: string, user_id: mixed} */
    private static function contentRow(string $type, int $id): ?array
    {
        return match ($type) {
            'post' => Database::fetch("SELECT CONCAT_WS(' – ', text_content, (SELECT GROUP_CONCAT(o.label ORDER BY o.sort_order SEPARATOR ' | ') FROM poll_options o WHERE o.post_id = posts.id)) AS text, moderation_status AS state, user_id FROM posts WHERE id = :id", ['id' => $id]),
            'comment' => Database::fetch('SELECT body AS text, moderation_status AS state, user_id FROM comments WHERE id = :id', ['id' => $id]),
            'club' => Database::fetch('SELECT CONCAT(name, \' – \', COALESCE(description, \'\')) AS text, status AS state, creator_user_id AS user_id FROM walking_clubs WHERE id = :id', ['id' => $id]),
            'ping' => Database::fetch('SELECT CONCAT(message, \' (\', COALESCE(area_label, \'—\'), \')\') AS text, status AS state, user_id FROM walk_pings WHERE id = :id', ['id' => $id]),
            'ping_message' => Database::fetch('SELECT body AS text, IF(deleted_at IS NULL, \'visible\', \'removed\') AS state, sender_user_id AS user_id FROM walk_ping_messages WHERE id = :id', ['id' => $id]),
            'route' => Database::fetch("SELECT CONCAT(COALESCE(title, '(χωρίς τίτλο)'), ' – ', COALESCE(description, '')) AS text, moderation_status AS state, user_id FROM walking_routes WHERE id = :id", ['id' => $id]),
            'event' => Database::fetch('SELECT CONCAT(title, \' – \', meeting_point_label, \' – \', COALESCE(description, \'\')) AS text, status AS state, organizer_user_id AS user_id FROM walk_events WHERE id = :id', ['id' => $id]),
            'event_message' => Database::fetch('SELECT COALESCE(body, \'[φωτογραφία]\') AS text, IF(deleted_at IS NULL, \'visible\', \'removed\') AS state, sender_user_id AS user_id FROM walk_event_messages WHERE id = :id', ['id' => $id]),
            'dm_message' => Database::fetch("SELECT COALESCE(body, '[φωτογραφία]') AS text, IF(deleted_at IS NULL, 'visible', 'removed') AS state, sender_user_id AS user_id FROM dm_messages WHERE id = :id", ['id' => $id]),
            'challenge' => Database::fetch("SELECT CONCAT(title, ' – ', COALESCE(description, '')) AS text, status AS state, creator_user_id AS user_id FROM challenges WHERE id = :id", ['id' => $id]),
            'tour' => Database::fetch("SELECT CONCAT(title, ' – ', COALESCE(intro, ''), ' – ', COALESCE((SELECT GROUP_CONCAT(CONCAT(s.title, ': ', s.story) ORDER BY s.position SEPARATOR ' | ') FROM tour_stops s WHERE s.tour_id = tours.id), '')) AS text, moderation_status AS state, user_id FROM tours WHERE id = :id", ['id' => $id]),
            'user' => Database::fetch('SELECT CONCAT(p.display_name, \' (@\', p.username, \') \', COALESCE(p.bio, \'\')) AS text, u.status AS state, u.id AS user_id FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id WHERE u.id = :id', ['id' => $id]),
            default => null,
        } ?: null;
    }

    /**
     * Resolves every open report on a target.
     * @param string $action dismiss | remove_content | restore_content | suspend_user
     */
    public static function resolve(int $moderatorId, string $type, int $id, string $action, ?string $note, ?string $ip): void
    {
        if (!in_array($type, self::TARGETS, true)) {
            throw new ValidationException(['target_type' => __('validation.in')]);
        }
        if (!in_array($action, ['dismiss', 'remove_content', 'restore_content', 'suspend_user'], true)) {
            throw new ValidationException(['action' => __('validation.in')]);
        }
        $note = $note !== null ? mb_substr(trim($note), 0, 500) : null;
        Database::transaction(static function () use ($moderatorId, $type, $id, $action, $note): void {
            match ($action) {
                'remove_content' => self::setContentState($type, $id, false),
                'restore_content' => self::setContentState($type, $id, true),
                'suspend_user' => self::suspendOwner($type, $id),
                'dismiss' => null,
            };
            $reportId = Database::fetchValue(
                'SELECT MIN(id) FROM user_reports WHERE target_type = :t AND target_id = :i AND status = \'open\'',
                ['t' => $type, 'i' => $id]
            );
            Database::execute(
                'UPDATE user_reports SET status = :s, resolved_at = UTC_TIMESTAMP(), resolved_by = :m
                 WHERE target_type = :t AND target_id = :i AND status = \'open\'',
                ['s' => $action === 'dismiss' ? 'dismissed' : 'actioned', 'm' => $moderatorId, 't' => $type, 'i' => $id]
            );
            Database::insert(
                'INSERT INTO moderation_actions (report_id, moderator_user_id, action, target_type, target_id, note, created_at)
                 VALUES (:r, :m, :a, :t, :i, :n, UTC_TIMESTAMP())',
                ['r' => $reportId !== null ? (int) $reportId : null, 'm' => $moderatorId, 'a' => $action, 't' => $type, 'i' => $id, 'n' => $note]
            );
        });
        AuditLog::record($moderatorId, 'moderation.' . $action, $type, $id, $note ? ['note' => $note] : [], $ip);
    }

    private static function setContentState(string $type, int $id, bool $visible): void
    {
        switch ($type) {
            case 'post':
                Database::execute('UPDATE posts SET moderation_status = :s WHERE id = :id', ['s' => $visible ? 'visible' : 'removed', 'id' => $id]);
                break;
            case 'comment':
                Database::execute('UPDATE comments SET moderation_status = :s WHERE id = :id', ['s' => $visible ? 'visible' : 'removed', 'id' => $id]);
                $postId = (int) Database::fetchValue('SELECT post_id FROM comments WHERE id = :id', ['id' => $id]);
                if ($postId) {
                    PostService::recountComments($postId);
                }
                break;
            case 'club':
                Database::execute('UPDATE walking_clubs SET status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $visible ? 'active' : 'removed', 'id' => $id]);
                break;
            case 'ping':
                Database::execute('UPDATE walk_pings SET status = :s WHERE id = :id', ['s' => $visible ? 'expired' : 'removed', 'id' => $id]);
                break;
            case 'ping_message':
                Database::execute('UPDATE walk_ping_messages SET deleted_at = ' . ($visible ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE id = :id', ['id' => $id]);
                break;
            case 'route':
                Database::execute('UPDATE walking_routes SET moderation_status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $visible ? 'visible' : 'removed', 'id' => $id]);
                break;
            case 'event':
                // Restoring returns the walk to what it would be now: cancelled, completed or scheduled.
                Database::execute(
                    $visible
                        ? "UPDATE walk_events SET status = IF(cancelled_at IS NOT NULL, 'cancelled', IF(ends_at <= UTC_TIMESTAMP(), 'completed', 'scheduled')), updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'removed'"
                        : "UPDATE walk_events SET status = 'removed', updated_at = UTC_TIMESTAMP() WHERE id = :id",
                    ['id' => $id]
                );
                break;
            case 'event_message':
                Database::execute('UPDATE walk_event_messages SET deleted_at = ' . ($visible ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE id = :id', ['id' => $id]);
                break;
            case 'dm_message':
                Database::execute('UPDATE dm_messages SET deleted_at = ' . ($visible ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE id = :id', ['id' => $id]);
                break;
            case 'challenge':
                Database::execute("UPDATE challenges SET status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id", ['s' => $visible ? 'active' : 'removed', 'id' => $id]);
                break;
            case 'tour':
                Database::execute('UPDATE tours SET moderation_status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $visible ? 'visible' : 'removed', 'id' => $id]);
                break;
            case 'user':
                throw new ValidationException(['action' => __('reports.use_suspend')]);
        }
    }

    private static function suspendOwner(string $type, int $id): void
    {
        $preview = self::preview($type, $id);
        $ownerId = (int) ($preview['owner']['id'] ?? 0);
        if (!$ownerId) {
            throw HttpException::notFound();
        }
        if (RoleService::rolesFor($ownerId)) {
            throw HttpException::forbidden(__('reports.staff_account'));
        }
        if ($type !== 'user') {
            self::setContentState($type, $id, false);
        }
        UserService::setStatus($ownerId, 'suspended');
        TokenService::revokeAll($ownerId, 'suspended');
    }
}
