<?php

declare(strict_types=1);

/*
 * Find walkers (migration 0037) against the development database: who is listed (public, or private and looking for
 * buddies; never yourself, people you follow, muted or blocked), the filters, a hidden age never matched or shown,
 * the order by match, pages, and the walking answers on the profile.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\Social\WalkerDiscovery;
use Cityrova\Modules\User\UserService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

// A test city of its own, so real people in city 1 never mix with the results.
$cityId = (int) Database::fetchValue('SELECT MAX(id) FROM cities');

$set = static function (int $id, array $fields): void {
    $sets = [];
    foreach ($fields as $k => $v) {
        $sets[] = "{$k} = :{$k}";
    }
    Database::execute('UPDATE user_profiles SET ' . implode(', ', $sets) . ' WHERE user_id = :id', $fields + ['id' => $id]);
};
$years = static fn (int $age): string => (new DateTimeImmutable('today'))->modify("-{$age} years -40 days")->format('Y-m-d');
$ids = static fn (array $page): array => array_column($page[0], 'id');
$find = static function (int $viewer, array $input = []) use ($cityId): array {
    return WalkerDiscovery::discover($viewer, $input + ['city' => (string) $cityId]);
};

$me = make_user('wd_me', 'public');
$twin = make_user('wd_twin', 'public');     // same pace, age, times
$open = make_user('wd_open', 'private');    // private but looking for buddies
$shut = make_user('wd_shut', 'private');    // private, not looking: never listed
$hidden = make_user('wd_hide', 'public');   // hides their age
$fast = make_user('wd_fast', 'public');
$known = make_user('wd_known', 'public');   // already followed
$blocked = make_user('wd_block', 'public');

$set($me, ['city_id' => $cityId, 'walk_pace' => 'moderate', 'walk_times' => 'morning,weekend', 'date_of_birth' => $years(40), 'age_visibility' => 'age_range']);
$set($twin, ['city_id' => $cityId, 'walk_pace' => 'moderate', 'walk_times' => 'morning', 'date_of_birth' => $years(41), 'age_visibility' => 'age_range']);
$set($open, ['city_id' => $cityId, 'open_to_walk' => 1, 'walk_pace' => 'relaxed', 'date_of_birth' => $years(60), 'age_visibility' => 'age_range']);
$set($shut, ['city_id' => $cityId, 'walk_pace' => 'moderate']);
$set($hidden, ['city_id' => $cityId, 'walk_pace' => 'moderate', 'date_of_birth' => $years(40), 'age_visibility' => 'hidden']);
$set($fast, ['city_id' => $cityId, 'walk_pace' => 'brisk', 'walk_times' => 'evening', 'date_of_birth' => $years(22), 'age_visibility' => 'age_range']);
$set($known, ['city_id' => $cityId]);
$set($blocked, ['city_id' => $cityId]);
GraphService::follow($me, $known);
GraphService::block($me, $blocked);

T::test('find walkers: public profiles and private ones looking for buddies; never me, followed, blocked or private', function () use ($find, $ids, $me, $twin, $open, $shut, $hidden, $fast, $known, $blocked) {
    $got = $ids($find($me));
    foreach ([$twin, $open, $hidden, $fast] as $id) {
        check(in_array($id, $got, true), "listed: {$id}");
    }
    foreach ([$me, $shut, $known, $blocked] as $id) {
        check(!in_array($id, $got, true), "not listed: {$id}");
    }
    check_same(4, $find($me)[1]['total'], 'total');
});

T::test('find walkers: ordered by match, with the reasons', function () use ($find, $me, $twin, $open, $fast) {
    [$rows] = $find($me);
    check_same($twin, $rows[0]['id'], 'the twin first (same pace, age, a shared time)');
    check_same(['pace', 'age', 'times'], $rows[0]['match']);
    check_same($open, $rows[1]['id'], 'then the one looking for buddies, one pace away');
    check_same($fast, end($rows)['id'], 'the brisk 22-year-old evening walker last');
    check_same(['pace' => 'moderate', 'times' => ['morning'], 'open_to_walk' => false, 'age_range' => '35-44', 'km_30d' => 0], $rows[0]['walker']);
    check(!array_key_exists('date_of_birth', $rows[0]), 'no birth date out');
});

T::test('find walkers: a hidden age is never filtered, matched or shown', function () use ($find, $ids, $me, $hidden, $twin) {
    [$rows] = $find($me);
    $h = array_values(array_filter($rows, static fn ($r) => $r['id'] === $hidden))[0];
    check_same(null, $h['walker']['age_range']);
    check(!in_array('age', $h['match'], true), 'no age match');
    $got = $ids($find($me, ['age' => '35-44']));
    check_same([$twin], $got, 'the age filter finds only who shows their age');
});

T::test('find walkers: filters by pace, time, age, looking for buddies, and city', function () use ($find, $ids, $me, $open, $fast, $twin, $hidden) {
    check_same([$fast], $ids($find($me, ['pace' => 'brisk'])));
    check_same([$open, $fast], $ids($find($me, ['pace' => 'relaxed,brisk'])));
    check_same([$twin], $ids($find($me, ['when' => 'morning'])));
    check_same([$twin, $fast], $ids($find($me, ['when' => 'morning,evening'])));
    check_same([$open], $ids($find($me, ['age' => '55-64'])));
    check_same([$fast], $ids($find($me, ['age' => '18-24'])));
    check_same([$open], $ids($find($me, ['open' => '1'])));
    check_same([$twin, $hidden], $ids($find($me, ['pace' => 'moderate'])));
    check(!in_array($twin, $ids(WalkerDiscovery::discover($me, ['city' => '1', 'limit' => 30])), true), 'another city: not listed');
    check(in_array($twin, $ids(WalkerDiscovery::discover($me, [])), true), 'default: my own city');
});

T::test('find walkers: a wrong filter value is a 422', function () use ($find, $me) {
    foreach ([['pace' => 'run'], ['when' => 'night'], ['age' => '30-40'], ['city' => 'x']] as $bad) {
        $thrown = false;
        try {
            $find($me, $bad);
        } catch (ValidationException) {
            $thrown = true;
        }
        check($thrown, json_encode($bad));
    }
});

T::test('find walkers: pages of the given size, no one twice', function () use ($find, $ids, $me) {
    $p1 = $find($me, ['limit' => 3]);
    check_same(3, count($p1[0]));
    check($p1[1]['next_cursor'] !== null, 'more');
    $p2 = $find($me, ['limit' => 3, 'cursor' => $p1[1]['next_cursor']]);
    check_same(1, count($p2[0]));
    check_same(null, $p2[1]['next_cursor']);
    check_same(null, $p2[1]['total'], 'the total comes with the first page only');
    check(!array_intersect($ids($p1), $ids($p2)), 'no repeats');
});

T::test('walking answers: saved from the profile, shown on it and in /me', function () use ($me, $open) {
    UserService::updateProfile($me, ['walk_pace' => 'brisk', 'walk_times' => ['weekend', 'evening'], 'open_to_walk' => true]);
    check_same(['pace' => 'brisk', 'times' => ['evening', 'weekend'], 'open_to_walk' => true], UserService::me($me)['profile']['walker']);
    check_same(['pace' => 'brisk', 'times' => ['evening', 'weekend'], 'open_to_walk' => true], ProfileViewService::byId($open, $me)['walker']);
    UserService::updateProfile($me, ['walk_pace' => null, 'walk_times' => [], 'open_to_walk' => false]);
    check_same(['pace' => null, 'times' => [], 'open_to_walk' => false], UserService::me($me)['profile']['walker']);
    $thrown = false;
    try {
        UserService::updateProfile($me, ['walk_times' => ['night']]);
    } catch (ValidationException) {
        $thrown = true;
    }
    check($thrown, 'an unknown time is refused');
});

cleanup_test_users();
