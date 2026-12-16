<?php

declare(strict_types=1);

namespace Cityrova\Modules\Social;

use Cityrova\Core\Database;
use Cityrova\Modules\Media\MediaUrl;
use Cityrova\Modules\Points\PointsService;

/** Batched "who is this" cards (username, name, avatar) for feeds, comments, lists. */
final class UserCards
{
    /**
     * @param list<int> $userIds
     * @return array<int,array> keyed by user id; users without a profile (deleted) are omitted
     */
    public static function load(array $userIds): array
    {
        if (!$userIds) {
            return [];
        }
        [$in, $params] = Database::in(array_map('intval', $userIds), 'uc');
        $rows = Database::fetchAll(
            "SELECT p.user_id, p.username, p.display_name, p.guide_since, p.avatar_media_id, m.status AS avatar_status
             FROM user_profiles p
             LEFT JOIN media_files m ON m.id = p.avatar_media_id AND m.deleted_at IS NULL
             WHERE p.user_id IN ({$in})",
            $params
        );
        $levels = PointsService::levelsForUsers($userIds);
        $cards = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            $cards[$uid] = self::card($row, $levels[$uid] ?? 1);
        }
        return $cards;
    }

    public static function one(int $userId): ?array
    {
        return self::load([$userId])[$userId] ?? null;
    }

    public static function card(array $row, ?int $level = null): array
    {
        $avatar = $row['avatar_media_id'] !== null && ($row['avatar_status'] ?? 'ready') === 'ready'
            ? MediaUrl::sign((int) $row['avatar_media_id'], 'thumb')
            : null;
        return [
            'id' => (int) $row['user_id'],
            'username' => $row['username'],
            'display_name' => $row['display_name'],
            'avatar_url' => $avatar,
            // A walking-tour guide verified by the team.
            'guide' => !empty($row['guide_since']),
            'level' => $level ?? 1,
        ];
    }

    /** Placeholder for content whose author no longer has a profile. */
    public static function unknown(int $userId): array
    {
        return ['id' => $userId, 'username' => null, 'display_name' => __('social.deleted_user'), 'avatar_url' => null, 'guide' => false, 'level' => 1];
    }
}
