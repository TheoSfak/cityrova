<?php

declare(strict_types=1);

/*
 * What comes after a group walk (recap, "I'd come again", who came), mentions, "followed by", places and the photo
 * theme on posts, and a post's page on the web.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventAlbumService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Event\RecapService;
use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Post\MentionService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Post\PostSocial;
use Cityrova\Modules\Post\ThemeService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\Walk\PrivacyZoneService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A walk that ended $hours ago, with these people going (the first one organized it). @param list<int> $people */
function shw_walk(array $people, float $hours, array $over = []): int
{
    $id = EventService::create($people[0], $over + [
        'title' => 'E2E Βόλτα στο Ενετικό λιμάνι', 'city_id' => 1, 'visibility' => 'public', 'meeting_point_label' => 'Μυστικό σημείο',
        'meeting_lat' => 35.339, 'meeting_lng' => 25.1335, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
        'expected_duration_minutes' => 60, 'expected_distance_meters' => 4200, 'pace' => 'relaxed', 'public_place_confirmed' => true,
    ])['id'];
    foreach (array_slice($people, 1) as $u) {
        Database::execute("INSERT INTO walk_event_participants (event_id, user_id, role, status, requested_at) VALUES (:e, :u, 'participant', 'going', UTC_TIMESTAMP())", ['e' => $id, 'u' => $u]);
    }
    EventService::recount($id);
    shw_ended($id, $hours);
    return $id;
}

function shw_ended(int $id, float $hours): void
{
    $end = time() - (int) ($hours * 3600);
    Database::execute("UPDATE walk_events SET status = 'completed', starts_at = :s, ends_at = :e, chat_closes_at = :c WHERE id = :id", [
        's' => gmdate('Y-m-d H:i:s', $end - 3600), 'e' => gmdate('Y-m-d H:i:s', $end), 'c' => gmdate('Y-m-d H:i:s', $end + 48 * 3600), 'id' => $id,
    ]);
}

function shw_photo(int $owner): int
{
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif(80, 60));
    $media = MediaService::store($owner, $tmp, 'event');
    @unlink($tmp);
    MediaService::process($media['id']);
    return $media['id'];
}

function shw_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

function shw_notes(int $u, string $type): int
{
    return (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $u, 't' => $type]);
}

function shw_name(int $u): string
{
    return (string) Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $u]);
}

T::test('after the review: names are asked anew, old club members stay out, mentions follow the audience', function () {
    [$org, $a, $b] = [make_user('rvo'), make_user('rva'), make_user('rvb')];
    $e = shw_walk([$org, $a, $b], 30);
    RecapService::showName($b, $e, true);
    $first = RecapService::create($a, $e, [])['id'];
    check_same(2, count(PostService::show($org, $first)['recap']['people']));
    PostService::delete($a, $first);
    check_same(null, EventService::show($b, $e)['recap']['show_my_name'], 'a yes was for that recap');
    $second = RecapService::create($org, $e, ['visibility' => 'public'])['id'];
    check_same([$org], array_column(PostService::show($a, $second)['recap']['people'], 'id'));

    // "I'd come again", then out of the club before the club's walk is repeated.
    $club = ClubService::create($org, ['name' => 'E2E Παλιοί ' . bin2hex(random_bytes(3)), 'visibility' => 'private', 'city_id' => 1])['id'];
    foreach ([$a, $b] as $u) {
        Database::execute("INSERT INTO walking_club_members (club_id, user_id, role, status, joined_at) VALUES (:c, :u, 'member', 'active', UTC_TIMESTAMP())", ['c' => $club, 'u' => $u]);
    }
    $w = shw_walk([$org, $a, $b], 5, ['visibility' => 'club', 'club_id' => $club]);
    RecapService::again($a, $w, true);
    RecapService::again($b, $w, true);
    Database::execute('DELETE FROM walking_club_members WHERE club_id = :c AND user_id = :u', ['c' => $club, 'u' => $b]);
    $next = EventService::repeat($org, $w, [])['id'];
    check_same([$a], array_map('intval', array_column(Database::fetchAll("SELECT user_id FROM walk_event_participants WHERE event_id = :e AND status = 'invited'", ['e' => $next]), 'user_id')));

    // Someone who could not see the post hears about it when it opens to them, and the mention goes when it closes.
    shw_buddies($org, $a);
    $p = PostService::create($org, ['text' => 'Με @' . shw_name($a), 'visibility' => 'private'])['id'];
    check_same([[], 0], [PostService::show($org, $p)['mentions'], shw_notes($a, 'mention')]);
    check_same([[$a], 1], [array_column(PostService::update($org, $p, ['visibility' => 'buddies'])['mentions'], 'id'), shw_notes($a, 'mention')]);
    check_same([], PostService::update($org, $p, ['visibility' => 'private'])['mentions']);
    PostService::update($org, $p, ['visibility' => 'buddies']);
    PostService::delete($org, $p);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM mentions WHERE post_id = :p', ['p' => $p]));
});

T::test('recap: the organizer first, one per walk, only those who came unless its author opens it', function () {
    [$org, $a, $b, $c] = [make_user('rco'), make_user('rca'), make_user('rcb'), make_user('rcc')];
    $stranger = make_user('rcs');
    $e = shw_walk([$org, $a, $b, $c], 2);
    check_same(null, EventService::show($stranger, $e)['recap'], 'nothing for someone who did not come');
    check_throws(fn () => RecapService::create($stranger, $e, []), HttpException::class);
    $state = EventService::show($a, $e)['recap'];
    check($state['can_create'] === false && $state['organizer_first_until'] !== null && $state['again']['count'] === null);
    check_throws(fn () => RecapService::create($a, $e, []), HttpException::class, 'the first day is the organizer\'s');
    check_same(true, EventService::show($org, $e)['recap']['can_create']);
    shw_ended($e, 25);
    check_same(true, EventService::show($a, $e)['recap']['can_create']);
    $post = RecapService::create($a, $e, ['text' => 'Τι ωραία!']);
    check_same(['walk_recap', 'private'], [$post['type'], $post['visibility']]);
    check_same(1, shw_notes($org, 'walk_recap'));
    check_same(0, shw_notes($a, 'walk_recap'));
    check(PostService::findVisible($b, $post['id']) !== null && PostService::findVisible($org, $post['id']) !== null, 'everyone who came');
    check(PostService::findVisible($stranger, $post['id']) === null && PostService::findVisible(0, $post['id']) === null);
    check_same($post['id'], EventService::show($c, $e)['recap']['post_id']);
    $again = check_throws(fn () => RecapService::create($org, $e, []), HttpException::class);
    check_same('RECAP_EXISTS', $again->errorCode);
    // The whole answer never says where they met.
    $json = json_encode(PostService::show($b, $post['id']), JSON_UNESCAPED_UNICODE);
    check(!str_contains($json, 'Μυστικό') && !str_contains($json, '35.339'), 'no meeting point');
    check_same(['E2E Βόλτα στο Ενετικό λιμάνι', 4200], [$post['recap']['title'], $post['recap']['distance_meters']]);
    // A public walk may go wider; a private one only by its organizer.
    check_same('city', (static function () use ($a, $post) {
        Database::execute('UPDATE user_profiles SET city_id = 1 WHERE user_id = :u', ['u' => $a]);
        return PostService::update($a, $post['id'], ['visibility' => 'city'])['visibility'];
    })());
    $private = shw_walk([$org, $a, $b], 30, ['visibility' => 'private']);
    check_same(['private'], EventService::show($a, $private)['recap']['audiences']);
    check_throws(fn () => RecapService::create($a, $private, ['visibility' => 'public']), ValidationException::class);
    $mine = RecapService::create($a, $private, [])['id'];
    check_throws(fn () => PostService::update($a, $mine, ['visibility' => 'followers']), ValidationException::class, 'nor later');
    check_same(2, (int) Database::fetchValue("SELECT COUNT(*) FROM posts WHERE post_type = 'walk_recap' AND user_id = :u", ['u' => $a]));
    $late = shw_walk([$org, $a], 31 * 24);
    check_same(false, EventService::show($org, $late)['recap']['can_create']);
    check_same('RECAP_CLOSED', check_throws(fn () => RecapService::create($org, $late, []), HttpException::class)->errorCode);
    check_same(null, EventService::show($org, shw_walk([$org], 3))['recap'], 'nobody else came: nothing to remember together');
});

T::test('recap: only those who said yes are named, only photos their owner put in it', function () {
    [$org, $a, $b, $c] = [make_user('rno'), make_user('rna'), make_user('rnb'), make_user('rnc')];
    $follower = make_user('rnf');
    GraphService::follow($follower, $org);
    $e = shw_walk([$org, $a, $b, $c], 2);
    $photo = [];
    foreach ([$a, $b] as $u) {
        EventAlbumService::add($u, $e, ['media_ids' => [shw_photo($u)]]);
        $photo[$u] = (int) Database::fetchValue('SELECT MAX(id) FROM walk_event_album WHERE user_id = :u', ['u' => $u]);
    }
    RecapService::showName($a, $e, true);
    RecapService::showName($b, $e, false);
    $id = RecapService::create($org, $e, ['visibility' => 'followers'])['id'];
    $seen = static fn (int $viewer): array => (static fn ($p) => [array_column($p['recap']['people'], 'id'), $p['recap']['more'], count($p['media'])])(PostService::show($viewer, $id));
    check_same([[$org, $a], 2, 0], $seen($follower), 'the author and the one who said yes; two unnamed; no photo without its owner');
    check_throws(fn () => RecapService::showPhoto($org, $e, $photo[$a], true), HttpException::class, 'not even the organizer');
    RecapService::showPhoto($a, $e, $photo[$a], true);
    check_same([[$org, $a], 2, 1], $seen($follower));
    check_same([[$org, $a], 2, 1], $seen($c));
    RecapService::showName($a, $e, false);
    check_same([[$org], 3, 1], $seen($follower), 'taken back at any time');
    check_throws(fn () => RecapService::showName($org, $e, false), HttpException::class, 'its author is its author');
    GraphService::block($a, $follower);
    check_same(0, $seen($follower)[2], 'a blocked person\'s photo is not shown');
    // Deleting it leaves the album alone and puts the photos back.
    PostService::delete($org, $id);
    check_same([0, 1], [(int) Database::fetchValue('SELECT SUM(in_recap) FROM walk_event_album WHERE event_id = :e', ['e' => $e]), (int) Database::fetchValue('SELECT COUNT(*) FROM walk_event_album WHERE id = :id', ['id' => $photo[$a]])]);
    check_same(true, EventService::show($org, $e)['recap']['can_create'], 'and it can be made again');
    // On the web: counted, never named.
    $public = RecapService::create($org, $e, ['visibility' => 'public'])['id'];
    RecapService::showName($a, $e, true);
    $web = PostService::hydrate([PostService::findVisible(0, $public)], 0)[0];
    check_same([[], 4], [$web['recap']['people'], $web['recap']['more']]);
    check_same(null, $web['recap']['event_id']);
    // Two people only: no number that says who the other one is.
    $two = shw_walk([$org, $b], 2);
    check_same(null, RecapService::create($org, $two, [])['recap']['more']);
    // The author's account goes: so does the recap, and the photo flags.
    RecapService::showPhoto($a, $e, $photo[$a], true);
    AccountDeletionService::purgeContent($org);
    check_same(0, (int) Database::fetchValue("SELECT COUNT(*) FROM posts WHERE post_type = 'walk_recap' AND user_id = :u", ['u' => $org]));
});

T::test('"I\'d come again": the organizer hears it, and the next walk invites them once', function () {
    [$org, $a, $b] = [make_user('ago'), make_user('aga'), make_user('agb')];
    $e = shw_walk([$org, $a, $b], 2);
    check_same(true, RecapService::again($a, $e, true)['recap']['again']['mine']);
    RecapService::again($a, $e, true);
    RecapService::again($a, $e, false);
    RecapService::again($a, $e, true);
    check_same(1, shw_notes($org, 'event_again'), 'told once');
    check_same(1, EventService::show($org, $e)['recap']['again']['count']);
    check_same(null, EventService::show($b, $e)['recap']['again']['count'], 'only for the organizer');
    check_throws(fn () => RecapService::again($org, $e, true), HttpException::class);
    $next = EventService::repeat($org, $e, ['starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400)]);
    check_same('invited', EventService::show($a, $next['id'])['my_participation']['status']);
    check_same(null, EventService::show($b, $next['id'])['my_participation']);
    check_same(1, shw_notes($a, 'event_invite'));
    check_same(0, EventService::show($org, $e)['recap']['again']['count'], 'the wish is used up');
});

T::test('who came: with how I stand with each, for Follow', function () {
    [$org, $a, $b] = [make_user('who'), make_user('wha'), make_user('whb', 'private')];
    GraphService::follow($a, $org);
    $e = shw_walk([$org, $a, $b], 2);
    $flat = json_encode(EventService::participants($a, $e, 'going', null, null)[0]);
    check(str_contains($flat, '"following":"accepted"') && str_contains($flat, '"profile_visibility":"private"') && str_contains($flat, '"is_self":true'), $flat);
});

T::test('mentions: buddies, club mates and the thread; only who may see it; one notification', function () {
    [$me, $buddy, $mate, $stranger, $blocked] = [make_user('mme'), make_user('mbu'), make_user('mma'), make_user('mst'), make_user('mbl')];
    shw_buddies($me, $buddy);
    shw_buddies($me, $blocked);
    GraphService::block($blocked, $me);
    $club = ClubService::create($me, ['name' => 'E2E Αναφορές ' . bin2hex(random_bytes(2)), 'city_id' => 1, 'visibility' => 'public'])['id'];
    ClubService::join($mate, $club);
    $text = 'Με @' . shw_name($buddy) . ', @' . strtoupper(shw_name($mate)) . '. και @' . shw_name($stranger) . ' @' . shw_name($blocked) . ' @' . shw_name($me) . ' @κανένας a@b.gr';
    $p = PostService::create($me, ['text' => $text, 'visibility' => 'public']);
    $ids = array_column($p['mentions'], 'id');
    sort($ids);
    check_same([$buddy, $mate], $ids);
    check_same([1, 1, 0, 0], [shw_notes($buddy, 'mention'), shw_notes($mate, 'mention'), shw_notes($stranger, 'mention'), shw_notes($blocked, 'mention')]);
    $quiet = PostService::create($me, ['text' => '@' . shw_name($buddy) . ' @' . shw_name($mate), 'visibility' => 'buddies']);
    check_same([$buddy], array_column($quiet['mentions'], 'id'), 'whoever cannot see it is not told');
    // Editing brings the list in step, and does not tell the same person again.
    PostService::update($me, $p['id'], ['text' => 'Με @' . shw_name($mate)]);
    check_same([$mate], array_column(PostService::show($me, $p['id'])['mentions'], 'id'));
    check_same(1, shw_notes($mate, 'mention'));
    // In a thread: whoever is in it, and the person answered hears it once.
    PostService::comment($stranger, $p['id'], ['body' => 'Γεια']);
    $first = (int) Database::fetchValue('SELECT MAX(id) FROM comments');
    $reply = PostService::comment($mate, $p['id'], ['body' => '@' . shw_name($stranger) . ' καλώς ήρθες', 'parent_comment_id' => $first]);
    check_same([$stranger], array_column($reply['mentions'], 'id'));
    check_same([1, 0], [shw_notes($stranger, 'comment_reply'), shw_notes($stranger, 'mention')]);
    check_same([$stranger], array_column(MentionService::suggest($buddy, '@' . substr(shw_name($stranger), 0, 6), $p['id']), 'id'));
    check_same([], MentionService::suggest($buddy, substr(shw_name($stranger), 0, 6), null), 'not outside that thread');
    check(!in_array($blocked, array_column(MentionService::suggest($me, '', null), 'id'), true));
});

T::test('followed by people I follow: names and count, never of someone blocked', function () {
    [$me, $x, $a, $b, $c] = [make_user('fbm'), make_user('fbx'), make_user('fba'), make_user('fbb'), make_user('fbc')];
    foreach ([$a, $b, $c] as $u) {
        GraphService::follow($me, $u);
        GraphService::follow($u, $x);
    }
    GraphService::follow(make_user('fbo'), $x);
    $by = ProfileViewService::byId($me, $x)['followed_by'];
    check_same([3, 2], [$by['count'], count($by['people'])]);
    GraphService::block($c, $me);
    check_same(2, ProfileViewService::byId($me, $x)['followed_by']['count']);
    check_same(null, ProfileViewService::byId($x, $me)['followed_by']);
    check_same(null, ProfileViewService::byId($me, $me)['followed_by']);
    check_same(null, ProfileViewService::byId(0, $x)['followed_by']);
});

T::test('a place on a post: one I unlocked, outside my privacy zones; its page shows what I may see', function () {
    [$a, $b] = [make_user('pla'), make_user('plb')];
    $place = static fn (string $name, float $lat): int => Database::insert(
        "INSERT INTO city_places (city_id, osm_type, osm_id, kind, name, name_en, lat, lng, area_cell_id, created_at) VALUES (1, 'n', :o, 'museum', :n, :en, :lat, 25.13, 1, UTC_TIMESTAMP())",
        ['o' => random_int(10 ** 12, 10 ** 13), 'n' => $name, 'en' => 'E2E Museum', 'lat' => $lat]
    );
    $open = $place('E2E Μουσείο', 35.34);
    $home = $place('E2E Κοντά στο σπίτι', 35.36);
    check_throws(fn () => PostService::create($a, ['text' => 'x', 'place_id' => $open]), ValidationException::class, 'still locked');
    foreach ([$open, $home] as $id) {
        Database::execute('INSERT INTO user_place_cards (user_id, place_id, unlocked_at) VALUES (:u, :p, UTC_TIMESTAMP())', ['u' => $a, 'p' => $id]);
    }
    PrivacyZoneService::create($a, ['zone_type' => 'home', 'center' => ['lat' => 35.36, 'lng' => 25.1305], 'radius_meters' => 200]);
    check_throws(fn () => PostService::create($a, ['text' => 'x', 'place_id' => $home]), ValidationException::class, 'would say where home is');
    $p = PostService::create($a, ['text' => 'Εδώ', 'place_id' => $open, 'visibility' => 'public']);
    check_same(['id' => $open, 'name' => 'E2E Μουσείο', 'kind' => 'museum'], $p['place']);
    PostService::create($a, ['text' => 'Μόνο δικό μου', 'place_id' => $open, 'visibility' => 'private']);
    check_same([$p['id']], array_column(PostService::placeFeed($b, $open, null, null)[0], 'id'));
    check_same(2, count(PostService::placeFeed($a, $open, null, null)[0]));
    Database::execute('DELETE FROM city_places WHERE id IN (:a, :b)', ['a' => $open, 'b' => $home]);
    check_same(null, PostService::show($a, $p['id'])['place'], 'a place that no longer exists leaves the post');
});

T::test('the photo theme of the week: this week, with a photo, once each; my city and the people I follow', function () {
    [$a, $b, $c] = [make_user('tha'), make_user('thb'), make_user('thc')];
    $towns = array_map('intval', array_column(Database::fetchAll('SELECT id FROM cities WHERE is_active = 1 ORDER BY id LIMIT 2'), 'id'));
    foreach ([[$a, 0], [$b, 0], [$c, 1]] as [$u, $i]) {
        Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $towns[$i], 'u' => $u]);
    }
    check_same('2026-W53', ThemeService::week(strtotime('2026-12-31 12:00 UTC')));
    check_same('2027-W01', ThemeService::week(strtotime('2027-01-03 23:00 UTC')), 'Monday, in Greek time');
    check(ThemeService::title('2026-W53') === ThemeService::title('2027-W01') && ThemeService::title('2026-W52') !== ThemeService::title('2026-W51'));
    check(!ThemeService::valid('2026-W54') && !ThemeService::valid('2026-W00') && ThemeService::valid('2026-W53'));
    $now = ThemeService::week();
    check_throws(fn () => PostService::create($a, ['text' => 'x', 'theme' => $now]), ValidationException::class, 'needs a photo');
    check_throws(fn () => PostService::create($a, ['media_ids' => [shw_photo($a)], 'theme' => '2025-W01']), ValidationException::class, 'over');
    $p = PostService::create($a, ['media_ids' => [shw_photo($a)], 'theme' => $now, 'visibility' => 'city']);
    check_same(['week' => $now, 'title' => ThemeService::title($now)], $p['theme']);
    check_throws(fn () => PostService::create($a, ['media_ids' => [shw_photo($a)], 'theme' => $now]), ValidationException::class, 'once');
    check_same($p['id'], ThemeService::current($a)['my_post_id']);
    check_same([[$p['id']], null], [array_column(ThemeService::current($b)['photos'], 'post_id'), ThemeService::current($b)['my_post_id']]);
    check_same([], ThemeService::current($c)['photos'], 'another city');
    PostService::update($a, $p['id'], ['visibility' => 'public']);
    check_same([], ThemeService::current($c)['photos'], 'public, but nobody they know');
    GraphService::follow($c, $a);
    check_same(1, count(ThemeService::current($c)['photos']));
});

T::test('a post on the web: public posts of public profiles, checked every time, never indexed or cached', function () {
    $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
    [$a, $hidden, $reader] = [make_user('wea'), make_user('weh', 'private'), make_user('wer')];
    $p = PostService::create($a, ['text' => 'Για όλους <b>εδώ</b>', 'visibility' => 'public']);
    PostService::comment($reader, $p['id'], ['body' => 'Σχόλιο που μένει στην εφαρμογή']);
    check_same(absolute_url('/p/' . $p['id']), $p['web_url']);
    $get = static fn (int $id): array => http('GET', "$base/p/$id", null, ['Accept' => 'text/html', 'Accept-Language' => 'el']);
    $r = $get($p['id']);
    check_same(200, $r['status']);
    check(str_contains($r['body'], 'Για όλους &lt;b&gt;εδώ') && !str_contains($r['body'], 'Σχόλιο που μένει'), 'the text, not its comments');
    check(str_contains($r['body'], 'post%3A' . $p['id']), 'the store button remembers the post');
    check(str_contains($r['headers']['x-robots-tag'] ?? '', 'noindex') && str_contains($r['headers']['cache-control'] ?? '', 'no-store'));
    check_same(['post', $p['id']], (static fn ($l) => [$l['type'], $l['id']])(DeepLinkService::resolve($reader, '/p/' . $p['id'])));
    foreach ([[$a, 'followers'], [$a, 'city'], [$hidden, 'public']] as [$u, $v]) {
        Database::execute('UPDATE user_profiles SET city_id = 1 WHERE user_id = :u', ['u' => $u]);
        $other = PostService::create($u, ['text' => 'όχι στο web', 'visibility' => $v]);
        check_same([null, 404], [$other['web_url'], $get($other['id'])['status']], $v);
    }
    PostService::update($a, $p['id'], ['visibility' => 'followers']);
    check_same(404, $get($p['id'])['status'], 'taken back at once');
    check_throws(fn () => DeepLinkService::resolve($reader, '/p/' . $p['id']), HttpException::class);
    check_same(404, $get(999999999)['status']);
});

cleanup_test_users();
