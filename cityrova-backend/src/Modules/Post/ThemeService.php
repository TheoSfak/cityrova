<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;

/**
 * The week's photo theme: one small idea for a photo on a walk, the same for every city, changing each Monday.
 * 52 of them follow the calendar (lang: theme.1 … theme.52). No votes and no prizes; one photo post per person a week.
 */
final class ThemeService
{
    public const COUNT = 52;
    private const ZONE = 'Europe/Athens';

    /** "2026-W52" */
    public static function week(?int $now = null): string
    {
        return (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone(self::ZONE))->format('o-\WW');
    }

    public static function valid(string $week): bool
    {
        return (bool) preg_match('/^20\d{2}-W(0[1-9]|[1-4]\d|5[0-3])$/', $week);
    }

    public static function title(string $week): string
    {
        return __('theme.' . (((int) substr($week, 6) - 1) % self::COUNT + 1));
    }

    /** GET /themes/current */
    public static function current(int $viewerId): array
    {
        $week = self::week();
        $mine = Database::fetchValue(
            'SELECT id FROM posts WHERE user_id = :u AND theme_week = :w AND deleted_at IS NULL LIMIT 1',
            ['u' => $viewerId, 'w' => $week]
        );
        [$posts] = self::posts($viewerId, $week, null, 6);
        return [
            'week' => $week,
            'title' => self::title($week),
            'my_post_id' => $mine !== null ? (int) $mine : null,
            'photos' => array_values(array_filter(array_map(static fn (array $p): ?array => isset($p['media'][0]['thumb_url'])
                ? ['post_id' => $p['id'], 'thumb_url' => $p['media'][0]['thumb_url']] : null, $posts))),
        ];
    }

    /** GET /themes/{week}/posts: from the viewer's city, the people they follow and themselves; newest first. */
    public static function posts(int $viewerId, string $week, mixed $cursor, mixed $limit): array
    {
        return PostService::themeFeed($viewerId, $week, $cursor, $limit);
    }

    /** The theme a new post may carry: this week's, with a photo, once per person. */
    public static function accept(int $userId, ?string $week, bool $hasPhoto, ?int $clubId): ?string
    {
        if ($week === null || $week === '') {
            return null;
        }
        if ($clubId !== null || !$hasPhoto) {
            throw new ValidationException(['theme' => __('theme.needs_photo')]);
        }
        if ($week !== self::week()) {
            throw new ValidationException(['theme' => __('theme.over')]);
        }
        if (Database::fetchValue('SELECT 1 FROM posts WHERE user_id = :u AND theme_week = :w AND deleted_at IS NULL LIMIT 1', ['u' => $userId, 'w' => $week])) {
            throw new ValidationException(['theme' => __('theme.once')]);
        }
        return $week;
    }
}
