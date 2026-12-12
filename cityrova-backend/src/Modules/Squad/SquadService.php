<?php

declare(strict_types=1);

namespace Cityrova\Modules\Squad;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * Squads ("Παρέες"): 2 to 5 Walking Buddies with one shared weekly goal. Cooperative, never a ranking.
 *
 *  - Every active member's validated walks of the week add up (only completed walks that passed the
 *    recording check, started inside the week), like everywhere else in CITYROVA.
 *  - The week is met when the pooled distance reaches the goal, at least two people are in the squad,
 *    and everyone who was in it when the week began walked at least once. Someone who joins mid-week
 *    helps but is not waited for.
 *  - A met week stays met (deleting a walk later takes nothing back). Members who walked that week are
 *    credited: squad_week points and their own squad record for achievements.
 *  - Weeks run Monday to Monday in the squad's time zone (the creator's city's, fixed at creation).
 *    A week is closed CLOSE_GRACE_HOURS after it ends, so walks uploaded late still count.
 *  - The streak is the number of weeks met in a row. A missed week ends it, unless the squad has not
 *    used its rest week that calendar month: then the week counts as rested and the streak goes on.
 *  - A member can nudge another who has not walked this week, once a day.
 *
 * Privacy: only members (and people invited) see a squad. They see each other's kilometres this week
 * and whether each walked, never routes, places or times. Blocking someone removes them from squads
 * shared with the person who blocked them.
 */
final class SquadService
{
    public const MAX_MEMBERS = 5;           // active and invited together
    public const MIN_MEMBERS = 2;           // a week counts only with company
    public const MAX_SQUADS = 3;            // active memberships per person
    public const GOAL_MIN = 5000;
    public const GOAL_MAX = 200000;
    public const GOAL_DEFAULT = 20000;
    public const CLOSE_GRACE_HOURS = 12;
    public const HISTORY_WEEKS = 8;
    public const FRIDAY_NUDGE_HOUR = 17;    // Friday afternoon, in the squad's own time zone
    public const FRIDAY_NUDGE_STATE_PREFIX = 'squad.friday_nudge:';
    /** The squad's sign: one of these, so a name is the only free text. */
    public const EMOJIS = ['🦁', '🐢', '🦊', '🐬', '🦉', '🌵', '🍋', '🔥', '⚡', '🌊', '🌻', '🚀'];

    // ------------------------------------------------------------------ listing and detail

    /** GET /squads: the squads I am in and the ones I am invited to, invitations first. */
    public static function list(int $viewerId): array
    {
        $rows = Database::fetchAll(
            "SELECT s.*, m.status AS my_status, m.invited_by_user_id FROM squads s
             JOIN squad_members m ON m.squad_id = s.id AND m.user_id = :v
             WHERE s.status = 'active'
             ORDER BY (m.status = 'invited') DESC, s.id",
            ['v' => $viewerId]
        );
        $inviters = UserCards::load(array_values(array_filter(array_map(static fn ($r) => (int) $r['invited_by_user_id'], $rows))));
        $out = [];
        foreach ($rows as $s) {
            $week = self::weekStart($s);
            $members = self::members((int) $s['id']);
            $stats = self::memberWeek($s, $week, $members);
            $row = self::touchWeeks($s, $week);
            $waiting = [];
            foreach ($members as $m) {
                if ($m['status'] === 'active' && self::required($m, $s, $week) && ($stats[(int) $m['user_id']]['walks'] ?? 0) === 0) {
                    $waiting[] = (int) $m['user_id'];
                }
            }
            $cards = UserCards::load(array_slice($waiting, 0, 3));
            $meters = array_sum(array_column($stats, 'meters'));
            $out[] = [
                'id' => (int) $s['id'],
                'name' => $s['name'],
                'emoji' => $s['emoji'],
                'my_status' => $s['my_status'],
                'invited_by' => $s['my_status'] === 'invited' && $s['invited_by_user_id'] !== null ? ($inviters[(int) $s['invited_by_user_id']] ?? null) : null,
                'member_count' => count(array_filter($members, static fn ($m) => $m['status'] === 'active')),
                'week' => self::weekOut($s, $row, $week, $meters),
                'streak' => self::streak($s, $week),
                'waiting_on' => array_values(array_map(static fn (int $id) => $cards[$id] ?? UserCards::unknown($id), array_slice($waiting, 0, 3))),
                'waiting_count' => count($waiting),
            ];
        }
        return $out;
    }

    /** GET /squads/{id}: the week, the members, the streak and the last weeks. */
    public static function show(int $viewerId, int $squadId): array
    {
        $s = self::requireVisible($viewerId, $squadId);
        $week = self::weekStart($s);
        $members = self::members($squadId);
        $stats = self::memberWeek($s, $week, $members);
        $row = self::touchWeeks($s, $week);
        $me = self::member($members, $viewerId);
        $today = self::today($s);
        $nudged = array_map('intval', array_column(Database::fetchAll(
            'SELECT to_user_id FROM squad_nudges WHERE squad_id = :s AND from_user_id = :u AND local_day = :d',
            ['s' => $squadId, 'u' => $viewerId, 'd' => $today]
        ), 'to_user_id'));
        $cards = UserCards::load(array_map(static fn ($m) => (int) $m['user_id'], $members));
        $list = [];
        foreach ($members as $m) {
            $uid = (int) $m['user_id'];
            $walks = $stats[$uid]['walks'] ?? 0;
            $active = $m['status'] === 'active';
            $list[] = [
                'user' => $cards[$uid] ?? UserCards::unknown($uid),
                'status' => $m['status'],
                'role' => $uid === (int) $s['owner_user_id'] ? 'owner' : 'member',
                'is_me' => $uid === $viewerId,
                'week_meters' => $active ? ($stats[$uid]['meters'] ?? 0) : 0,
                'walked' => $active && $walks > 0,
                'required' => $active && self::required($m, $s, $week),
                'nudged_today' => in_array($uid, $nudged, true),
                'can_nudge' => $me['status'] === 'active' && $active && $uid !== $viewerId && $walks === 0 && !in_array($uid, $nudged, true),
            ];
        }
        // Owner first, then the active ones by the week's kilometres, the invited last.
        usort($list, static fn ($a, $b) => [$a['status'] !== 'active', $a['role'] !== 'owner', -$a['week_meters']]
            <=> [$b['status'] !== 'active', $b['role'] !== 'owner', -$b['week_meters']]);
        $meters = array_sum(array_column($stats, 'meters'));
        $history = array_map(static fn (array $w): array => [
            'week_start' => $w['week_start'],
            'result' => $w['result'],
            'meters' => (int) $w['meters'],
            'goal_meters' => (int) $w['goal_meters'],
        ], Database::fetchAll(
            'SELECT week_start, result, meters, goal_meters FROM squad_weeks WHERE squad_id = :s AND week_start < :w ORDER BY week_start DESC LIMIT ' . self::HISTORY_WEEKS,
            ['s' => $squadId, 'w' => $week]
        ));
        $activeCount = count(array_filter($members, static fn ($m) => $m['status'] === 'active'));
        return [
            'id' => (int) $s['id'],
            'name' => $s['name'],
            'emoji' => $s['emoji'],
            'next_goal_meters' => (int) $s['weekly_goal_meters'],
            'week' => self::weekOut($s, $row, $week, $meters),
            'streak' => self::streak($s, $week),
            'best_streak' => (int) $s['best_streak_weeks'],
            'rest_available' => self::restAvailable($squadId, $week),
            'history' => $history,
            'members' => $list,
            'active_count' => $activeCount,
            'min_members' => self::MIN_MEMBERS,
            'max_members' => self::MAX_MEMBERS,
            'me' => ['status' => $me['status'], 'role' => $viewerId === (int) $s['owner_user_id'] ? 'owner' : 'member'],
            'can_manage' => $me['status'] === 'active' && $viewerId === (int) $s['owner_user_id'],
            'can_invite' => $me['status'] === 'active' && count($members) < self::MAX_MEMBERS,
        ];
    }

    // ------------------------------------------------------------------ create, edit

    /** POST /squads {name, emoji, weekly_goal_meters?, invite_ids?} — the creator owns it and is its first member. */
    public static function create(int $userId, array $input): array
    {
        $data = self::validated($input, true);
        $invite = self::inviteIds($userId, $input['invite_ids'] ?? [], self::MAX_MEMBERS - 1);
        if (self::activeCount($userId) >= self::MAX_SQUADS) {
            throw new HttpException(409, 'TOO_MANY_SQUADS', __('squads.too_many', ['max' => self::MAX_SQUADS]));
        }
        RateLimiter::enforce('squad-create:' . $userId, 10, 86400);
        $zone = CityService::zoneOfUser($userId)->getName();
        $id = Database::transaction(static function () use ($userId, $data, $invite, $zone): int {
            $id = Database::insert(
                'INSERT INTO squads (owner_user_id, name, emoji, weekly_goal_meters, timezone, created_at, updated_at)
                 VALUES (:u, :n, :e, :g, :z, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                ['u' => $userId, 'n' => $data['name'], 'e' => $data['emoji'], 'g' => $data['weekly_goal_meters'] ?? self::GOAL_DEFAULT, 'z' => $zone]
            );
            Database::execute(
                "INSERT INTO squad_members (squad_id, user_id, status, joined_at, created_at) VALUES (:s, :u, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                ['s' => $id, 'u' => $userId]
            );
            foreach ($invite as $u) {
                self::insertInvite($id, $u, $userId);
            }
            return $id;
        });
        foreach ($invite as $u) {
            NotificationService::notify($u, 'squad_invite', $userId, ['squad_id' => $id, 'title' => $data['name']]);
        }
        return self::show($userId, $id);
    }

    /** PATCH /squads/{id} {name?, emoji?, weekly_goal_meters?} — the owner. A new goal applies from next week. */
    public static function update(int $userId, int $squadId, array $input): array
    {
        $s = self::requireOwner($userId, $squadId);
        $data = self::validated($input, false);
        if (!$data) {
            return self::show($userId, $squadId);
        }
        // This week keeps the goal it started with.
        self::ensureWeek($s, self::weekStart($s));
        $sets = [];
        $params = ['id' => $squadId];
        foreach ($data as $field => $value) {
            $sets[] = "{$field} = :{$field}";
            $params[$field] = $value;
        }
        Database::execute('UPDATE squads SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
        return self::show($userId, $squadId);
    }

    // ------------------------------------------------------------------ membership

    /** POST /squads/{id}/join — accepts an invitation. */
    public static function join(int $userId, int $squadId): array
    {
        $s = self::requireVisible($userId, $squadId);
        $mine = self::row($squadId, $userId);
        if ($mine['status'] === 'active') {
            return self::show($userId, $squadId);
        }
        if (self::activeCount($userId) >= self::MAX_SQUADS) {
            throw new HttpException(409, 'TOO_MANY_SQUADS', __('squads.too_many', ['max' => self::MAX_SQUADS]));
        }
        Database::execute(
            "UPDATE squad_members SET status = 'active', joined_at = UTC_TIMESTAMP() WHERE squad_id = :s AND user_id = :u AND status = 'invited'",
            ['s' => $squadId, 'u' => $userId]
        );
        if ($mine['invited_by_user_id'] !== null) {
            NotificationService::notify((int) $mine['invited_by_user_id'], 'squad_joined', $userId, ['squad_id' => $squadId, 'title' => $s['name']]);
        }
        self::recompute($squadId, self::weekStart($s));
        return self::show($userId, $squadId);
    }

    /** DELETE /squads/{id}/membership — leave, or decline an invitation. Only ever the caller's own row. */
    public static function leave(int $userId, int $squadId): void
    {
        if (self::row($squadId, $userId) !== null) {
            self::removeMember($squadId, $userId);
        }
    }

    /** POST /squads/{id}/invites {user_ids} — any member invites their own Walking Buddies. */
    public static function invite(int $userId, int $squadId, array $input): array
    {
        $s = self::requireActiveMember($userId, $squadId);
        $taken = (int) Database::fetchValue('SELECT COUNT(*) FROM squad_members WHERE squad_id = :s', ['s' => $squadId]);
        $ids = self::inviteIds($userId, $input['user_ids'] ?? [], self::MAX_MEMBERS - $taken, $squadId);
        $new = [];
        foreach ($ids as $u) {
            if (self::row($squadId, $u) === null) {
                self::insertInvite($squadId, $u, $userId);
                $new[] = $u;
            }
        }
        foreach ($new as $u) {
            NotificationService::notify($u, 'squad_invite', $userId, ['squad_id' => $squadId, 'title' => $s['name']]);
        }
        return self::show($userId, $squadId);
    }

    /** DELETE /squads/{id}/members/{userId} — the owner removes a member or takes back an invitation. */
    public static function remove(int $userId, int $squadId, int $memberId): array
    {
        self::requireOwner($userId, $squadId);
        if ($memberId === $userId) {
            throw new ValidationException(['user_id' => __('squads.not_yourself')]);
        }
        if (self::row($squadId, $memberId) === null) {
            throw HttpException::notFound(__('squads.member_not_found'));
        }
        self::removeMember($squadId, $memberId);
        return self::show($userId, $squadId);
    }

    /** POST /squads/{id}/nudge {user_id} — "👋 Πάμε;" to a member who has not walked this week, once a day. */
    public static function nudge(int $userId, int $squadId, array $input): array
    {
        $s = self::requireActiveMember($userId, $squadId);
        $targetId = (int) ($input['user_id'] ?? 0);
        $target = self::row($squadId, $targetId);
        if ($targetId === $userId || $target === null || $target['status'] !== 'active') {
            throw new ValidationException(['user_id' => __('squads.member_not_found')]);
        }
        $week = self::weekStart($s);
        $stats = self::memberWeek($s, $week, [$target]);
        if (($stats[$targetId]['walks'] ?? 0) > 0) {
            throw new HttpException(409, 'ALREADY_WALKED', __('squads.already_walked'));
        }
        RateLimiter::enforce('squad-nudge:' . $userId, 30, 86400);
        $added = Database::execute(
            'INSERT IGNORE INTO squad_nudges (squad_id, from_user_id, to_user_id, local_day, created_at) VALUES (:s, :f, :t, :d, UTC_TIMESTAMP())',
            ['s' => $squadId, 'f' => $userId, 't' => $targetId, 'd' => self::today($s)]
        );
        if ($added === 0) {
            throw new HttpException(409, 'ALREADY_NUDGED', __('squads.already_nudged'));
        }
        NotificationService::notify($targetId, 'squad_nudge', $userId, ['squad_id' => $squadId, 'title' => $s['name']]);
        return self::show($userId, $squadId);
    }

    // ------------------------------------------------------------------ the week

    /** After one of the person's walks was processed or deleted: their squads' current and unclosed last week. */
    public static function walkChanged(int $userId): void
    {
        foreach (Database::fetchAll(
            "SELECT s.* FROM squads s JOIN squad_members m ON m.squad_id = s.id AND m.user_id = :u AND m.status = 'active'
             WHERE s.status = 'active'",
            ['u' => $userId]
        ) as $s) {
            $week = self::weekStart($s);
            $previous = self::shiftWeek($week, -1);
            $open = Database::fetchValue('SELECT closed_at FROM squad_weeks WHERE squad_id = :s AND week_start = :w', ['s' => (int) $s['id'], 'w' => $previous]);
            if ($open === null && self::existedDuring($s, $previous)) {
                // Not closed yet (or no row): a walk recorded offline last week still counts there.
                self::recompute((int) $s['id'], $previous);
            }
            self::recompute((int) $s['id'], $week);
        }
    }

    /**
     * Works the week out again from the members' walks. When it is newly met: the squad is told, and the
     * members who walked are credited. Members who walk later that week are credited too. Never undoes a met week.
     */
    public static function recompute(int $squadId, string $week): void
    {
        $s = self::find($squadId);
        if (!$s || $s['status'] !== 'active') {
            return;
        }
        $row = self::ensureWeek($s, $week);
        $members = array_values(array_filter(self::members($squadId), static fn ($m) => $m['status'] === 'active'));
        $stats = self::memberWeek($s, $week, $members);
        $meters = array_sum(array_column($stats, 'meters'));
        $everyone = true;
        foreach ($members as $m) {
            if (self::required($m, $s, $week) && ($stats[(int) $m['user_id']]['walks'] ?? 0) === 0) {
                $everyone = false;
            }
        }
        $met = $row['met_at'] !== null
            || ($row['closed_at'] === null && count($members) >= self::MIN_MEMBERS && $meters >= (int) $row['goal_meters'] && $everyone);
        $newlyMet = $met && $row['met_at'] === null
            && Database::execute(
                "UPDATE squad_weeks SET result = 'met', met_at = UTC_TIMESTAMP(), meters = :m, updated_at = UTC_TIMESTAMP()
                 WHERE squad_id = :s AND week_start = :w AND met_at IS NULL",
                ['m' => $meters, 's' => $squadId, 'w' => $week]
            ) > 0;
        if (!$newlyMet && $row['closed_at'] === null) {
            Database::execute(
                'UPDATE squad_weeks SET meters = :m, updated_at = UTC_TIMESTAMP() WHERE squad_id = :s AND week_start = :w',
                ['m' => $meters, 's' => $squadId, 'w' => $week]
            );
        }
        if (!$met) {
            return;
        }
        // Everyone who walked that week gets the squad week, once.
        $credited = [];
        foreach ($members as $m) {
            $uid = (int) $m['user_id'];
            if (($stats[$uid]['walks'] ?? 0) === 0) {
                continue;
            }
            if (Database::execute(
                'INSERT IGNORE INTO squad_week_credits (squad_id, week_start, user_id, created_at) VALUES (:s, :w, :u, UTC_TIMESTAMP())',
                ['s' => $squadId, 'w' => $week, 'u' => $uid]
            ) > 0) {
                PointsService::award($uid, 'squad_week', 'squad', $squadId, $squadId . ':' . $week);
                $credited[] = $uid;
            }
        }
        if ($newlyMet) {
            $streak = self::streak($s, self::weekStart($s));
            if ($streak > (int) $s['best_streak_weeks']) {
                Database::execute('UPDATE squads SET best_streak_weeks = :b WHERE id = :id AND best_streak_weeks < :b2', ['b' => $streak, 'b2' => $streak, 'id' => $squadId]);
            }
            foreach ($members as $m) {
                NotificationService::notify((int) $m['user_id'], 'squad_week_met', null, ['squad_id' => $squadId, 'title' => $s['name'], 'streak' => $streak]);
            }
        }
        AchievementService::checkMany($credited);
    }

    /**
     * Worker housekeeping: closes last week of every active squad once its grace time has passed. A week not
     * met is "rested" when the streak was running and the squad has not rested yet that calendar month,
     * otherwise "missed".
     */
    public static function housekeeping(int $limit = 500): int
    {
        $closed = 0;
        foreach (Database::fetchAll("SELECT * FROM squads WHERE status = 'active' ORDER BY id LIMIT " . max(1, $limit)) as $s) {
            $previous = self::shiftWeek(self::weekStart($s), -1);
            [, $end] = self::range($s, $previous);
            if (strtotime($end . ' UTC') + self::CLOSE_GRACE_HOURS * 3600 > time() || !self::existedDuring($s, $previous)) {
                continue;
            }
            $closedAt = Database::fetchValue('SELECT closed_at FROM squad_weeks WHERE squad_id = :s AND week_start = :w', ['s' => (int) $s['id'], 'w' => $previous]);
            if ($closedAt !== null) {
                continue;
            }
            self::closeWeek($s, $previous);
            $closed++;
        }
        return $closed;
    }

    /**
     * Worker housekeeping, once a day per squad: Friday afternoon (the squad's own time zone), a squad
     * still short of its weekly goal tells its active members how far there is to go, e.g. "18 km to go!".
     * A squad that already met the week, or has too few active members, is left alone.
     */
    public static function fridayNudge(?\DateTimeImmutable $utcNow = null, int $limit = 500): int
    {
        $utcNow ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $sent = 0;
        foreach (Database::fetchAll("SELECT * FROM squads WHERE status = 'active' ORDER BY id LIMIT " . max(1, $limit)) as $s) {
            $zone = CityService::zone($s['timezone'] ?? null);
            $now = $utcNow->setTimezone($zone);
            if ((int) $now->format('N') !== 5 || (int) $now->format('G') < self::FRIDAY_NUDGE_HOUR) {
                continue;
            }
            $day = $now->format('Y-m-d');
            $key = self::FRIDAY_NUDGE_STATE_PREFIX . (int) $s['id'];
            if (Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => $key]) === $day) {
                continue;
            }
            Database::execute(
                'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()',
                ['k' => $key, 'v' => $day]
            );
            $week = self::weekStart($s);
            $row = self::touchWeeks($s, $week);
            if ($row['met_at'] !== null) {
                continue;
            }
            $members = array_values(array_filter(self::members((int) $s['id']), static fn (array $m): bool => $m['status'] === 'active'));
            if (count($members) < self::MIN_MEMBERS) {
                continue;
            }
            $stats = self::memberWeek($s, $week, $members);
            $meters = array_sum(array_column($stats, 'meters'));
            $remaining = (int) $row['goal_meters'] - $meters;
            if ($remaining <= 0) {
                continue;
            }
            $gapKm = round($remaining / 1000, 1);
            foreach ($members as $m) {
                NotificationService::notify((int) $m['user_id'], 'squad_week_reminder', null, [
                    'squad_id' => (int) $s['id'], 'title' => $s['name'], 'gap' => $gapKm,
                ]);
                $sent++;
            }
        }
        return $sent;
    }

    public static function closeWeek(array $s, string $week): void
    {
        $squadId = (int) $s['id'];
        self::recompute($squadId, $week);
        $row = self::ensureWeek($s, $week);
        if ($row['closed_at'] !== null) {
            return;
        }
        $result = 'met';
        if ($row['met_at'] === null) {
            $before = self::streak($s, $week, true);
            $result = $before > 0 && self::restAvailable($squadId, $week) ? 'rested' : 'missed';
        }
        Database::execute(
            'UPDATE squad_weeks SET result = :r, closed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE squad_id = :s AND week_start = :w AND closed_at IS NULL',
            ['r' => $result, 's' => $squadId, 'w' => $week]
        );
    }

    /**
     * Weeks met in a row up to $week. The week itself adds one when met and breaks nothing while it is
     * still running; earlier weeks count when met, are passed over when rested or not closed yet, and a
     * missed week or a week without a row ends the run. $before: only the weeks before $week.
     */
    public static function streak(array $s, string $week, bool $before = false): int
    {
        $rows = [];
        foreach (Database::fetchAll(
            'SELECT week_start, result, met_at, closed_at FROM squad_weeks WHERE squad_id = :s AND week_start <= :w ORDER BY week_start DESC LIMIT 400',
            ['s' => (int) $s['id'], 'w' => $week]
        ) as $r) {
            $rows[$r['week_start']] = $r;
        }
        $n = 0;
        $expected = $week;
        $first = true;
        while (true) {
            $r = $rows[$expected] ?? null;
            if ($first) {
                $first = false;
                if (!$before && $r && $r['met_at'] !== null) {
                    $n++;
                }
                $expected = self::shiftWeek($expected, -1);
                continue;
            }
            if ($r === null || $r['result'] === 'missed') {
                break;
            }
            if ($r['met_at'] !== null) {
                $n++;
            }
            $expected = self::shiftWeek($expected, -1);
        }
        return $n;
    }

    // ------------------------------------------------------------------ blocks and account data

    /** A block: the two are not left in one squad. The blocked person leaves; an invitation to the blocker is withdrawn. */
    public static function forgetBetween(int $blockerId, int $blockedId): void
    {
        foreach (Database::fetchAll(
            'SELECT a.squad_id, a.status AS blocker_status FROM squad_members a
             JOIN squad_members b ON b.squad_id = a.squad_id AND b.user_id = :b
             WHERE a.user_id = :a',
            ['a' => $blockerId, 'b' => $blockedId]
        ) as $r) {
            self::removeMember((int) $r['squad_id'], $r['blocker_status'] === 'invited' ? $blockerId : $blockedId);
        }
    }

    /** Account deletion: the person leaves every squad (ownership passes on; an empty squad is archived). */
    public static function purgeUser(int $userId): void
    {
        foreach (Database::fetchAll('SELECT squad_id FROM squad_members WHERE user_id = :u', ['u' => $userId]) as $r) {
            self::removeMember((int) $r['squad_id'], $userId);
        }
        Database::execute('DELETE FROM squad_week_credits WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM squad_nudges WHERE from_user_id = :u1 OR to_user_id = :u2', ['u1' => $userId, 'u2' => $userId]);
    }

    public static function export(int $userId): array
    {
        return [
            'memberships' => array_map(static fn (array $r): array => [
                'squad' => $r['name'],
                'status' => $r['status'],
                'owner' => (int) $r['owner_user_id'] === $userId,
                'joined_at' => iso8601($r['joined_at']),
            ], Database::fetchAll(
                'SELECT s.name, s.owner_user_id, m.status, m.joined_at FROM squad_members m JOIN squads s ON s.id = m.squad_id WHERE m.user_id = :u ORDER BY s.id',
                ['u' => $userId]
            )),
            'weeks_met' => array_map(static fn (array $r): array => ['squad' => $r['name'], 'week_start' => $r['week_start']], Database::fetchAll(
                'SELECT s.name, c.week_start FROM squad_week_credits c JOIN squads s ON s.id = c.squad_id WHERE c.user_id = :u ORDER BY c.week_start',
                ['u' => $userId]
            )),
            'nudges_sent' => (int) Database::fetchValue('SELECT COUNT(*) FROM squad_nudges WHERE from_user_id = :u', ['u' => $userId]),
        ];
    }

    /** Achievements: weeks the person's squads met while they walked, and the longest run of such weeks. */
    public static function stats(int $userId): array
    {
        $weeks = array_values(array_unique(array_column(Database::fetchAll(
            'SELECT week_start FROM squad_week_credits WHERE user_id = :u ORDER BY week_start',
            ['u' => $userId]
        ), 'week_start')));
        $best = 0;
        $run = 0;
        $prev = null;
        foreach ($weeks as $w) {
            $run = $prev !== null && self::shiftWeek($prev, 1) === $w ? $run + 1 : 1;
            $best = max($best, $run);
            $prev = $w;
        }
        return ['squad_weeks' => count($weeks), 'squad_streak' => $best];
    }

    /** For the walk invitation shortcut and tests. */
    public static function find(int $squadId): ?array
    {
        return Database::fetch('SELECT * FROM squads WHERE id = :id', ['id' => $squadId]);
    }

    /** Monday of the week the moment is in, in the squad's zone ('Y-m-d'). */
    public static function weekStart(array $s, ?int $at = null): string
    {
        $zone = CityService::zone($s['timezone'] ?? null);
        return (new \DateTimeImmutable('@' . ($at ?? time())))->setTimezone($zone)->modify('monday this week')->format('Y-m-d');
    }

    // ------------------------------------------------------------------ internals

    private static function validated(array $input, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('name', $input)) {
            $name = is_string($input['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input['name'])) : '';
            if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
                throw new ValidationException(['name' => __('squads.name_invalid')]);
            }
            $out['name'] = $name;
        }
        if ($creating || array_key_exists('emoji', $input)) {
            $emoji = $input['emoji'] ?? ($creating ? self::EMOJIS[0] : null);
            if (!is_string($emoji) || !in_array($emoji, self::EMOJIS, true)) {
                throw new ValidationException(['emoji' => __('validation.in')]);
            }
            $out['emoji'] = $emoji;
        }
        if (array_key_exists('weekly_goal_meters', $input)) {
            $goal = $input['weekly_goal_meters'];
            if (!is_int($goal) && !(is_string($goal) && preg_match('/^\d+$/', $goal))) {
                throw new ValidationException(['weekly_goal_meters' => __('validation.int')]);
            }
            $goal = (int) $goal;
            if ($goal < self::GOAL_MIN || $goal > self::GOAL_MAX) {
                throw new ValidationException(['weekly_goal_meters' => __('squads.goal_range', ['min' => self::GOAL_MIN / 1000, 'max' => self::GOAL_MAX / 1000])]);
            }
            $out['weekly_goal_meters'] = $goal;
        }
        return $out;
    }

    /** @return list<int> the inviter's Walking Buddies, not blocked with anyone in the squad, at most $room */
    private static function inviteIds(int $inviterId, mixed $ids, int $room, ?int $squadId = null): array
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            throw new ValidationException(['user_ids' => __('squads.invites_invalid', ['max' => self::MAX_MEMBERS - 1])]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > max(0, $room)) {
            throw new ValidationException(['user_ids' => __('squads.full', ['max' => self::MAX_MEMBERS])]);
        }
        $others = $squadId !== null ? array_map(static fn ($m) => (int) $m['user_id'], self::members($squadId)) : [];
        foreach ($ids as $id) {
            if ($id === $inviterId || !GraphService::areBuddies($inviterId, $id) || GraphService::blockedEither($inviterId, $id)) {
                throw new ValidationException(['user_ids' => __('squads.buddies_only')]);
            }
            foreach ($others as $o) {
                if ($o !== $id && GraphService::blockedEither($o, $id)) {
                    throw new ValidationException(['user_ids' => __('squads.buddies_only')]);
                }
            }
        }
        return $ids;
    }

    private static function insertInvite(int $squadId, int $userId, int $inviterId): void
    {
        Database::execute(
            "INSERT IGNORE INTO squad_members (squad_id, user_id, status, invited_by_user_id, created_at) VALUES (:s, :u, 'invited', :i, UTC_TIMESTAMP())",
            ['s' => $squadId, 'u' => $userId, 'i' => $inviterId]
        );
    }

    /** Takes a person out of a squad. An owner hands over to the longest-standing member; nobody left archives it. */
    private static function removeMember(int $squadId, int $userId): void
    {
        $s = self::find($squadId);
        if (!$s) {
            return;
        }
        Database::execute('DELETE FROM squad_members WHERE squad_id = :s AND user_id = :u', ['s' => $squadId, 'u' => $userId]);
        if ($s['status'] !== 'active') {
            return;
        }
        $next = Database::fetchValue(
            "SELECT user_id FROM squad_members WHERE squad_id = :s AND status = 'active' ORDER BY joined_at, user_id LIMIT 1",
            ['s' => $squadId]
        );
        if ($next === null) {
            // Nobody left: the squad ends, and invitations to it go with it.
            Database::execute("UPDATE squads SET status = 'archived', updated_at = UTC_TIMESTAMP() WHERE id = :id", ['id' => $squadId]);
            Database::execute('DELETE FROM squad_members WHERE squad_id = :s', ['s' => $squadId]);
            return;
        }
        if ((int) $s['owner_user_id'] === $userId) {
            Database::execute('UPDATE squads SET owner_user_id = :u, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['u' => (int) $next, 'id' => $squadId]);
        }
        // With one person fewer, the others may have just met the week.
        self::recompute($squadId, self::weekStart($s));
    }

    /** The week's row, made with the squad's current goal the first time it is needed. */
    private static function ensureWeek(array $s, string $week): array
    {
        Database::execute(
            'INSERT IGNORE INTO squad_weeks (squad_id, week_start, goal_meters, updated_at) VALUES (:s, :w, :g, UTC_TIMESTAMP())',
            ['s' => (int) $s['id'], 'w' => $week, 'g' => (int) $s['weekly_goal_meters']]
        );
        return Database::fetch('SELECT * FROM squad_weeks WHERE squad_id = :s AND week_start = :w', ['s' => (int) $s['id'], 'w' => $week]);
    }

    /**
     * This week's row, and last week's too while it waits to be closed: a quiet last week then shows as
     * pending instead of ending the streak before the rest week had its chance.
     */
    private static function touchWeeks(array $s, string $week): array
    {
        $previous = self::shiftWeek($week, -1);
        if (self::existedDuring($s, $previous)) {
            self::ensureWeek($s, $previous);
        }
        return self::ensureWeek($s, $week);
    }

    /** @return array<int,array{walks:int,meters:int}> validated walks started inside the week, per member */
    private static function memberWeek(array $s, string $week, array $members): array
    {
        $ids = array_values(array_map(static fn ($m) => (int) $m['user_id'], array_filter($members, static fn ($m) => $m['status'] === 'active')));
        if (!$ids) {
            return [];
        }
        [$start, $end] = self::range($s, $week);
        [$in, $params] = Database::in($ids, 'sq');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT user_id, COUNT(*) AS walks, COALESCE(SUM(distance_meters), 0) AS meters FROM walking_sessions
             WHERE user_id IN ({$in}) AND status = 'completed' AND validation_status = 'valid'
               AND started_at >= :a AND started_at < :b
             GROUP BY user_id",
            $params + ['a' => $start, 'b' => $end]
        ) as $r) {
            $out[(int) $r['user_id']] = ['walks' => (int) $r['walks'], 'meters' => (int) $r['meters']];
        }
        return $out;
    }

    /** The week's start and end in UTC, from Monday 00:00 in the squad's zone. */
    private static function range(array $s, string $week): array
    {
        $zone = CityService::zone($s['timezone'] ?? null);
        $start = new \DateTimeImmutable($week . ' 00:00:00', $zone);
        $utc = new \DateTimeZone('UTC');
        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('+7 days')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    private static function shiftWeek(string $week, int $weeks): string
    {
        return (new \DateTimeImmutable($week))->modify(($weeks >= 0 ? '+' : '') . (7 * $weeks) . ' days')->format('Y-m-d');
    }

    /** Whether the squad existed before the week ended (a new squad has no "last week" to close). */
    private static function existedDuring(array $s, string $week): bool
    {
        [, $end] = self::range($s, $week);
        return strtotime($s['created_at'] . ' UTC') < strtotime($end . ' UTC');
    }

    /** Waited for this week: was in the squad before the week began. */
    private static function required(array $m, array $s, string $week): bool
    {
        [$start] = self::range($s, $week);
        return $m['joined_at'] !== null && strtotime($m['joined_at'] . ' UTC') <= strtotime($start . ' UTC');
    }

    /** No week of that calendar month was rested yet. */
    private static function restAvailable(int $squadId, string $week): bool
    {
        return Database::fetchValue(
            "SELECT 1 FROM squad_weeks WHERE squad_id = :s AND result = 'rested' AND DATE_FORMAT(week_start, '%Y-%m') = :m LIMIT 1",
            ['s' => $squadId, 'm' => substr($week, 0, 7)]
        ) === null;
    }

    private static function weekOut(array $s, array $row, string $week, int $meters): array
    {
        [, $end] = self::range($s, $week);
        $goal = (int) $row['goal_meters'];
        $left = max(0, strtotime($end . ' UTC') - time());
        return [
            'start' => $week,
            'ends_at' => iso8601($end),
            'goal_meters' => $goal,
            'meters' => $meters,
            'percent' => min(100, (int) floor(100 * $meters / max(1, $goal))),
            'met' => $row['met_at'] !== null,
            'met_at' => iso8601($row['met_at']),
            'days_left' => (int) ceil($left / 86400),
        ];
    }

    private static function today(array $s): string
    {
        return (new \DateTimeImmutable('now', CityService::zone($s['timezone'] ?? null)))->format('Y-m-d');
    }

    /** Everyone with a row, active ones first by when they joined. */
    private static function members(int $squadId): array
    {
        return Database::fetchAll(
            "SELECT m.* FROM squad_members m JOIN users u ON u.id = m.user_id AND u.status = 'active'
             WHERE m.squad_id = :s ORDER BY (m.status = 'active') DESC, m.joined_at, m.created_at",
            ['s' => $squadId]
        );
    }

    private static function member(array $members, int $userId): ?array
    {
        foreach ($members as $m) {
            if ((int) $m['user_id'] === $userId) {
                return $m;
            }
        }
        return null;
    }

    private static function row(int $squadId, int $userId): ?array
    {
        return Database::fetch('SELECT * FROM squad_members WHERE squad_id = :s AND user_id = :u', ['s' => $squadId, 'u' => $userId]);
    }

    private static function activeCount(int $userId): int
    {
        return (int) Database::fetchValue(
            "SELECT COUNT(*) FROM squad_members m JOIN squads s ON s.id = m.squad_id AND s.status = 'active' WHERE m.user_id = :u AND m.status = 'active'",
            ['u' => $userId]
        );
    }

    /** 404 unless the viewer is in the squad or invited to it, and it is active. */
    private static function requireVisible(int $viewerId, int $squadId): array
    {
        $s = self::find($squadId);
        if (!$s || $s['status'] !== 'active' || self::row($squadId, $viewerId) === null) {
            throw HttpException::notFound(__('squads.not_found'));
        }
        return $s;
    }

    private static function requireActiveMember(int $viewerId, int $squadId): array
    {
        $s = self::requireVisible($viewerId, $squadId);
        if (self::row($squadId, $viewerId)['status'] !== 'active') {
            throw HttpException::forbidden(__('squads.members_only'));
        }
        return $s;
    }

    private static function requireOwner(int $viewerId, int $squadId): array
    {
        $s = self::requireActiveMember($viewerId, $squadId);
        if ((int) $s['owner_user_id'] !== $viewerId) {
            throw HttpException::forbidden(__('squads.owner_only'));
        }
        return $s;
    }
}
