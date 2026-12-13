<?php

declare(strict_types=1);

namespace Cityrova\Modules\Social;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Support\Cursor;

/**
 * Find walkers: people you don't follow yet who may make good Walking Buddies (migration 0037).
 *
 * Listed: active people with a public profile, or with "I'm looking for Walking Buddies" (open_to_walk) on, which
 * lists a private profile too. Never yourself, anyone you follow or asked to follow, muted, or blocked either way.
 *
 * Filters, all optional and combined with AND (values inside one filter with OR): city (your own by default, or
 * "all"), pace, age range, when they walk, and "looking for buddies only". An age filter finds only people who show
 * their age range, so it never gives away a hidden age; the same goes for the matching below.
 *
 * Order: how well each person matches you (looking for buddies +3, same pace +3 or next pace +1, age within 5 years
 * +2 or 10 years +1, +1 for each time of day you share, +1 for a walk in the last 30 days), then who walked most
 * recently. Pages of 20 by offset: the order is a score, not an id, and a city's few thousand rows are cheap to skip.
 */
final class WalkerDiscovery
{
    public const PACES = ['relaxed', 'moderate', 'brisk'];
    public const TIMES = ['morning', 'midday', 'evening', 'weekend'];
    /** Age ranges as ProfileViewService::ageRange() names them: [from, to] in years, to = null for "and over". */
    public const AGES = ['18-24' => [18, 24], '25-34' => [25, 34], '35-44' => [35, 44], '45-54' => [45, 54], '55-64' => [55, 64], '65+' => [65, null]];

    /**
     * @param array<string, mixed> $input city ("all" or a city id; default the viewer's), pace, age, when (comma lists),
     *                                    open ("1"), cursor, limit
     * @return array{0: list<array>, 1: array{next_cursor: ?string, total: ?int, city_id: ?int, me: array}}
     */
    public static function discover(int $viewerId, array $input): array
    {
        $me = Database::fetch(
            'SELECT city_id, date_of_birth, age_visibility, walk_pace, walk_times, open_to_walk, profile_visibility
             FROM user_profiles WHERE user_id = :u',
            ['u' => $viewerId]
        ) ?? [];
        $limit = Cursor::limit($input['limit'] ?? null, 20, 30);
        $offset = Cursor::decode($input['cursor'] ?? null);
        $offset = $offset === PHP_INT_MAX || $offset > 100000 ? 0 : $offset;

        $where = [
            "u.status = 'active'",
            'p.user_id <> :me',
            "(p.profile_visibility = 'public' OR p.open_to_walk = 1)",
            'NOT EXISTS (SELECT 1 FROM user_follows mf WHERE mf.follower_user_id = :me2 AND mf.followed_user_id = p.user_id)',
            'NOT EXISTS (SELECT 1 FROM user_mutes mm WHERE mm.muter_user_id = :me3 AND mm.muted_user_id = p.user_id)',
        ];
        $params = ['me' => $viewerId, 'me2' => $viewerId, 'me3' => $viewerId] + GraphService::notBlockedParams($viewerId);

        $city = $input['city'] ?? null;
        $cityId = null;
        if ($city === null || $city === '' || $city === 'mine') {
            $cityId = isset($me['city_id']) ? (int) $me['city_id'] : null;
        } elseif ($city !== 'all') {
            if (!ctype_digit((string) $city)) {
                throw new ValidationException(['city' => __('validation.city')]);
            }
            $cityId = (int) $city;
        }
        if ($cityId !== null) {
            $where[] = 'p.city_id = :city';
            $params['city'] = $cityId;
        }

        $paces = self::pick($input['pace'] ?? null, self::PACES, 'pace');
        if ($paces) {
            // Whitelisted values, so they can stand in the SQL as they are.
            $where[] = "p.walk_pace IN ('" . implode("','", $paces) . "')";
        }
        $times = self::pick($input['when'] ?? null, self::TIMES, 'when');
        if ($times) {
            $where[] = '(' . implode(' OR ', array_map(static fn (string $t): string => "FIND_IN_SET('{$t}', p.walk_times) > 0", $times)) . ')';
        }
        $ages = self::pick($input['age'] ?? null, array_keys(self::AGES), 'age');
        if ($ages) {
            $ranges = [];
            foreach ($ages as $a) {
                [$from, $to] = self::AGES[$a];
                // Aged from..to today: born on or before today minus `from` years, and after today minus `to + 1`.
                $r = "p.date_of_birth <= DATE_SUB(UTC_DATE(), INTERVAL {$from} YEAR)";
                if ($to !== null) {
                    $r .= ' AND p.date_of_birth > DATE_SUB(UTC_DATE(), INTERVAL ' . ($to + 1) . ' YEAR)';
                }
                $ranges[] = "({$r})";
            }
            $where[] = "p.age_visibility = 'age_range' AND (" . implode(' OR ', $ranges) . ')';
        }
        if (($input['open'] ?? null) === '1' || ($input['open'] ?? null) === 1 || ($input['open'] ?? null) === true) {
            $where[] = 'p.open_to_walk = 1';
        }

        $from = "FROM user_profiles p JOIN users u ON u.id = p.user_id
             LEFT JOIN (SELECT user_id, SUM(distance_meters) AS meters, MAX(started_at) AS last_walk FROM walking_sessions
                        WHERE status = 'completed' AND validation_status <> 'suspicious'
                          AND started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
                        GROUP BY user_id) w ON w.user_id = p.user_id
             WHERE " . implode(' AND ', $where) . GraphService::notBlockedSql('p.user_id', $viewerId);

        $score = ['p.open_to_walk * 3', '(COALESCE(w.meters, 0) > 0)'];
        $myPace = $me['walk_pace'] ?? null;
        if ($myPace) {
            $i = array_search($myPace, self::PACES, true) + 1;
            $score[] = "(CASE WHEN p.walk_pace IS NULL THEN 0 WHEN FIELD(p.walk_pace, 'relaxed', 'moderate', 'brisk') = {$i} THEN 3
                              WHEN ABS(FIELD(p.walk_pace, 'relaxed', 'moderate', 'brisk') - {$i}) = 1 THEN 1 ELSE 0 END)";
        }
        foreach (self::timesOf($me['walk_times'] ?? null) as $t) {
            $score[] = "COALESCE(FIND_IN_SET('{$t}', p.walk_times) > 0, 0)";
        }
        if (!empty($me['date_of_birth'])) {
            $score[] = "(CASE WHEN p.age_visibility <> 'age_range' OR p.date_of_birth IS NULL THEN 0
                              WHEN ABS(DATEDIFF(p.date_of_birth, :mydob1)) <= 1826 THEN 2
                              WHEN ABS(DATEDIFF(p.date_of_birth, :mydob2)) <= 3652 THEN 1 ELSE 0 END)";
            $params['mydob1'] = $params['mydob2'] = $me['date_of_birth'];
        }
        // Every term is 0 rather than NULL for a profile that left a question unanswered, so the sum is never NULL.
        $scoreSql = '(' . implode(' + ', $score) . ')';
        $countParams = array_diff_key($params, ['mydob1' => 1, 'mydob2' => 1]);

        $rows = Database::fetchAll(
            "SELECT p.user_id, p.walk_pace, p.walk_times, p.open_to_walk, p.age_visibility, p.date_of_birth,
                    COALESCE(w.meters, 0) AS meters, {$scoreSql} AS score
             {$from}
             ORDER BY score DESC, w.last_walk IS NULL, w.last_walk DESC, p.user_id DESC
             LIMIT " . ($limit + 1) . ' OFFSET ' . $offset,
            $params
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $total = $offset === 0 ? (int) Database::fetchValue("SELECT COUNT(*) {$from}", $countParams) : null;

        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['user_id']] = $r;
        }
        $out = [];
        foreach (GraphService::withStanding($viewerId, array_keys($byId)) as $card) {
            $r = $byId[$card['id']];
            $showsAge = $r['age_visibility'] === 'age_range';
            $theirTimes = self::timesOf($r['walk_times']);
            $match = [];
            if ($myPace && $r['walk_pace'] === $myPace) {
                $match[] = 'pace';
            }
            if ($showsAge && !empty($me['date_of_birth']) && $r['date_of_birth']
                && abs((new \DateTimeImmutable($r['date_of_birth']))->diff(new \DateTimeImmutable($me['date_of_birth']))->days) <= 1826) {
                $match[] = 'age';
            }
            if (array_intersect($theirTimes, self::timesOf($me['walk_times'] ?? null))) {
                $match[] = 'times';
            }
            $out[] = $card + [
                'walker' => [
                    'pace' => $r['walk_pace'],
                    'times' => $theirTimes,
                    'open_to_walk' => (bool) $r['open_to_walk'],
                    'age_range' => $showsAge ? ProfileViewService::ageRange($r['date_of_birth']) : null,
                    'km_30d' => (int) round(((int) $r['meters']) / 1000),
                ],
                'match' => $match,
            ];
        }

        return [$out, [
            'next_cursor' => $more ? Cursor::encode($offset + $limit) : null,
            'total' => $total,
            'city_id' => $cityId,
            // What the viewer told about themselves, so the screen can ask them to fill it in for better matches.
            'me' => self::walkerOf($me),
        ]];
    }

    /** A profile's walking answers, as the API shows them. */
    public static function walkerOf(array $profile): array
    {
        return [
            'pace' => $profile['walk_pace'] ?? null,
            'times' => self::timesOf($profile['walk_times'] ?? null),
            'open_to_walk' => (bool) ($profile['open_to_walk'] ?? false),
        ];
    }

    /** @return list<string> the times of a SET column ("morning,evening"), in the usual order */
    public static function timesOf(mixed $set): array
    {
        $have = is_string($set) && $set !== '' ? explode(',', $set) : [];
        return array_values(array_intersect(self::TIMES, $have));
    }

    /**
     * Checks the walking answers of a profile update; returns the columns to write.
     * @return array<string, mixed>
     */
    public static function validateProfile(array $input): array
    {
        $out = [];
        if (array_key_exists('walk_pace', $input)) {
            $v = $input['walk_pace'];
            if ($v !== null && $v !== '' && !in_array($v, self::PACES, true)) {
                throw new ValidationException(['walk_pace' => __('validation.in')]);
            }
            $out['walk_pace'] = $v === '' ? null : $v;
        }
        if (array_key_exists('walk_times', $input)) {
            $v = $input['walk_times'] ?? [];
            if (!is_array($v) || array_diff($v, self::TIMES)) {
                throw new ValidationException(['walk_times' => __('validation.in')]);
            }
            $times = array_values(array_intersect(self::TIMES, $v));
            $out['walk_times'] = $times ? implode(',', $times) : null;
        }
        if (array_key_exists('open_to_walk', $input)) {
            $v = $input['open_to_walk'];
            if (!is_bool($v) && !in_array($v, [0, 1, '0', '1'], true)) {
                throw new ValidationException(['open_to_walk' => __('validation.in')]);
            }
            $out['open_to_walk'] = (int) (bool) $v;
        }
        return $out;
    }

    /** @return list<string> the allowed values of a comma list (or array) filter; anything else is a 422 */
    private static function pick(mixed $value, array $allowed, string $field): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $values = is_array($value) ? $value : explode(',', (string) $value);
        $values = array_values(array_unique(array_map(static fn ($v): string => trim((string) $v), $values)));
        if (array_diff($values, $allowed)) {
            throw new ValidationException([$field => __('validation.in')]);
        }
        return $values;
    }
}
