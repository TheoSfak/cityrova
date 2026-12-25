<?php

declare(strict_types=1);

namespace Cityrova\Modules\Social;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Media\MediaUrl;
use Cityrova\Modules\Post\PostVisibility;

/**
 * Profiles as other people see them. Never exposes email, date of birth or settings;
 * the age is shown only as a range and only when the owner opted in.
 */
final class ProfileViewService
{
    public static function byUsername(int $viewerId, string $username): array
    {
        $id = Database::fetchValue('SELECT user_id FROM user_profiles WHERE username = :u', ['u' => mb_strtolower($username)]);
        if ($id === null) {
            throw HttpException::notFound(__('social.user_not_found'));
        }
        return self::byId($viewerId, (int) $id);
    }

    public static function byId(int $viewerId, int $userId): array
    {
        $row = Database::fetch(
            'SELECT u.id, u.status, u.created_at, p.username, p.display_name, p.bio, p.date_of_birth, p.age_visibility,
                    p.city_id, p.profile_visibility, p.avatar_media_id, p.cover_media_id, p.guide_since,
                    p.walk_pace, p.walk_times, p.open_to_walk,
                    am.status AS avatar_status, cm.status AS cover_status
             FROM users u JOIN user_profiles p ON p.user_id = u.id
             LEFT JOIN media_files am ON am.id = p.avatar_media_id
             LEFT JOIN media_files cm ON cm.id = p.cover_media_id
             WHERE u.id = :id',
            ['id' => $userId]
        );
        if (!$row || $row['status'] !== 'active' || ($viewerId && $viewerId !== $userId && GraphService::blockedEither($viewerId, $userId))) {
            throw HttpException::notFound(__('social.user_not_found'));
        }
        $city = $row['city_id'] ? CityService::find((int) $row['city_id']) : null;
        $canSee = GraphService::canSeeContent($viewerId, $userId, $row['profile_visibility']);
        // Posts are counted as the viewer's list of them shows them: only the ones this viewer may see.
        [$vis, $visParams] = PostVisibility::where($viewerId);
        $counts = Database::fetch(
            "SELECT
                (SELECT COUNT(*) FROM user_follows WHERE followed_user_id = :a AND status = 'accepted') AS followers,
                (SELECT COUNT(*) FROM user_follows WHERE follower_user_id = :b AND status = 'accepted') AS following,
                (SELECT COUNT(*) FROM posts p WHERE p.user_id = :c AND p.club_id IS NULL AND {$vis}) AS posts",
            ['a' => $userId, 'b' => $userId, 'c' => $userId] + $visParams
        );
        return [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'display_name' => $row['display_name'],
            'bio' => $row['bio'],
            'city' => $city ? CityService::toApi($city) : null,
            'age_range' => $row['age_visibility'] === 'age_range' ? self::ageRange($row['date_of_birth']) : null,
            'avatar_url' => $row['avatar_media_id'] && $row['avatar_status'] === 'ready' ? MediaUrl::sign((int) $row['avatar_media_id'], 'thumb') : null,
            'cover_url' => $row['cover_media_id'] && $row['cover_status'] === 'ready' ? MediaUrl::sign((int) $row['cover_media_id'], 'full') : null,
            'profile_visibility' => $row['profile_visibility'],
            'guide' => $row['guide_since'] !== null,
            'level' => \Cityrova\Modules\Points\PointsService::levelsForUsers([$userId])[$userId] ?? 1,
            // How they like to walk: shown to everyone, like the bio.
            'walker' => WalkerDiscovery::walkerOf($row),
            'member_since' => substr((string) $row['created_at'], 0, 7),
            'counts' => [
                'followers' => (int) $counts['followers'],
                'following' => (int) $counts['following'],
                'posts' => $canSee ? (int) $counts['posts'] : null,
            ],
            'can_view_content' => $canSee,
            // Unlocked achievements: always to the owner, to others only when the owner shows them.
            'achievements' => \Cityrova\Modules\Points\AchievementService::forProfile($viewerId, $userId, $canSee),
            'relationship' => $viewerId ? GraphService::relationship($viewerId, $userId) : null,
            'followed_by' => $viewerId && $viewerId !== $userId ? GraphService::followedByMine($viewerId, $userId) : null,
            // Whether the app shows "Message": the profile owner's own rule (buddies / people they follow / nobody).
            'can_message' => $viewerId && $viewerId !== $userId && \Cityrova\Modules\Message\DirectMessageService::canMessage($viewerId, $userId),
        ];
    }

    public static function ageRange(?string $dateOfBirth): ?string
    {
        if (!$dateOfBirth) {
            return null;
        }
        $age = (new \DateTimeImmutable($dateOfBirth, new \DateTimeZone('UTC')))->diff(new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->y;
        foreach ([[18, 24], [25, 34], [35, 44], [45, 54], [55, 64]] as [$from, $to]) {
            if ($age >= $from && $age <= $to) {
                return $from . '-' . $to;
            }
        }
        return $age >= 65 ? '65+' : null;
    }
}
