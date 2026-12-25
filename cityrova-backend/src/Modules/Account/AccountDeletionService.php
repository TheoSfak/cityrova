<?php

declare(strict_types=1);

namespace Cityrova\Modules\Account;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Auth\TokenService;
use Cityrova\Modules\Auth\UserTokenService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Mail\Mailer;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\WalkPostService;
use Cityrova\Modules\Walk\WalkSessionService;

/**
 * In-app and web account deletion (Google Play requirement, GDPR art. 17).
 * A request signs the user out everywhere and schedules anonymisation after a grace period;
 * signing in again and cancelling restores the account.
 */
final class AccountDeletionService
{
    public static function graceDays(): int
    {
        return max(0, (int) config('auth.deletion_grace_days', 14));
    }

    /** The date (UTC, Y-m-d) a deletion asked for now would happen on, to state before anyone confirms. */
    public static function dateIfRequestedNow(): string
    {
        return gmdate('Y-m-d', time() + self::graceDays() * 86400);
    }

    public static function scheduled(int $userId): ?array
    {
        return Database::fetch(
            'SELECT * FROM account_deletion_requests WHERE user_id = :u AND status = \'scheduled\' ORDER BY id DESC LIMIT 1',
            ['u' => $userId]
        );
    }

    /** Schedules deletion; idempotent if one is already scheduled. Returns the scheduled_for timestamp. */
    public static function schedule(int $userId, string $source, ?int $actorUserId, ?string $ip): string
    {
        $user = UserService::findById($userId);
        if (!$user || $user['status'] === 'deleted') {
            throw HttpException::notFound();
        }
        $existing = self::scheduled($userId);
        if ($existing) {
            return (string) $existing['scheduled_for'];
        }
        $graceDays = self::graceDays();
        $scheduledFor = utc_plus($graceDays * 86400);

        Database::transaction(static function () use ($userId, $source, $scheduledFor): void {
            $requestId = Database::insert(
                'INSERT INTO account_deletion_requests (user_id, source, status, requested_at, scheduled_for)
                 VALUES (:u, :s, \'scheduled\', UTC_TIMESTAMP(), :f)',
                ['u' => $userId, 's' => $source, 'f' => $scheduledFor]
            );
            UserService::setStatus($userId, 'pending_deletion');
            TokenService::revokeAll($userId, 'account_deletion');
            Queue::push('account.delete', ['request_id' => $requestId], 'default', max(0, strtotime($scheduledFor . ' UTC') - time()));
        });

        AuditLog::record($actorUserId ?? $userId, 'account.deletion_scheduled', 'user', $userId, ['source' => $source], $ip);
        if ($user['email']) {
            Mailer::queue((string) $user['email'], 'mail.deletion_scheduled_subject', 'deletion_scheduled', [
                'date' => gmdate('d/m/Y', strtotime($scheduledFor . ' UTC')),
            ]);
        }
        return $scheduledFor;
    }

    public static function cancel(int $userId, ?string $ip): bool
    {
        $request = self::scheduled($userId);
        if (!$request) {
            return false;
        }
        Database::transaction(static function () use ($request, $userId): void {
            Database::execute(
                'UPDATE account_deletion_requests SET status = \'cancelled\', cancelled_at = UTC_TIMESTAMP() WHERE id = :id',
                ['id' => (int) $request['id']]
            );
            Database::execute(
                'UPDATE users SET status = \'active\', updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = \'pending_deletion\'',
                ['id' => $userId]
            );
        });
        AuditLog::record($userId, 'account.deletion_cancelled', 'user', $userId, [], $ip);
        return true;
    }

    /**
     * Web flow step 1: email a confirmation link. Same outcome whether or not the account exists.
     */
    public static function requestByEmail(string $email, string $ip): void
    {
        RateLimiter::enforce('web-delete:ip:' . $ip, 10, 3600);
        RateLimiter::enforce('web-delete:email:' . mb_strtolower($email), 3, 3600);
        $user = UserService::findByEmail($email);
        if (!$user || !in_array($user['status'], ['active', 'suspended'], true)) {
            return;
        }
        $token = UserTokenService::issue((int) $user['id'], UserTokenService::ACCOUNT_DELETION, (int) config('auth.deletion_confirm_ttl'));
        Mailer::queue((string) $user['email'], 'mail.deletion_confirm_subject', 'deletion_confirm', [
            'url' => absolute_url('/account-deletion/confirm', ['token' => $token]),
        ]);
    }

    /** Web flow step 2: the emailed token confirms ownership. */
    public static function confirmByToken(string $token, string $ip): ?string
    {
        $userId = UserTokenService::consume($token, UserTokenService::ACCOUNT_DELETION);
        if ($userId === null) {
            return null;
        }
        return self::schedule($userId, 'web', null, $ip);
    }

    /**
     * Worker: anonymises the account if the request is still scheduled and due.
     * Personal data is removed; consents and audit entries are kept (legal obligation)
     * but no longer link to an identifiable person. Later phases extend purgeContent().
     */
    public static function process(int $requestId): void
    {
        $request = Database::fetch('SELECT * FROM account_deletion_requests WHERE id = :id', ['id' => $requestId]);
        if (!$request || $request['status'] !== 'scheduled') {
            return;
        }
        if (strtotime($request['scheduled_for'] . ' UTC') > time()) {
            // Not due yet (e.g. grace period changed) – re-queue for the right moment.
            Queue::push('account.delete', ['request_id' => $requestId], 'default', strtotime($request['scheduled_for'] . ' UTC') - time());
            return;
        }
        $userId = (int) $request['user_id'];
        Database::transaction(static function () use ($userId, $requestId): void {
            self::purgeContent($userId);
            Database::execute('DELETE FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
            Database::execute('DELETE FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]);
            Database::execute('DELETE FROM user_roles WHERE user_id = :u', ['u' => $userId]);
            Database::execute('DELETE FROM refresh_tokens WHERE user_id = :u', ['u' => $userId]);
            Database::execute('DELETE FROM user_tokens WHERE user_id = :u', ['u' => $userId]);
            Database::execute('UPDATE privacy_consents SET ip_address = NULL WHERE user_id = :u', ['u' => $userId]);
            Database::execute('UPDATE audit_logs SET ip_address = NULL WHERE actor_user_id = :u', ['u' => $userId]);
            Database::execute(
                'UPDATE users SET email = NULL, password_hash = NULL, google_sub = NULL, status = \'deleted\',
                    token_version = token_version + 1, deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = :u',
                ['u' => $userId]
            );
            Database::execute(
                'UPDATE account_deletion_requests SET status = \'completed\', completed_at = UTC_TIMESTAMP() WHERE id = :id',
                ['id' => $requestId]
            );
        });
        AuditLog::record(null, 'account.deleted', 'user', $userId);
        Logger::info('Account anonymised', ['user_id' => $userId]);
    }

    /**
     * Erases the user's social footprint: photos (files too), posts with their comments and
     * reactions, the user's comments and reactions elsewhere, the follow graph, blocks, mutes,
     * club memberships (handing clubs over to another member), walk pings, notifications,
     * push devices and exports. Reports they filed are kept for safety but unlinked from them.
     */
    public static function purgeContent(int $userId): void
    {
        $u = ['u' => $userId];
        EventService::purgeUser($userId); // before the user's media go, so album/chat rows are handled in order
        // Phase 8: conversations (with both sides' photos), live location shares and challenges.
        \Cityrova\Modules\Message\DirectMessageService::purgeUser($userId);
        Database::execute('DELETE FROM live_location_shares WHERE owner_user_id = :u1 OR viewer_user_id = :u2', ['u1' => $userId, 'u2' => $userId]);
        \Cityrova\Modules\Walk\LocationShareService::purgeUser($userId);
        \Cityrova\Modules\Walk\TourService::purgeUser($userId); // before the routes they are drawn on
        \Cityrova\Modules\Walk\PlannedRouteService::purgeUser($userId); // before the walks: times point at them
        \Cityrova\Modules\Walk\GuideApplicationService::purgeUser($userId);
        \Cityrova\Modules\Challenge\ChallengeService::purgeUser($userId);
        // Squads (ownership passes on, an empty squad is archived) and bingo cards.
        \Cityrova\Modules\Squad\SquadService::purgeUser($userId);
        \Cityrova\Modules\Bingo\BingoService::purgeUser($userId);
        \Cityrova\Modules\Points\MissionService::purgeUser($userId);
        \Cityrova\Modules\Rewards\RewardService::purgeUser($userId);
        \Cityrova\Modules\Explore\ExploreService::purgeUser($userId);
        \Cityrova\Modules\Explore\PlaceService::purgeUser($userId);
        // Points ledger and achievements: the only deletion the append-only ledger allows.
        \Cityrova\Modules\Points\PointsService::purgeUser($userId);
        // Personal heatmap cells; the derived city heatmap is rebuilt without them (spec §8).
        $hadCells = (bool) Database::fetchValue('SELECT 1 FROM user_heatmap_visits WHERE user_id = :u LIMIT 1', $u);
        // Walks: raw GPS points (partitioned table, no FK), sessions, routes, privacy zones.
        WalkSessionService::purgeUser($userId);
        Database::execute('DELETE FROM walking_routes WHERE user_id = :u', $u);
        Database::execute('DELETE FROM user_heatmap_visits WHERE user_id = :u', $u);
        // Co-walk tags on other people's walks (their shared posts update) and cheers the user sent.
        $tagged = array_map('intval', array_column(
            Database::fetchAll('SELECT DISTINCT session_id FROM walk_session_companions WHERE companion_user_id = :u', $u),
            'session_id'
        ));
        Database::execute('DELETE FROM walk_session_companions WHERE companion_user_id = :u', $u);
        foreach ($tagged as $sessionId) {
            WalkPostService::sync($sessionId);
        }
        $cheered = array_map('intval', array_column(
            Database::fetchAll('SELECT DISTINCT session_id FROM walk_cheers WHERE sender_user_id = :u', $u),
            'session_id'
        ));
        Database::execute('DELETE FROM walk_cheers WHERE sender_user_id = :u', $u);
        foreach ($cheered as $sessionId) {
            Database::execute(
                'UPDATE walking_sessions SET cheer_count = (SELECT COUNT(*) FROM walk_cheers WHERE session_id = :s) WHERE id = :id',
                ['s' => $sessionId, 'id' => $sessionId]
            );
        }
        Database::execute('DELETE FROM user_privacy_zones WHERE user_id = :u', $u);
        // Their profile's share image now; images of their routes go with the next housekeeping sweep.
        \Cityrova\Modules\Share\OgImageService::forget('user', $userId);
        if ($hadCells) {
            HeatmapService::queueRebuild();
        }
        MediaService::purge(array_map('intval', array_column(
            Database::fetchAll('SELECT id FROM media_files WHERE owner_user_id = :u', $u),
            'id'
        )));
        // A recap they published goes; the others' photos in it are only the album's again.
        foreach (Database::fetchAll("SELECT walk_event_id FROM posts WHERE user_id = :u AND post_type = 'walk_recap' AND walk_event_id IS NOT NULL AND deleted_at IS NULL", $u) as $r) {
            \Cityrova\Modules\Event\RecapService::forget((int) $r['walk_event_id']);
        }
        Database::execute('DELETE FROM posts WHERE user_id = :u', $u);
        Database::execute('DELETE FROM mentions WHERE user_id = :u', $u);
        Database::execute('DELETE FROM poll_votes WHERE user_id = :u', $u);
        $hearted = array_map('intval', array_column(Database::fetchAll('SELECT comment_id FROM comment_reactions WHERE user_id = :u', $u), 'comment_id'));
        Database::execute('DELETE FROM comment_reactions WHERE user_id = :u', $u);
        foreach ($hearted as $commentId) {
            \Cityrova\Modules\Post\PostSocial::recountHearts($commentId);
        }

        $touched = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT post_id FROM comments WHERE user_id = :u UNION SELECT DISTINCT post_id FROM post_reactions WHERE user_id = :u2',
            ['u' => $userId, 'u2' => $userId]
        ), 'post_id'));
        Database::execute('DELETE FROM comments WHERE user_id = :u', $u);
        Database::execute('DELETE FROM post_reactions WHERE user_id = :u', $u);
        foreach ($touched as $postId) {
            PostService::recountComments($postId);
            Database::execute(
                'UPDATE posts SET reaction_count = (SELECT COUNT(*) FROM post_reactions WHERE post_id = :p) WHERE id = :id',
                ['p' => $postId, 'id' => $postId]
            );
        }
        Database::execute('DELETE FROM saved_posts WHERE user_id = :u', $u);

        Database::execute('DELETE FROM user_follows WHERE follower_user_id = :u OR followed_user_id = :u2', ['u' => $userId, 'u2' => $userId]);
        Database::execute('DELETE FROM user_blocks WHERE blocker_user_id = :u OR blocked_user_id = :u2', ['u' => $userId, 'u2' => $userId]);
        Database::execute('DELETE FROM user_mutes WHERE muter_user_id = :u OR muted_user_id = :u2', ['u' => $userId, 'u2' => $userId]);

        foreach (Database::fetchAll('SELECT club_id, role, status FROM walking_club_members WHERE user_id = :u', $u) as $m) {
            $clubId = (int) $m['club_id'];
            Database::execute('DELETE FROM walking_club_members WHERE club_id = :c AND user_id = :u', ['c' => $clubId, 'u' => $userId]);
            if ($m['role'] === 'admin' && $m['status'] === 'active' && !Database::fetchValue(
                'SELECT 1 FROM walking_club_members WHERE club_id = :c AND role = \'admin\' AND status = \'active\'',
                ['c' => $clubId]
            )) {
                $heir = Database::fetchValue(
                    'SELECT user_id FROM walking_club_members WHERE club_id = :c AND status = \'active\'
                     ORDER BY FIELD(role, \'moderator\', \'member\'), joined_at LIMIT 1',
                    ['c' => $clubId]
                );
                if ($heir !== null) {
                    Database::execute('UPDATE walking_club_members SET role = \'admin\' WHERE club_id = :c AND user_id = :u', ['c' => $clubId, 'u' => (int) $heir]);
                } else {
                    Database::execute('UPDATE walking_clubs SET status = \'archived\', updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $clubId]);
                }
            }
            ClubService::recount($clubId);
        }
        Database::execute('UPDATE walking_clubs SET creator_user_id = NULL WHERE creator_user_id = :u', $u);

        Database::execute('DELETE FROM walk_pings WHERE user_id = :u', $u);
        Database::execute('DELETE FROM walk_pings WHERE invitee_user_id = :u', $u);
        Database::execute('DELETE FROM walk_ping_invitees WHERE user_id = :u', $u);
        Database::execute('DELETE FROM walk_ping_reads WHERE user_id = :u', $u);
        Database::execute('DELETE FROM walk_ping_responses WHERE user_id = :u', $u);
        Database::execute('DELETE FROM walk_ping_messages WHERE sender_user_id = :u', $u);

        Database::execute('DELETE FROM notifications WHERE user_id = :u OR actor_user_id = :u2', ['u' => $userId, 'u2' => $userId]);
        Database::execute('DELETE FROM notification_devices WHERE user_id = :u', $u);
        ExportService::purge($userId);
        Database::execute('UPDATE user_reports SET reporter_user_id = NULL, details = NULL WHERE reporter_user_id = :u', $u);
        // The person's own words kept as report evidence go with them too.
        Database::execute('UPDATE user_reports SET content_snapshot = NULL WHERE target_user_id = :u', $u);
    }
}
