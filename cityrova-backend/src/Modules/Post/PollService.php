<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;

/**
 * A question with 2 to 5 answers under a post. Asked by a club's staff in their club, and by people who have
 * organized a group walk that took place. One vote each, changeable until it ends. Results show after voting (or
 * once it is over); who voted for what is shown to nobody, the author included.
 */
final class PollService
{
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 5;
    public const MAX_LABEL = 80;
    public const DAYS = [1, 3, 7];

    /** Has organized a group walk that took place, with at least one more person. */
    public static function isOrganizer(int $userId): bool
    {
        return (bool) Database::fetchValue(
            "SELECT 1 FROM walk_events WHERE organizer_user_id = :u AND status = 'completed' AND participant_count >= 2 LIMIT 1",
            ['u' => $userId]
        );
    }

    /**
     * The poll of a new post, checked; null when it has none.
     * @return null|array{options:list<string>, days:int}
     */
    public static function validate(int $userId, mixed $poll, ?string $clubRole, string $question): ?array
    {
        if ($poll === null || $poll === [] || $poll === '') {
            return null;
        }
        if (!is_array($poll) || !is_array($poll['options'] ?? null)) {
            throw new ValidationException(['poll' => __('validation.format')]);
        }
        if (!in_array($clubRole, ['admin', 'moderator'], true) && !self::isOrganizer($userId)) {
            throw HttpException::forbidden(__('polls.not_allowed'));
        }
        if ($question === '') {
            throw new ValidationException(['text' => __('polls.question')]);
        }
        $options = [];
        foreach ($poll['options'] as $label) {
            $label = is_string($label) ? trim(preg_replace('/\s+/u', ' ', $label) ?? '') : '';
            if ($label !== '') {
                $options[mb_strtolower($label)] = $label;
            }
        }
        $options = array_values($options);
        if (count($options) < self::MIN_OPTIONS || count($options) > self::MAX_OPTIONS) {
            throw new ValidationException(['poll' => __('polls.options', ['min' => self::MIN_OPTIONS, 'max' => self::MAX_OPTIONS])]);
        }
        foreach ($options as $label) {
            if (mb_strlen($label) > self::MAX_LABEL) {
                throw new ValidationException(['poll' => __('polls.label', ['max' => self::MAX_LABEL])]);
            }
        }
        $days = (int) ($poll['days'] ?? 3);
        return ['options' => $options, 'days' => in_array($days, self::DAYS, true) ? $days : 3];
    }

    /** Inside the transaction that creates the post. */
    public static function create(int $postId, array $poll): void
    {
        Database::execute(
            'INSERT INTO polls (post_id, ends_at, created_at) VALUES (:p, UTC_TIMESTAMP() + INTERVAL :d DAY, UTC_TIMESTAMP())',
            ['p' => $postId, 'd' => $poll['days']]
        );
        foreach ($poll['options'] as $i => $label) {
            Database::insert('INSERT INTO poll_options (post_id, label, sort_order) VALUES (:p, :l, :o)', ['p' => $postId, 'l' => $label, 'o' => $i]);
        }
    }

    /** PUT /posts/{id}/vote */
    public static function vote(int $userId, int $postId, mixed $optionId): array
    {
        PostService::requireVisible($userId, $postId);
        $poll = Database::fetch('SELECT post_id, ends_at <= UTC_TIMESTAMP() AS is_over FROM polls WHERE post_id = :p', ['p' => $postId]);
        if (!$poll) {
            throw HttpException::notFound(__('posts.not_found'));
        }
        if ((int) $poll['is_over'] === 1) {
            throw new HttpException(409, 'POLL_ENDED', __('polls.ended'));
        }
        $option = Database::fetchValue('SELECT id FROM poll_options WHERE id = :o AND post_id = :p', ['o' => is_numeric($optionId) ? (int) $optionId : 0, 'p' => $postId]);
        if ($option === null) {
            throw new ValidationException(['option_id' => __('validation.in')]);
        }
        RateLimiter::enforce('poll-vote:' . $userId, 60, 600);
        Database::execute(
            'INSERT INTO poll_votes (post_id, user_id, option_id, created_at) VALUES (:p, :u, :o, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE option_id = VALUES(option_id)',
            ['p' => $postId, 'u' => $userId, 'o' => (int) $option]
        );
        return PostService::show($userId, $postId);
    }

    public static function hasVotes(int $postId): bool
    {
        return (bool) Database::fetchValue('SELECT 1 FROM poll_votes WHERE post_id = :p LIMIT 1', ['p' => $postId]);
    }

    /**
     * @param list<array> $posts post rows
     * @return array<int,array> post id => poll
     */
    public static function blocks(array $posts, int $viewerId): array
    {
        if (!$posts) {
            return [];
        }
        $author = [];
        foreach ($posts as $p) {
            $author[(int) $p['id']] = (int) $p['user_id'];
        }
        [$in, $params] = Database::in(array_keys($author), 'pb');
        $polls = [];
        foreach (Database::fetchAll("SELECT post_id, ends_at, ends_at <= UTC_TIMESTAMP() AS is_over FROM polls WHERE post_id IN ({$in})", $params) as $r) {
            $polls[(int) $r['post_id']] = ['ends_at' => iso8601($r['ends_at']), 'ended' => (int) $r['is_over'] === 1, 'my_vote' => null, 'total' => 0, 'options' => []];
        }
        if (!$polls) {
            return [];
        }
        [$in, $params] = Database::in(array_keys($polls), 'po');
        if ($viewerId) {
            foreach (Database::fetchAll("SELECT post_id, option_id FROM poll_votes WHERE user_id = :v AND post_id IN ({$in})", $params + ['v' => $viewerId]) as $r) {
                $polls[(int) $r['post_id']]['my_vote'] = (int) $r['option_id'];
            }
        }
        foreach (Database::fetchAll(
            "SELECT o.id, o.post_id, o.label, (SELECT COUNT(*) FROM poll_votes v WHERE v.option_id = o.id) AS votes
             FROM poll_options o WHERE o.post_id IN ({$in}) ORDER BY o.post_id, o.sort_order",
            $params
        ) as $o) {
            $id = (int) $o['post_id'];
            $polls[$id]['total'] += (int) $o['votes'];
            // Before voting the counts stay hidden, so nobody follows the crowd.
            $open = $polls[$id]['my_vote'] !== null || $polls[$id]['ended'] || $author[$id] === $viewerId;
            $polls[$id]['options'][] = ['id' => (int) $o['id'], 'label' => $o['label'], 'votes' => $open ? (int) $o['votes'] : null];
        }
        return $polls;
    }
}
