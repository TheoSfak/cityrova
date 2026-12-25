<?php

declare(strict_types=1);

namespace Cityrova\Modules\Export;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Mail\Mailer;
use Cityrova\Modules\Media\MediaUrl;
use Cityrova\Modules\Post\PostVisibility;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\MomentService;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\RouteService;

/**
 * GDPR art. 15/20 data export. Built by the worker as one JSON file; photos are linked with
 * URLs that stay valid for as long as the download link (7 days). The link is emailed and
 * is the only way to fetch the file.
 */
final class ExportService
{
    private const TTL = 7 * 86400;

    public static function request(int $userId): array
    {
        RateLimiter::enforce('export:' . $userId, 1, 86400);
        $id = Database::insert(
            'INSERT INTO data_exports (user_id, status, requested_at) VALUES (:u, \'pending\', UTC_TIMESTAMP())',
            ['u' => $userId]
        );
        Queue::push('account.export', ['export_id' => $id]);
        return ['id' => $id, 'status' => 'pending', 'message' => __('export.requested')];
    }

    public static function build(int $exportId): void
    {
        $export = Database::fetch('SELECT * FROM data_exports WHERE id = :id', ['id' => $exportId]);
        if (!$export || $export['status'] !== 'pending') {
            return;
        }
        $userId = (int) $export['user_id'];
        $user = UserService::findById($userId);
        if (!$user || !$user['email'] || $user['status'] === 'deleted') {
            Database::execute('UPDATE data_exports SET status = \'failed\' WHERE id = :id', ['id' => $exportId]);
            return;
        }
        $fileKey = bin2hex(random_bytes(16));
        $dir = CITYROVA_ROOT . '/storage/exports';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $json = json_encode(self::collect($userId), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($dir . '/' . $fileKey . '.json', $json) === false) {
            throw new \RuntimeException('Could not write export');
        }
        $token = random_token();
        Database::execute(
            'UPDATE data_exports SET status = \'ready\', token_hash = :h, file_key = :k, ready_at = UTC_TIMESTAMP(),
                expires_at = UTC_TIMESTAMP() + INTERVAL :ttl SECOND WHERE id = :id',
            ['h' => token_hash($token), 'k' => $fileKey, 'ttl' => self::TTL, 'id' => $exportId]
        );
        Mailer::queue((string) $user['email'], 'mail.export_ready_subject', 'export_ready', [
            'url' => absolute_url('/account/export/' . $token),
            'days' => (int) (self::TTL / 86400),
        ], (string) ($user['locale'] ?? ''));
    }

    /** Returns the file path for a valid download token, or null. */
    public static function pathForToken(string $token): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,128}$/', $token)) {
            return null;
        }
        $export = Database::fetch(
            'SELECT * FROM data_exports WHERE token_hash = :h AND status = \'ready\' AND expires_at > UTC_TIMESTAMP()',
            ['h' => token_hash($token)]
        );
        if (!$export) {
            return null;
        }
        $path = CITYROVA_ROOT . '/storage/exports/' . $export['file_key'] . '.json';
        return is_file($path) ? $path : null;
    }

    /** Deletes expired export files (worker housekeeping) or all of one user's (account deletion). */
    public static function purge(?int $userId = null): void
    {
        $rows = $userId !== null
            ? Database::fetchAll('SELECT id, file_key FROM data_exports WHERE user_id = :u', ['u' => $userId])
            : Database::fetchAll('SELECT id, file_key FROM data_exports WHERE status = \'ready\' AND expires_at <= UTC_TIMESTAMP()');
        foreach ($rows as $row) {
            if ($row['file_key']) {
                @unlink(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json');
            }
            if ($userId === null) {
                Database::execute('UPDATE data_exports SET status = \'expired\', token_hash = NULL WHERE id = :id', ['id' => (int) $row['id']]);
            }
        }
        if ($userId !== null) {
            Database::execute('DELETE FROM data_exports WHERE user_id = :u', ['u' => $userId]);
        }
    }

    /** Recorded walks with their raw GPS points ([lat, lng, recorded_at UTC, accuracy m, accepted]), as long as we keep them. */
    private static function walks(int $userId): array
    {
        $sessions = Database::fetchAll(
            "SELECT id, status, finish_reason, started_at, finished_at, active_duration_seconds, distance_meters,
                    vehicle_meters, step_count, average_pace_sec_per_km, point_count, accepted_point_count, validation_status, visibility,
                    points_purged_at AS points_deleted_at
             FROM walking_sessions WHERE user_id = :u AND status <> 'cancelled' ORDER BY id",
            ['u' => $userId]
        );
        foreach ($sessions as &$s) {
            $s['points'] = array_map(
                static fn (array $p): array => [(float) $p['latitude'], (float) $p['longitude'], $p['recorded_at'],
                    $p['horizontal_accuracy_m'] !== null ? (float) $p['horizontal_accuracy_m'] : null,
                    $p['is_accepted'] !== null ? (bool) $p['is_accepted'] : null],
                Database::fetchAll(
                    'SELECT latitude, longitude, recorded_at, horizontal_accuracy_m, is_accepted FROM walking_points
                     WHERE session_id = :s ORDER BY segment_number, recorded_at, sequence_number',
                    ['s' => (int) $s['id']]
                )
            );
            // Phase 5: moments (with the rounded position the owner recorded), who they tagged, cheers received.
            $s['moments'] = MomentService::list($userId, (int) $s['id']);
            $s['companions'] = Database::fetchAll(
                'SELECT p.username, c.status, c.created_at, c.responded_at FROM walk_session_companions c
                 LEFT JOIN user_profiles p ON p.user_id = c.companion_user_id WHERE c.session_id = :s ORDER BY c.id',
                ['s' => (int) $s['id']]
            );
            $s['cheers_received'] = Database::fetchAll(
                'SELECT p.username AS sender, c.cheer_type, c.created_at FROM walk_cheers c
                 LEFT JOIN user_profiles p ON p.user_id = c.sender_user_id WHERE c.session_id = :s ORDER BY c.id',
                ['s' => (int) $s['id']]
            );
            // Walked together: automatically detected, never tagged.
            $s['walked_together'] = Database::fetchAll(
                "SELECT p.username AS buddy, b.together_meters, b.together_seconds, b.created_at FROM walk_together_bonuses b
                 LEFT JOIN user_profiles p ON p.user_id = IF(b.user_a_id = :u, b.user_b_id, b.user_a_id)
                 WHERE b.session_a_id = :s1 OR b.session_b_id = :s2 ORDER BY b.id",
                ['u' => $userId, 's1' => (int) $s['id'], 's2' => (int) $s['id']]
            );
            // Phase 6: the personal heatmap cells of the walk (H3 resolution 10, hex ids).
            $s['heatmap_cells'] = array_map(
                static fn (array $c): array => [
                    'cell' => \Cityrova\Support\H3::toString((int) $c['h3_cell_id']),
                    'date' => $c['visit_date'], 'passes' => (int) $c['visit_count'], 'shareable' => (bool) $c['is_shareable'],
                ],
                Database::fetchAll(
                    'SELECT h3_cell_id, visit_date, visit_count, is_shareable FROM user_heatmap_visits WHERE session_id = :s ORDER BY id',
                    ['s' => (int) $s['id']]
                )
            );
        }
        unset($s);
        return $sessions;
    }

    private static function collect(int $userId): array
    {
        $u = ['u' => $userId];
        [$vis, $visParams] = PostVisibility::where($userId);
        $photo = static fn (?int $mediaId): ?string => $mediaId ? MediaUrl::sign($mediaId, 'full', self::TTL) : null;
        $username = static fn (string $sql, array $params): array => array_column(Database::fetchAll($sql, $params), 'username');

        $posts = Database::fetchAll(
            'SELECT p.id, p.club_id, p.post_type, p.text_content, p.visibility, c.name AS city, l.name AS place, p.theme_week, p.walk_event_id, p.moderation_status, p.created_at, p.updated_at
             FROM posts p LEFT JOIN cities c ON c.id = p.city_id LEFT JOIN city_places l ON l.id = p.place_id
             WHERE p.user_id = :u AND p.deleted_at IS NULL ORDER BY p.id',
            $u
        );
        $postMedia = [];
        foreach (Database::fetchAll(
            'SELECT pm.post_id, pm.media_id FROM post_media pm JOIN posts p ON p.id = pm.post_id JOIN media_files m ON m.id = pm.media_id
             WHERE p.user_id = :u AND p.deleted_at IS NULL AND m.status = \'ready\' ORDER BY pm.sort_order',
            $u
        ) as $m) {
            $postMedia[(int) $m['post_id']][] = $photo((int) $m['media_id']);
        }
        $polls = [];
        foreach (Database::fetchAll(
            'SELECT o.post_id, o.label, (SELECT COUNT(*) FROM poll_votes v WHERE v.option_id = o.id) AS votes
             FROM poll_options o JOIN posts p ON p.id = o.post_id WHERE p.user_id = :u AND p.deleted_at IS NULL ORDER BY o.post_id, o.sort_order',
            $u
        ) as $o) {
            $polls[(int) $o['post_id']][] = ['answer' => $o['label'], 'votes' => (int) $o['votes']];
        }
        foreach ($posts as &$post) {
            $post['photos'] = $postMedia[(int) $post['id']] ?? [];
            $post['poll'] = $polls[(int) $post['id']] ?? null;
        }
        unset($post);

        $profile = UserService::me($userId);
        return [
            'generated_at' => iso8601(now_utc()),
            'format' => 'cityrova-export-v1',
            'account' => $profile,
            'profile_photos' => [
                'avatar' => $photo($profile['profile']['avatar_media_id'] ?? null),
                'cover' => $photo($profile['profile']['cover_media_id'] ?? null),
            ],
            'consents' => Database::fetchAll('SELECT consent_type, version, source, accepted_at FROM privacy_consents WHERE user_id = :u ORDER BY id', $u),
            'posts' => $posts,
            'direct_messages' => \Cityrova\Modules\Message\DirectMessageService::export($userId),
            'challenges' => \Cityrova\Modules\Challenge\ChallengeService::export($userId),
            'squads' => \Cityrova\Modules\Squad\SquadService::export($userId),
            'bingo' => \Cityrova\Modules\Bingo\BingoService::export($userId),
            'missions' => \Cityrova\Modules\Points\MissionService::export($userId),
            'rewards' => \Cityrova\Modules\Rewards\RewardService::export($userId),
            'neighbourhoods_held' => \Cityrova\Modules\Explore\ExploreService::export($userId),
            'place_cards' => \Cityrova\Modules\Explore\PlaceService::export($userId),
            'points' => \Cityrova\Modules\Points\PointsService::export($userId),
            'achievements' => \Cityrova\Modules\Points\AchievementService::export($userId),
            'language' => (string) Database::fetchValue('SELECT locale FROM users WHERE id = :u', $u),
            'comments' => Database::fetchAll('SELECT id, post_id, parent_comment_id, body, created_at, edited_at FROM comments WHERE user_id = :u AND deleted_at IS NULL ORDER BY id', $u),
            'reactions' => Database::fetchAll('SELECT post_id, reaction_type, created_at FROM post_reactions WHERE user_id = :u ORDER BY id', $u),
            'comment_hearts' => Database::fetchAll('SELECT comment_id, created_at FROM comment_reactions WHERE user_id = :u ORDER BY created_at', $u),
            'poll_votes' => Database::fetchAll('SELECT v.post_id, o.label AS answer, v.created_at FROM poll_votes v JOIN poll_options o ON o.id = v.option_id WHERE v.user_id = :u ORDER BY v.created_at', $u),
            'mentions_of_me' => Database::fetchAll("SELECT m.post_id, m.comment_id, m.created_at FROM mentions m JOIN posts p ON p.id = m.post_id WHERE m.user_id = :u AND {$vis} ORDER BY m.id", $u + $visParams), // only where the post can still be seen
            'saved_posts' => Database::fetchAll('SELECT post_id, created_at FROM saved_posts WHERE user_id = :u', $u),
            'following' => $username('SELECT p.username FROM user_follows f JOIN user_profiles p ON p.user_id = f.followed_user_id WHERE f.follower_user_id = :u AND f.status = \'accepted\'', $u),
            'followers' => $username('SELECT p.username FROM user_follows f JOIN user_profiles p ON p.user_id = f.follower_user_id WHERE f.followed_user_id = :u AND f.status = \'accepted\'', $u),
            'blocked' => $username('SELECT p.username FROM user_blocks b JOIN user_profiles p ON p.user_id = b.blocked_user_id WHERE b.blocker_user_id = :u', $u),
            'muted' => $username('SELECT p.username FROM user_mutes m JOIN user_profiles p ON p.user_id = m.muted_user_id WHERE m.muter_user_id = :u', $u),
            'clubs' => Database::fetchAll(
                'SELECT c.name, c.slug, m.role, m.status, m.joined_at FROM walking_club_members m JOIN walking_clubs c ON c.id = m.club_id WHERE m.user_id = :u',
                $u
            ),
            'walk_pings' => Database::fetchAll('SELECT p.message, p.area_label, p.status, p.created_at, p.expires_at, COALESCE(i.username,
                    (SELECT GROUP_CONCAT(g.username ORDER BY g.username SEPARATOR \', \') FROM walk_ping_invitees w JOIN user_profiles g ON g.user_id = w.user_id WHERE w.ping_id = p.id)) AS invited_username
                 FROM walk_pings p LEFT JOIN user_profiles i ON i.user_id = p.invitee_user_id WHERE p.user_id = :u ORDER BY p.id', $u),
            // "Show where I am" shares: with whom and when. Positions are not kept, so there are none to export.
            'location_shares' => Database::fetchAll('SELECT v.username AS shared_with, l.ping_id, l.created_at, l.expires_at, l.ended_at, l.ended_reason
                 FROM location_shares l LEFT JOIN user_profiles v ON v.user_id = l.viewer_user_id WHERE l.owner_user_id = :u ORDER BY l.id', $u),
            // Routes drawn on the map (with their points) and times on drawn routes.
            'planned_routes' => \Cityrova\Modules\Walk\PlannedRouteService::export($userId),
            'tours' => \Cityrova\Modules\Walk\TourService::export($userId),
            'walk_ping_messages' => Database::fetchAll('SELECT ping_id, body, created_at FROM walk_ping_messages WHERE sender_user_id = :u AND deleted_at IS NULL ORDER BY id', $u),
            'walk_events_organized' => Database::fetchAll(
                'SELECT id, title, description, visibility, status, meeting_point_label, meeting_lat, meeting_lng, starts_at, ends_at,
                        expected_duration_minutes, expected_distance_meters, pace, max_participants, requires_approval, created_at
                 FROM walk_events WHERE organizer_user_id = :u ORDER BY id',
                $u
            ),
            'walk_event_participations' => Database::fetchAll(
                'SELECT e.id AS event_id, e.title, e.starts_at, p.role, p.status, p.thanked_organizer, p.show_name AS named_in_recap, p.wants_again, p.safety_ack_at, p.requested_at, p.decided_at
                 FROM walk_event_participants p JOIN walk_events e ON e.id = p.event_id WHERE p.user_id = :u ORDER BY p.id',
                $u
            ),
            'walk_event_messages' => array_map(
                static fn (array $m): array => ['event_id' => (int) $m['event_id'], 'body' => $m['body'], 'photo' => $photo($m['media_id'] !== null ? (int) $m['media_id'] : null), 'created_at' => $m['created_at']],
                Database::fetchAll('SELECT event_id, body, media_id, created_at FROM walk_event_messages WHERE sender_user_id = :u AND deleted_at IS NULL ORDER BY id', $u)
            ),
            'walk_event_album_photos' => array_map(
                static fn (array $a): array => ['event_id' => (int) $a['event_id'], 'photo' => $photo((int) $a['media_id']), 'caption' => $a['caption'], 'in_recap' => (bool) $a['in_recap'], 'created_at' => $a['created_at']],
                Database::fetchAll('SELECT event_id, media_id, caption, in_recap, created_at FROM walk_event_album WHERE user_id = :u ORDER BY id', $u)
            ),
            'walks' => self::walks($userId),
            'routes' => array_map(
                static fn (array $r): array => RouteService::toOwnerApi($r),
                Database::fetchAll('SELECT * FROM walking_routes WHERE user_id = :u ORDER BY id', $u)
            ),
            'privacy_zones' => PrivacyZoneService::list($userId),
            'cowalk_tags_received' => Database::fetchAll(
                'SELECT c.session_id, p.username AS walk_owner, c.status, c.created_at, c.responded_at
                 FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
                 LEFT JOIN user_profiles p ON p.user_id = s.user_id
                 WHERE c.companion_user_id = :u ORDER BY c.id',
                $u
            ),
            'cheers_sent' => Database::fetchAll(
                'SELECT c.session_id, p.username AS walker, c.cheer_type, c.created_at
                 FROM walk_cheers c JOIN walking_sessions s ON s.id = c.session_id
                 LEFT JOIN user_profiles p ON p.user_id = s.user_id
                 WHERE c.sender_user_id = :u ORDER BY c.id',
                $u
            ),
            'reports_filed' =>Database::fetchAll('SELECT target_type, reason, details, status, created_at FROM user_reports WHERE reporter_user_id = :u ORDER BY id', $u),
            'notifications' => Database::fetchAll('SELECT event_type, payload_json, read_at, created_at FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT 1000', $u),
        ];
    }
}
