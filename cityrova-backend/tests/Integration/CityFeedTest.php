<?php

declare(strict_types=1);

/*
 * Posts to "my city", the city part of Home, who reacted, the last comments under a card, and comment threads.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Post\CityFeed;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Post\PostSocial;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\User\UserService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** Someone who says they live in a city (null: has not said). */
function cf_user(string $tag, ?int $city, string $visibility = 'public'): int
{
    $id = make_user($tag, $visibility);
    Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $city, 'u' => $id]);
    return $id;
}

function cf_sees(int $viewer, int $post): bool
{
    return PostService::findVisible($viewer, $post) !== null;
}

/** @return list<int> */
function cf_ids(int $viewer): array
{
    return array_column(CityFeed::page($viewer, null, 50)[0], 'id');
}

$cities = array_map('intval', array_column(Database::fetchAll('SELECT id FROM cities WHERE is_active = 1 ORDER BY id LIMIT 3'), 'id'));

T::test('a post to my city: the people who say they live there and the author\'s followers, nobody else', function () use ($cities) {
    $a = cf_user('cfa', $cities[0]);
    $neighbour = cf_user('cfn', $cities[0]);
    $away = cf_user('cfw', $cities[1]);
    $follower = cf_user('cff', $cities[1]);
    $nowhere = cf_user('cfz', null);
    GraphService::follow($follower, $a);
    $post = PostService::create($a, ['text' => 'Καλημέρα πόλη', 'visibility' => 'city']);
    check_same('city', $post['visibility']);
    check_same(null, $post['web_url'], 'no web page');
    check(cf_sees($neighbour, $post['id']) && cf_sees($follower, $post['id']) && cf_sees($a, $post['id']), 'neighbour, follower, author');
    check(!cf_sees($away, $post['id']) && !cf_sees($nowhere, $post['id']) && !cf_sees(0, $post['id']), 'another city, no city, the web');
    // Whoever moves away stops seeing it; the author moving does not carry it along.
    Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $cities[1], 'u' => $a]);
    check(cf_sees($neighbour, $post['id']) && !cf_sees($away, $post['id']), 'it stays in the city it was written for');
    GraphService::block($neighbour, $a);
    check(!cf_sees($neighbour, $post['id']), 'blocked');
    check(!in_array($post['id'], cf_ids($away), true));
});

T::test('a post to my city needs a city, is for words and photos only, and is limited per day', function () use ($cities) {
    $u = cf_user('cfl', null);
    $e = check_throws(fn () => PostService::create($u, ['text' => 'x', 'visibility' => 'city']), ValidationException::class);
    check(isset($e->fields['visibility']), 'says so on the audience');
    Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $cities[0], 'u' => $u]);
    $private = PostService::create($u, ['text' => 'Μόνο εγώ', 'visibility' => 'private'])['id'];
    PostService::update($u, $private, ['visibility' => 'city']);
    check_same($cities[0], (int) Database::fetchValue('SELECT city_id FROM posts WHERE id = :id', ['id' => $private]));
    PostService::update($u, $private, ['visibility' => 'followers']);
    check_same(null, Database::fetchValue('SELECT city_id FROM posts WHERE id = :id', ['id' => $private]), 'no longer the city\'s');
    Database::execute("UPDATE posts SET post_type = 'route' WHERE id = :id", ['id' => $private]);
    check_throws(fn () => PostService::update($u, $private, ['visibility' => 'city']), ValidationException::class, 'a route is not for the whole city');
    check_throws(fn () => UserService::updatePrivacy($u, ['default_post_visibility' => 'city']), ValidationException::class, 'never a default');
    for ($i = 0; $i < 9; $i++) {
        PostService::create($u, ['text' => "Πόλη {$i}", 'visibility' => 'city']);
    }
    $over = check_throws(fn () => PostService::create($u, ['text' => 'Μία ακόμη', 'visibility' => 'city']), HttpException::class);
    check_same(429, $over->status);
});

T::test('changing city: the first choice is free, then three times a month', function () use ($cities) {
    $u = cf_user('cfc', null);
    UserService::updateProfile($u, ['city_id' => $cities[0]]);
    UserService::updateProfile($u, ['city_id' => $cities[0], 'bio' => 'ίδια πόλη']);
    foreach ([1, 2, 0] as $i) {
        UserService::updateProfile($u, ['city_id' => $cities[$i]]);
    }
    check_throws(fn () => UserService::updateProfile($u, ['city_id' => $cities[1]]), ValidationException::class);
    UserService::updateProfile($u, ['city_id' => $cities[0], 'bio' => 'το υπόλοιπο προφίλ αλλάζει']);
    check_same($cities[0], (int) Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $u]));
});

T::test('the city feed: strangers of my city only, with open walks and new clubs on the first page', function () use ($cities) {
    $me = cf_user('cgm', $cities[2]);
    $a = cf_user('cga', $cities[2]);
    $followed = cf_user('cgf', $cities[2]);
    $muted = cf_user('cgu', $cities[2]);
    $blocked = cf_user('cgb', $cities[2]);
    $hidden = cf_user('cgp', $cities[2], 'private');
    $away = cf_user('cgw', $cities[1]);
    GraphService::follow($me, $followed);
    GraphService::mute($me, $muted);
    GraphService::block($blocked, $me);
    $id = static fn (int $u, string $v): int => PostService::create($u, ['text' => "{$v}", 'visibility' => $v])['id'];
    $wanted = [$id($a, 'city'), $id($a, 'public')];
    foreach ([[$a, 'followers'], [$a, 'private'], [$followed, 'city'], [$followed, 'public'], [$muted, 'city'], [$blocked, 'public'], [$hidden, 'public'], [$away, 'public'], [$away, 'city'], [$me, 'city']] as [$u, $v]) {
        $id($u, $v);
    }
    $wanted[] = $id($hidden, 'city'); // a private profile that chose to speak to its city
    $old = $id($a, 'city');
    Database::execute('UPDATE posts SET created_at = UTC_TIMESTAMP() - INTERVAL 91 DAY WHERE id = :id', ['id' => $old]);
    check_same(array_reverse($wanted), cf_ids($me));

    $walk = static fn (int $by, array $over = []): int => EventService::create($by, $over + [
        'title' => 'E2E Βόλτα πόλης', 'city_id' => $GLOBALS['cities'][2], 'visibility' => 'public', 'meeting_point_label' => 'Πλατεία',
        'meeting_lat' => (float) Database::fetchValue('SELECT center_lat FROM cities WHERE id = :c', ['c' => $GLOBALS['cities'][2]]),
        'meeting_lng' => (float) Database::fetchValue('SELECT center_lng FROM cities WHERE id = :c', ['c' => $GLOBALS['cities'][2]]),
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400), 'expected_duration_minutes' => 60, 'pace' => 'relaxed', 'public_place_confirmed' => true,
    ])['id'];
    $open = $walk($a);
    $walk($me);
    $walk($muted);
    $walk($blocked);
    $club = ClubService::create($a, ['name' => 'E2E Πόλη ' . bin2hex(random_bytes(2)), 'city_id' => $cities[2], 'visibility' => 'public'])['id'];
    ClubService::create($a, ['name' => 'E2E Κλειστό ' . bin2hex(random_bytes(2)), 'city_id' => $cities[2], 'visibility' => 'private']);
    [, $meta] = CityFeed::page($me, null, 2);
    check_same($cities[2], $meta['city']['id']);
    check_same([$open], array_column($meta['extras']['walks'], 'id'), 'only walks I have nothing to do with');
    check_same([$club], array_column($meta['extras']['clubs'], 'id'));
    [$rest, $more] = CityFeed::page($me, $meta['next_cursor'], 2);
    check_same([$wanted[0]], array_column($rest, 'id'));
    check(!isset($more['extras']) && $more['next_cursor'] === null);
    foreach (CityFeed::page($me, null, 50)[0] as $p) {
        check($p['type'] !== 'walk_invitation', 'the walk itself is shown, not its announcement');
    }
    check_same([[], ['next_cursor' => null, 'city' => null]], CityFeed::page(cf_user('cgz', null), null, 10));
});

T::test('who reacted: named only when the app said so, the author sees everyone, followed people first', function () use ($cities) {
    $a = cf_user('cra', $cities[0]);
    $me = cf_user('crm', $cities[0]);
    [$old, $new, $friend] = [cf_user('cro', $cities[0]), cf_user('crn', $cities[0]), cf_user('crf', $cities[0])];
    GraphService::follow($me, $friend);
    $p = PostService::create($a, ['text' => 'Ποιος;', 'visibility' => 'public'])['id'];
    PostService::react($old, $p, 'like');
    PostService::react($friend, $p, 'fire', true);
    PostService::react($new, $p, 'like', true);
    $names = static fn (int $viewer): array => array_column(PostService::show($viewer, $p)['reacted_by'], 'id');
    check_same([$friend, $new], $names($me), 'the one I follow first; the old one unnamed');
    check_same([], PostService::hydrate([PostService::findVisible(0, $p)], 0)[0]['reacted_by'], 'nobody on the web');
    [$people, , $unnamed] = PostSocial::reactors($me, $p, null, null);
    check_same([$new, $friend], array_column($people, 'id'));
    check_same(1, $unnamed);
    check_same([true, 'fire'], [$people[1]['following'] === 'accepted' || $people[1]['following'] === true, $people[1]['reaction']]);
    [$people, , $unnamed] = PostSocial::reactors($a, $p, null, null);
    check_same([[$new, $friend, $old], 0], [array_column($people, 'id'), $unnamed], 'the author');
    check_same([$old], array_column(PostSocial::reactors($old, $p, null, null)[0], 'id') === [$new, $friend, $old] ? [$old] : [], 'and oneself');
    GraphService::block($new, $me);
    check_same([$friend], $names($me));
    check_same([$friend], array_column(PostSocial::reactors($me, $p, null, null)[0], 'id'));
    check_same(2, PostSocial::reactors($me, $p, null, null)[2], 'the count still adds up');
    [$first, $next] = PostSocial::reactors($a, $p, null, 2);
    check_same(1, count(PostSocial::reactors($a, $p, $next, 2)[0]));
    check_same(2, count($first));
});

T::test('threads: one level, a place for what is gone, the flat list of older apps unchanged', function () use ($cities) {
    $a = cf_user('cta', $cities[0]);
    $b = cf_user('ctb', $cities[0]);
    $c = cf_user('ctc', $cities[0]);
    $p = PostService::create($a, ['text' => 'Συζήτηση', 'visibility' => 'public'])['id'];
    $say = static fn (int $u, string $t, ?int $to = null): int => PostService::comment($u, $p, ['body' => $t] + ($to ? ['parent_comment_id' => $to] : []))['id'];
    $root = $say($b, 'Πρώτο');
    $reply = $say($c, 'Απάντηση', $root);
    $deep = $say($b, 'Απάντηση στην απάντηση', $reply);
    $lone = $say($c, 'Μόνο του');
    check_same($root, (int) Database::fetchValue('SELECT parent_comment_id FROM comments WHERE id = :id', ['id' => $deep]), 'belongs to the first comment');
    [$rows] = PostSocial::threads($a, $p, null, null);
    check_same([[$lone, 0], [$root, 2]], array_map(static fn ($r) => [$r['id'], $r['reply_count']], $rows));
    check_same([$reply, $deep], array_column(PostSocial::replies($a, $root, null)[0], 'id'), 'oldest first');
    check_same([$deep, $lone, $reply, $root], (static function (array $ids): array { sort($ids); return [$ids[2], $ids[3], $ids[1], $ids[0]]; })(array_column(PostService::comments($a, $p, null, null)[0], 'id')), 'flat: all four');
    // The card shows the two newest comments that start a thread.
    check_same([$root, $lone], array_column(PostService::show($a, $p)['last_comments'], 'id'));
    // Told once each: the person answered, and the author when it is not them.
    $told = static fn (int $u): array => array_column(Database::fetchAll('SELECT event_type FROM notifications WHERE user_id = :u ORDER BY id', ['u' => $u]), 'event_type');
    check_same(['post_comment', 'post_comment', 'post_comment', 'post_comment'], $told($a));
    check_same(['comment_reply'], $told($b));
    check_same(['comment_reply'], $told($c), 'an answer to an answer reaches whoever wrote it');
    PostService::deleteComment($b, $root);
    [$rows] = PostSocial::threads($a, $p, null, null);
    check_same([true, 2], [$rows[1]['gone'] ?? null, $rows[1]['reply_count']]);
    check(!isset($rows[1]['body']) && !isset($rows[1]['author']), 'nothing of it is left');
    // A blocked person's comment is an empty place, and cannot be answered.
    $d = cf_user('ctd', $cities[0]);
    GraphService::block($d, $c);
    check_same([[$root, true, 1]], array_map(static fn ($r) => [$r['id'], $r['gone'] ?? false, $r['reply_count']], PostSocial::threads($d, $p, null, null)[0]), 'only what they may see');
    check_throws(fn () => PostService::comment($d, $p, ['body' => 'x', 'parent_comment_id' => $lone]), HttpException::class);
    check_throws(fn () => PostSocial::replies($d, $lone + 1000, null), HttpException::class);
    PostService::deleteComment($b, $deep);
    PostService::deleteComment($c, $reply);
    check_same([$lone], array_column(PostSocial::threads($a, $p, null, null)[0], 'id'), 'an empty thread disappears');
});

T::test('a heart on a comment: once, taken back, told to its author', function () use ($cities) {
    $a = cf_user('cha', $cities[0]);
    $b = cf_user('chb', $cities[0]);
    $p = PostService::create($a, ['text' => 'Καρδιά', 'visibility' => 'followers'])['id'];
    $k = PostService::comment($a, $p, ['body' => 'Δικό μου'])['id'];
    check_throws(fn () => PostSocial::heart($b, $k, true), HttpException::class, 'not a follower: no such comment');
    GraphService::follow($b, $a);
    check_same([1, true], (static fn ($c) => [$c['heart_count'], $c['my_heart']])(PostSocial::heart($b, $k, true)));
    check_same(1, PostSocial::heart($b, $k, true)['heart_count'], 'once');
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :a AND event_type = 'comment_reaction'", ['a' => $a]));
    check_same([0, false], (static fn ($c) => [$c['heart_count'], $c['my_heart']])(PostSocial::heart($b, $k, false)));
});

cleanup_test_users();
