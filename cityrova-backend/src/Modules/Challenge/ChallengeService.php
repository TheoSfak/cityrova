<?php

declare(strict_types=1);

namespace Cityrova\Modules\Challenge;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * Challenges (Phase 8, "Advanced Challenges"): a goal over a period, met with real walks.
 *
 *  - official: set by the CITYROVA team in /admin, open to everyone, optionally one city's walks only;
 *  - club: set by a club's admins, seen and joined by its active members;
 *  - buddies: set by anyone for the Walking Buddies they invite; only invited people see it.
 *
 * Metrics: distance (metres), walks, active_minutes, active_days (days with a walk, Athens time) and
 * streak_days (longest run of consecutive such days). Progress is worked out again from the walks
 * themselves after every processed or deleted walk, so it cannot drift; only completed walks that
 * passed validation count (not "too_short", not "suspicious"), started inside the challenge's dates.
 *
 * Privacy: a leaderboard shows name and progress only, never routes or places; only people taking
 * part see it; each person chooses whether to appear (default off for official challenges, which
 * strangers join, on for club and buddies ones); blocked people never see each other.
 */
final class ChallengeService
{
    public const KINDS = ['official', 'club', 'buddies'];
    public const METRICS = ['distance', 'walks', 'active_minutes', 'active_days', 'streak_days'];
    /** Allowed goal range per metric. */
    public const GOALS = [
        'distance' => [1000, 10_000_000],
        'walks' => [1, 1000],
        'active_minutes' => [10, 100_000],
        'active_days' => [1, 366],
        'streak_days' => [2, 366],
    ];
    public const MAX_DAYS = 366;
    public const MAX_INVITES = 30;
    private const MAX_OPEN_CREATED = 10;
    private const BOARD_SIZE = 50;

    // ------------------------------------------------------------------ listing and detail

    /**
     * GET /challenges?filter=available|mine|finished
     *  available: open challenges I can see and have not joined (invitations first);
     *  mine: joined and still running; finished: joined and over (or cancelled).
     */
    public static function list(int $viewerId, array $query): array
    {
        $filter = (string) ($query['filter'] ?? 'mine');
        $params = ['v' => $viewerId, 'v2' => $viewerId, 'v3' => $viewerId, 'v4' => $viewerId, 'v5' => $viewerId];
        $visible = "(c.kind = 'official'
              OR (c.kind = 'club' AND EXISTS (SELECT 1 FROM walking_club_members m JOIN walking_clubs k ON k.id = m.club_id AND k.status = 'active'
                    WHERE m.club_id = c.club_id AND m.user_id = :v2 AND m.status = 'active'))
              OR (c.kind = 'buddies' AND (c.creator_user_id = :v3 OR p.user_id IS NOT NULL)))
            AND (c.creator_user_id IS NULL OR c.kind = 'official' OR NOT EXISTS (SELECT 1 FROM user_blocks b
                    WHERE (b.blocker_user_id = :v4 AND b.blocked_user_id = c.creator_user_id) OR (b.blocker_user_id = c.creator_user_id AND b.blocked_user_id = :v5)))";
        $state = match ($filter) {
            'available' => "c.status = 'active' AND c.ends_at > UTC_TIMESTAMP() AND (p.status IS NULL OR p.status = 'invited')",
            'finished' => "p.status = 'joined' AND (c.ends_at <= UTC_TIMESTAMP() OR c.status = 'cancelled')",
            default => "p.status = 'joined' AND c.status = 'active' AND c.ends_at > UTC_TIMESTAMP()",
        };
        $order = $filter === 'finished' ? 'c.ends_at DESC' : "(p.status = 'invited') DESC, c.ends_at ASC";
        $where = $state . ' AND ' . $visible;
        $rows = Database::fetchAll(
            "SELECT c.*, p.status AS my_status, p.progress_value AS my_progress, p.completed_at AS my_completed_at, p.show_on_leaderboard AS my_shown
             FROM challenges c
             LEFT JOIN challenge_participants p ON p.challenge_id = c.id AND p.user_id = :v
             WHERE c.status <> 'removed' AND {$where}
             ORDER BY {$order} LIMIT 100",
            $params
        );
        return self::present($rows, $viewerId);
    }

    /** GET /challenges/{id}: the challenge, my progress and (for participants) the leaderboard. */
    public static function show(int $viewerId, int $challengeId): array
    {
        $c = self::requireVisible($viewerId, $challengeId);
        $out = self::present([$c], $viewerId)[0];
        $out['leaderboard'] = $out['me']['status'] === 'joined' ? self::leaderboard($viewerId, $c) : null;
        return $out;
    }

    // ------------------------------------------------------------------ create, edit, cancel

    /** POST /challenges — a club (club admins) or buddies challenge. Official ones come from the admin. */
    public static function create(int $userId, array $input): array
    {
        $kind = (string) ($input['kind'] ?? '');
        if (!in_array($kind, ['club', 'buddies'], true)) {
            throw new ValidationException(['kind' => __('validation.in')]);
        }
        $data = self::validated($input, true);
        $clubId = null;
        if ($kind === 'club') {
            $clubId = (int) ($input['club_id'] ?? 0);
            ClubService::requireActive($clubId);
            $me = ClubService::membership($clubId, $userId);
            if (!$me || $me['status'] !== 'active' || $me['role'] !== 'admin') {
                throw HttpException::forbidden(__('challenges.club_admins_only'));
            }
        } else {
            $open = (int) Database::fetchValue(
                "SELECT COUNT(*) FROM challenges WHERE creator_user_id = :u AND kind = 'buddies' AND status = 'active' AND ends_at > UTC_TIMESTAMP()",
                ['u' => $userId]
            );
            if ($open >= self::MAX_OPEN_CREATED) {
                throw new HttpException(409, 'TOO_MANY_CHALLENGES', __('challenges.too_many', ['max' => self::MAX_OPEN_CREATED]));
            }
        }
        RateLimiter::enforce('challenge-create:' . $userId, 20, 86400);
        $invite = $kind === 'buddies' ? self::inviteIds($userId, $input['invite_ids'] ?? []) : [];
        $id = Database::transaction(static function () use ($kind, $userId, $clubId, $data, $invite): int {
            $id = self::insert($kind, $userId, $clubId, null, $data);
            // The creator takes part from the start.
            self::upsertParticipant($id, $userId, 'joined', null, true);
            foreach ($invite as $u) {
                self::upsertParticipant($id, $u, 'invited', $userId, true);
            }
            return $id;
        });
        foreach ($invite as $u) {
            NotificationService::notify($u, 'challenge_invite', $userId, ['challenge_id' => $id, 'title' => $data['title']]);
        }
        self::recomputeChallenge($id);
        return self::show($userId, $id);
    }

    /** Admin: an official challenge (open to everyone; optionally counts one city's walks only). */
    public static function createOfficial(int $adminId, array $input): int
    {
        $data = self::validated($input, true);
        $cityId = isset($input['city_id']) && $input['city_id'] !== '' ? (int) $input['city_id'] : null;
        if ($cityId !== null && !CityService::find($cityId)) {
            throw new ValidationException(['city_id' => __('validation.city')]);
        }
        return self::insert('official', $adminId, null, $cityId, $data);
    }

    /** PATCH /challenges/{id} — the creator (or, for a club challenge, a club admin) edits title and description. */
    public static function update(int $userId, int $challengeId, array $input): array
    {
        $c = self::requireManager($userId, $challengeId);
        $data = Validator::validate($input, ['title' => 'nullable|string|min:3|max:120', 'description' => 'nullable|string|max:1000']);
        $sets = [];
        $params = ['id' => $challengeId];
        foreach (['title', 'description'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $sets[] = "{$field} = :{$field}";
                $params[$field] = trim((string) $data[$field]) ?: null;
            }
        }
        if ($sets) {
            Database::execute('UPDATE challenges SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
        }
        return self::show($userId, (int) $c['id']);
    }

    public static function cancel(int $userId, int $challengeId): array
    {
        self::requireManager($userId, $challengeId);
        Database::execute("UPDATE challenges SET status = 'cancelled', updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'active'", ['id' => $challengeId]);
        return self::show($userId, $challengeId);
    }

    /** Admin: cancel or remove (moderation) any challenge, or restore a removed one. */
    public static function setStatus(int $challengeId, string $status): void
    {
        if (!in_array($status, ['active', 'cancelled', 'removed'], true)) {
            throw new ValidationException(['status' => __('validation.in')]);
        }
        Database::execute('UPDATE challenges SET status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $status, 'id' => $challengeId]);
    }

    // ------------------------------------------------------------------ taking part

    /** POST /challenges/{id}/join {show_on_leaderboard?} — also accepts an invitation. */
    public static function join(int $userId, int $challengeId, array $input): array
    {
        $c = self::requireVisible($userId, $challengeId);
        if ($c['status'] !== 'active' || strtotime($c['ends_at'] . ' UTC') <= time()) {
            throw new HttpException(409, 'CHALLENGE_CLOSED', __('challenges.closed'));
        }
        $mine = self::participant($challengeId, $userId);
        if ($c['kind'] === 'buddies' && !$mine) {
            throw HttpException::forbidden(__('challenges.invite_only'));
        }
        $shown = array_key_exists('show_on_leaderboard', $input)
            ? in_array($input['show_on_leaderboard'], [true, 1, '1', 'true'], true)
            : $c['kind'] !== 'official';
        self::upsertParticipant($challengeId, $userId, 'joined', null, $shown);
        self::recomputeFor($challengeId, [$userId]);
        return self::show($userId, $challengeId);
    }

    /** PATCH /challenges/{id}/participation {show_on_leaderboard} */
    public static function updateParticipation(int $userId, int $challengeId, array $input): array
    {
        self::requireVisible($userId, $challengeId);
        $mine = self::participant($challengeId, $userId);
        if (!$mine || $mine['status'] !== 'joined') {
            throw HttpException::notFound(__('challenges.not_joined'));
        }
        if (array_key_exists('show_on_leaderboard', $input)) {
            Database::execute(
                'UPDATE challenge_participants SET show_on_leaderboard = :s, updated_at = UTC_TIMESTAMP() WHERE challenge_id = :c AND user_id = :u',
                ['s' => in_array($input['show_on_leaderboard'], [true, 1, '1', 'true'], true) ? 1 : 0, 'c' => $challengeId, 'u' => $userId]
            );
        }
        return self::show($userId, $challengeId);
    }

    /** DELETE /challenges/{id}/participation — leave, or decline an invitation. */
    public static function leave(int $userId, int $challengeId): void
    {
        $c = self::find($challengeId);
        if (!$c) {
            throw HttpException::notFound(__('challenges.not_found'));
        }
        $deleted = Database::execute('DELETE FROM challenge_participants WHERE challenge_id = :c AND user_id = :u', ['c' => $challengeId, 'u' => $userId]);
        if ($deleted) {
            self::recount($challengeId);
        }
    }

    /** POST /challenges/{id}/invites {user_ids} — the creator of a buddies challenge invites more buddies. */
    public static function invite(int $userId, int $challengeId, array $input): array
    {
        $c = self::requireVisible($userId, $challengeId);
        if ($c['kind'] !== 'buddies' || (int) $c['creator_user_id'] !== $userId) {
            throw HttpException::forbidden(__('challenges.creator_only'));
        }
        if ($c['status'] !== 'active' || strtotime($c['ends_at'] . ' UTC') <= time()) {
            throw new HttpException(409, 'CHALLENGE_CLOSED', __('challenges.closed'));
        }
        $ids = self::inviteIds($userId, $input['user_ids'] ?? []);
        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM challenge_participants WHERE challenge_id = :c', ['c' => $challengeId]);
        if ($total + count($ids) > self::MAX_INVITES + 1) {
            throw new ValidationException(['user_ids' => __('challenges.invites_invalid', ['max' => self::MAX_INVITES])]);
        }
        $new = [];
        foreach ($ids as $u) {
            if (!self::participant($challengeId, $u)) {
                self::upsertParticipant($challengeId, $u, 'invited', $userId, true);
                $new[] = $u;
            }
        }
        foreach ($new as $u) {
            NotificationService::notify($u, 'challenge_invite', $userId, ['challenge_id' => $challengeId, 'title' => $c['title']]);
        }
        return self::show($userId, $challengeId);
    }

    // ------------------------------------------------------------------ progress

    /** After a walk is processed or deleted: recount the owner's running challenges. */
    public static function recomputeForUser(int $userId): void
    {
        $ids = array_map('intval', array_column(Database::fetchAll(
            "SELECT c.id FROM challenges c JOIN challenge_participants p ON p.challenge_id = c.id AND p.user_id = :u AND p.status = 'joined'
             WHERE c.status = 'active' AND c.ends_at > UTC_TIMESTAMP() - INTERVAL 2 DAY",
            ['u' => $userId]
        ), 'id'));
        foreach ($ids as $id) {
            self::recomputeFor($id, [$userId]);
        }
    }

    public static function recomputeChallenge(int $challengeId): void
    {
        self::recomputeFor($challengeId, array_map('intval', array_column(Database::fetchAll(
            "SELECT user_id FROM challenge_participants WHERE challenge_id = :c AND status = 'joined'",
            ['c' => $challengeId]
        ), 'user_id')));
    }

    /** Works each person's progress out from their walks; a newly met goal sends one notification. */
    public static function recomputeFor(int $challengeId, array $userIds): void
    {
        $c = self::find($challengeId);
        if (!$c || !$userIds) {
            return;
        }
        foreach ($userIds as $userId) {
            $params = ['u' => (int) $userId, 'a' => $c['starts_at'], 'b' => $c['ends_at']];
            $where = '';
            if ($c['city_id'] !== null) {
                $where = ' AND city_id = :city';
                $params['city'] = (int) $c['city_id'];
            }
            $walks = Database::fetchAll(
                "SELECT started_at, distance_meters, active_duration_seconds FROM walking_sessions
                 WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid'
                   AND started_at >= :a AND started_at < :b{$where}",
                $params
            );
            // Days are the challenge city's days, or the person's own for a challenge open to every city.
            $zone = $c['city_id'] !== null ? CityService::zoneOfCity((int) $c['city_id']) : CityService::zoneOfUser((int) $userId);
            $value = self::measure((string) $c['metric'], $walks, $zone);
            $met = $value >= (int) $c['goal_value'];
            $before = self::participant($challengeId, (int) $userId);
            if (!$before || $before['status'] !== 'joined') {
                continue;
            }
            Database::execute(
                'UPDATE challenge_participants SET progress_value = :v,
                    completed_at = CASE WHEN :met1 = 1 THEN COALESCE(completed_at, UTC_TIMESTAMP()) ELSE NULL END,
                    updated_at = UTC_TIMESTAMP()
                 WHERE challenge_id = :c AND user_id = :u',
                ['v' => $value, 'met1' => $met ? 1 : 0, 'c' => $challengeId, 'u' => (int) $userId]
            );
            if ($met && $before['completed_at'] === null) {
                NotificationService::notify((int) $userId, 'challenge_completed', null, ['challenge_id' => $challengeId, 'title' => $c['title']]);
                \Cityrova\Modules\Points\PointsService::challengeCompleted($challengeId, (int) $userId);
            }
        }
    }

    /** @param list<array{started_at:string,distance_meters:int|string,active_duration_seconds:int|string}> $walks */
    /** Days (active_days, streak_days) are calendar days in $zone; the home market's when none is given. */
    public static function measure(string $metric, array $walks, ?\DateTimeZone $zone = null): int
    {
        switch ($metric) {
            case 'distance':
                return (int) array_sum(array_map(static fn ($w) => (int) $w['distance_meters'], $walks));
            case 'walks':
                return count($walks);
            case 'active_minutes':
                return intdiv((int) array_sum(array_map(static fn ($w) => (int) $w['active_duration_seconds'], $walks)), 60);
        }
        $tz = $zone ?? CityService::zone(null);
        $days = [];
        foreach ($walks as $w) {
            $day = (new \DateTimeImmutable($w['started_at'] . ' UTC'))->setTimezone($tz)->format('Y-m-d');
            $days[$day] = true;
        }
        if ($metric === 'active_days') {
            return count($days);
        }
        // streak_days: the longest run of consecutive calendar days with a walk.
        $dates = array_keys($days);
        sort($dates);
        $best = 0;
        $run = 0;
        $prev = null;
        foreach ($dates as $d) {
            $run = $prev !== null && (new \DateTimeImmutable($prev))->modify('+1 day')->format('Y-m-d') === $d ? $run + 1 : 1;
            $best = max($best, $run);
            $prev = $d;
        }
        return $best;
    }

    /** Worker housekeeping: one last recount of challenges that ended in the past day (late uploads). */
    public static function housekeeping(): void
    {
        $ids = array_map('intval', array_column(Database::fetchAll(
            "SELECT id FROM challenges WHERE status = 'active' AND ends_at <= UTC_TIMESTAMP() AND ends_at > UTC_TIMESTAMP() - INTERVAL 1 DAY
               AND updated_at < ends_at + INTERVAL 6 HOUR LIMIT 20"
        ), 'id'));
        foreach ($ids as $id) {
            self::recomputeChallenge($id);
            Database::execute('UPDATE challenges SET updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $id]);
        }
    }

    // ------------------------------------------------------------------ account data

    /** Account deletion: the person's own buddies challenges go; their place in others goes by FK cascade. */
    public static function purgeUser(int $userId): void
    {
        Database::execute("DELETE FROM challenges WHERE creator_user_id = :u AND kind = 'buddies'", ['u' => $userId]);
        $joined = array_map('intval', array_column(Database::fetchAll(
            'SELECT challenge_id FROM challenge_participants WHERE user_id = :u',
            ['u' => $userId]
        ), 'challenge_id'));
        Database::execute('DELETE FROM challenge_participants WHERE user_id = :u', ['u' => $userId]);
        foreach ($joined as $id) {
            self::recount($id);
        }
    }

    public static function export(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'title' => $r['title'],
            'kind' => $r['kind'],
            'metric' => $r['metric'],
            'goal_value' => (int) $r['goal_value'],
            'starts_at' => iso8601($r['starts_at']),
            'ends_at' => iso8601($r['ends_at']),
            'status' => $r['status'],
            'progress_value' => (int) $r['progress_value'],
            'completed_at' => iso8601($r['completed_at']),
            'shown_on_leaderboard' => (bool) $r['show_on_leaderboard'],
        ], Database::fetchAll(
            "SELECT c.title, c.kind, c.metric, c.goal_value, c.starts_at, c.ends_at, p.status, p.progress_value, p.completed_at, p.show_on_leaderboard
             FROM challenge_participants p JOIN challenges c ON c.id = p.challenge_id WHERE p.user_id = :u ORDER BY c.starts_at",
            ['u' => $userId]
        ));
    }

    /** For reports: the challenge if the reporter can see it. */
    public static function visibleTo(int $viewerId, int $challengeId): ?array
    {
        try {
            return self::requireVisible($viewerId, $challengeId);
        } catch (HttpException) {
            return null;
        }
    }

    public static function find(int $challengeId): ?array
    {
        return Database::fetch('SELECT * FROM challenges WHERE id = :id', ['id' => $challengeId]);
    }

    // ------------------------------------------------------------------ internals

    /** 404 unless the viewer may see the challenge (removed ones are gone for everybody). */
    private static function requireVisible(int $viewerId, int $challengeId): array
    {
        $c = self::find($challengeId);
        if (!$c || $c['status'] === 'removed') {
            throw HttpException::notFound(__('challenges.not_found'));
        }
        $creator = $c['creator_user_id'] !== null ? (int) $c['creator_user_id'] : null;
        $visible = match ($c['kind']) {
            'official' => true,
            'club' => ($m = ClubService::membership((int) $c['club_id'], $viewerId)) !== null && $m['status'] === 'active'
                && ($club = ClubService::find((int) $c['club_id'])) !== null && $club['status'] === 'active',
            default => $creator === $viewerId || self::participant($challengeId, $viewerId) !== null,
        };
        if (!$visible || ($c['kind'] !== 'official' && $creator !== null && $creator !== $viewerId && GraphService::blockedEither($viewerId, $creator))) {
            throw HttpException::notFound(__('challenges.not_found'));
        }
        return $c;
    }

    private static function requireManager(int $userId, int $challengeId): array
    {
        $c = self::requireVisible($userId, $challengeId);
        $creator = $c['creator_user_id'] !== null ? (int) $c['creator_user_id'] : null;
        $clubAdmin = $c['kind'] === 'club' && ($m = ClubService::membership((int) $c['club_id'], $userId)) !== null
            && $m['status'] === 'active' && $m['role'] === 'admin';
        if ($c['kind'] === 'official' || ($creator !== $userId && !$clubAdmin)) {
            throw HttpException::forbidden(__('challenges.creator_only'));
        }
        return $c;
    }

    /** title, description, metric, goal_value and dates, checked; times stored as UTC. */
    private static function validated(array $input, bool $creating): array
    {
        $data = Validator::validate($input, [
            'title' => 'required|string|min:3|max:120',
            'description' => 'nullable|string|max:1000',
            'metric' => 'required|in:' . implode(',', self::METRICS),
            'goal_value' => 'required|int',
            'starts_at' => 'required|string',
            'ends_at' => 'required|string',
        ]);
        [$min, $max] = self::GOALS[$data['metric']];
        if ($data['goal_value'] < $min || $data['goal_value'] > $max) {
            throw new ValidationException(['goal_value' => __('challenges.goal_range', ['min' => $min, 'max' => $max])]);
        }
        $start = self::time((string) $data['starts_at'], 'starts_at');
        $end = self::time((string) $data['ends_at'], 'ends_at');
        if ($end <= $start || $end - $start > self::MAX_DAYS * 86400) {
            throw new ValidationException(['ends_at' => __('challenges.dates_invalid', ['days' => self::MAX_DAYS])]);
        }
        if ($creating && ($end <= time() || $start < time() - 86400)) {
            throw new ValidationException(['starts_at' => __('challenges.dates_past')]);
        }
        return [
            'title' => trim((string) $data['title']),
            'description' => isset($data['description']) ? (trim((string) $data['description']) ?: null) : null,
            'metric' => $data['metric'],
            'goal_value' => (int) $data['goal_value'],
            'starts_at' => gmdate('Y-m-d H:i:s', $start),
            'ends_at' => gmdate('Y-m-d H:i:s', $end),
        ];
    }

    private static function time(string $value, string $field): int
    {
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            throw new ValidationException([$field => __('validation.date')]);
        }
    }

    private static function insert(string $kind, ?int $creatorId, ?int $clubId, ?int $cityId, array $data): int
    {
        return Database::insert(
            'INSERT INTO challenges (kind, creator_user_id, club_id, city_id, title, description, metric, goal_value, starts_at, ends_at, created_at, updated_at)
             VALUES (:k, :u, :club, :city, :t, :d, :m, :g, :a, :b, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                'k' => $kind, 'u' => $creatorId, 'club' => $clubId, 'city' => $cityId, 't' => $data['title'], 'd' => $data['description'],
                'm' => $data['metric'], 'g' => $data['goal_value'], 'a' => $data['starts_at'], 'b' => $data['ends_at'],
            ]
        );
    }

    /** @return list<int> buddies of the creator, not blocked, at most MAX_INVITES */
    private static function inviteIds(int $creatorId, mixed $ids): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > self::MAX_INVITES) {
            throw new ValidationException(['invite_ids' => __('challenges.invites_invalid', ['max' => self::MAX_INVITES])]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        foreach ($ids as $id) {
            if ($id === $creatorId || !GraphService::areBuddies($creatorId, $id) || GraphService::blockedEither($creatorId, $id)) {
                throw new ValidationException(['invite_ids' => __('challenges.buddies_only')]);
            }
        }
        return $ids;
    }

    private static function upsertParticipant(int $challengeId, int $userId, string $status, ?int $invitedBy, bool $shown): void
    {
        $joined = $status === 'joined';
        Database::execute(
            'INSERT INTO challenge_participants (challenge_id, user_id, status, invited_by_user_id, show_on_leaderboard, joined_at, created_at, updated_at)
             VALUES (:c, :u, :s, :i, :sh, IF(:j1 = 1, UTC_TIMESTAMP(), NULL), UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE status = IF(:j2 = 1, \'joined\', status), show_on_leaderboard = IF(:j3 = 1, VALUES(show_on_leaderboard), show_on_leaderboard),
                joined_at = IF(:j4 = 1, COALESCE(joined_at, UTC_TIMESTAMP()), joined_at), updated_at = UTC_TIMESTAMP()',
            ['c' => $challengeId, 'u' => $userId, 's' => $status, 'i' => $invitedBy, 'sh' => $shown ? 1 : 0,
             'j1' => $joined ? 1 : 0, 'j2' => $joined ? 1 : 0, 'j3' => $joined ? 1 : 0, 'j4' => $joined ? 1 : 0]
        );
        self::recount($challengeId);
    }

    private static function recount(int $challengeId): void
    {
        Database::execute(
            "UPDATE challenges SET participant_count = (SELECT COUNT(*) FROM challenge_participants WHERE challenge_id = :c1 AND status = 'joined') WHERE id = :c2",
            ['c1' => $challengeId, 'c2' => $challengeId]
        );
    }

    private static function participant(int $challengeId, int $userId): ?array
    {
        return Database::fetch('SELECT * FROM challenge_participants WHERE challenge_id = :c AND user_id = :u', ['c' => $challengeId, 'u' => $userId]);
    }

    /** Top of the board (people who chose to appear, blocked ones left out) and my own rank. */
    private static function leaderboard(int $viewerId, array $c): array
    {
        $challengeId = (int) $c['id'];
        $notBlocked = GraphService::notBlockedSql('p.user_id', $viewerId);
        $rows = Database::fetchAll(
            "SELECT p.user_id, p.progress_value, p.completed_at FROM challenge_participants p
             JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.challenge_id = :c AND p.status = 'joined' AND (p.show_on_leaderboard = 1 OR p.user_id = :v){$notBlocked}
             ORDER BY p.progress_value DESC, p.completed_at IS NULL, p.completed_at ASC, p.joined_at ASC LIMIT " . self::BOARD_SIZE,
            ['c' => $challengeId, 'v' => $viewerId] + GraphService::notBlockedParams($viewerId)
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        $goal = (int) $c['goal_value'];
        $entries = [];
        $rank = 0;
        foreach ($rows as $r) {
            $rank++;
            $entries[] = [
                'rank' => $rank,
                'user' => $cards[(int) $r['user_id']] ?? UserCards::unknown((int) $r['user_id']),
                'progress_value' => (int) $r['progress_value'],
                'percent' => min(100, (int) floor(100 * (int) $r['progress_value'] / max(1, $goal))),
                'completed' => $r['completed_at'] !== null,
                'is_me' => (int) $r['user_id'] === $viewerId,
            ];
        }
        $mine = self::participant($challengeId, $viewerId);
        $myRank = $mine ? 1 + (int) Database::fetchValue(
            "SELECT COUNT(*) FROM challenge_participants WHERE challenge_id = :c AND status = 'joined' AND show_on_leaderboard = 1 AND progress_value > :p",
            ['c' => $challengeId, 'p' => (int) $mine['progress_value']]
        ) : null;
        return ['entries' => $entries, 'my_rank' => $myRank, 'shown' => (int) Database::fetchValue(
            "SELECT COUNT(*) FROM challenge_participants WHERE challenge_id = :c AND status = 'joined' AND show_on_leaderboard = 1",
            ['c' => $challengeId]
        )];
    }

    private static function present(array $rows, int $viewerId): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        [$in, $params] = Database::in($ids, 'ch');
        $mine = [];
        foreach (Database::fetchAll("SELECT * FROM challenge_participants WHERE user_id = :v AND challenge_id IN ({$in})", $params + ['v' => $viewerId]) as $p) {
            $mine[(int) $p['challenge_id']] = $p;
        }
        $creators = UserCards::load(array_values(array_filter(array_map(static fn ($r) => $r['kind'] !== 'official' ? (int) $r['creator_user_id'] : 0, $rows))));
        $clubs = [];
        foreach (array_unique(array_filter(array_map(static fn ($r) => (int) $r['club_id'], $rows))) as $clubId) {
            $club = ClubService::find($clubId);
            $clubs[$clubId] = $club ? ['id' => (int) $club['id'], 'name' => $club['name'], 'slug' => $club['slug']] : null;
        }
        $now = time();
        return array_map(static function (array $c) use ($mine, $creators, $clubs, $viewerId, $now): array {
            $id = (int) $c['id'];
            $p = $mine[$id] ?? null;
            $ended = strtotime($c['ends_at'] . ' UTC') <= $now;
            $creatorId = $c['creator_user_id'] !== null ? (int) $c['creator_user_id'] : null;
            $state = $c['status'] === 'cancelled' ? 'cancelled' : ($ended ? 'ended' : (strtotime($c['starts_at'] . ' UTC') > $now ? 'upcoming' : 'running'));
            $city = $c['city_id'] !== null ? CityService::find((int) $c['city_id']) : null;
            $progress = (int) ($p['progress_value'] ?? 0);
            return [
                'id' => $id,
                'kind' => $c['kind'],
                'title' => $c['title'],
                'description' => $c['description'],
                'metric' => $c['metric'],
                'goal_value' => (int) $c['goal_value'],
                'starts_at' => iso8601($c['starts_at']),
                'ends_at' => iso8601($c['ends_at']),
                'state' => $state,
                'city' => $city ? ['id' => (int) $city['id'], 'name' => $city['name']] : null,
                'club' => $c['club_id'] !== null ? ($clubs[(int) $c['club_id']] ?? null) : null,
                'creator' => $c['kind'] === 'official' || $creatorId === null ? null : ($creators[$creatorId] ?? UserCards::unknown($creatorId)),
                'participant_count' => (int) $c['participant_count'],
                'me' => [
                    'status' => $p['status'] ?? 'none',
                    'progress_value' => $progress,
                    'percent' => min(100, (int) floor(100 * $progress / max(1, (int) $c['goal_value']))),
                    'completed' => ($p['completed_at'] ?? null) !== null,
                    'completed_at' => iso8601($p['completed_at'] ?? null),
                    'show_on_leaderboard' => (bool) ($p['show_on_leaderboard'] ?? false),
                ],
                'can_join' => $state !== 'ended' && $state !== 'cancelled' && ($p['status'] ?? null) !== 'joined'
                    && ($c['kind'] !== 'buddies' || $p !== null),
                'can_manage' => $c['kind'] !== 'official' && $creatorId === $viewerId,
                'can_invite' => $c['kind'] === 'buddies' && $creatorId === $viewerId && $state !== 'ended' && $state !== 'cancelled',
            ];
        }, $rows);
    }
}
