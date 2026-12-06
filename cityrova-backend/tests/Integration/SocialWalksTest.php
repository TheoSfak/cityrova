<?php

declare(strict_types=1);

/*
 * Phase 5 against the development database, calling the services directly: co-walking tags
 * (buddies only, limits, one shared post, album), walk moments (rounded positions, pins snapped to
 * the shareable line or none), live cheers (buddies only, no location, rate limits), publishing
 * and the public route data, blocking, export and account deletion.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\CheerService;
use Cityrova\Modules\Walk\CompanionService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\MomentService;
use Cityrova\Modules\Walk\RouteService;
use Cityrova\Modules\Walk\WalkPostService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');

const SW_LAT = 35.3387;
const SW_LNG = 25.1342;

function sw_east(float $meters): float
{
    return SW_LNG + $meters / (111195.08 * cos(deg2rad(SW_LAT)));
}

function sw_iso(float $ts): string
{
    return gmdate('Y-m-d\TH:i:s', (int) floor($ts)) . '.000Z';
}

function sw_points(string $prefix, int $metres, float $t0): array
{
    $out = [];
    foreach (range(0, intdiv($metres, 5)) as $i) {
        $out[] = [
            'client_point_id' => $prefix . '-' . $i, 'lat' => SW_LAT, 'lng' => sw_east($i * 5),
            'recorded_at' => sw_iso($t0 + 4 * $i), 'accuracy' => 5, 'sequence_number' => $i,
        ];
    }
    return $out;
}

/** Starts a walk of $metres east; returns the session id (still recording when $finish is false). */
function sw_walk(int $userId, int $metres = 1200, bool $finish = true, bool $live = false): int
{
    $t0 = (float) (time() - 3000);
    [$s] = WalkSessionService::start($userId, [
        'client_session_id' => 'e2e-' . bin2hex(random_bytes(6)), 'started_at' => sw_iso($t0 - 2), 'live_cheers_enabled' => $live,
    ]);
    $points = sw_points('sw' . $s['id'], $metres, $t0);
    WalkSessionService::addPoints($userId, $s['id'], ['points' => $points, 'live_distance_meters' => $metres]);
    if ($finish) {
        WalkSessionService::finish($userId, $s['id'], ['point_count' => count($points), 'finished_at' => sw_iso($t0 + 4 * (count($points) - 1) + 1)]);
        WalkProcessor::process($s['id']);
    }
    return $s['id'];
}

function sw_throws(callable $fn, int $status, string $code): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        check_same([$status, $code], [$e->status, $e->errorCode]);
        return $e;
    }
    throw new RuntimeException("expected {$status} {$code}");
}

function sw_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

function sw_photo(int $userId): int
{
    $tmp = tempnam(sys_get_temp_dir(), 'swj');
    file_put_contents($tmp, jpeg_with_exif(96, 64));
    $media = MediaService::store($userId, $tmp, 'moment');
    @unlink($tmp);
    MediaService::process($media['id']);
    return $media['id'];
}

function sw_notes(int $userId, string $type): int
{
    return (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $userId, 't' => $type]);
}

/** No private geometry, raw points, zone or rounded position anywhere in an API structure. */
function sw_no_private(array $data): void
{
    $json = json_encode($data);
    foreach (['polyline_private', 'approx_lat', 'approx_lng', '"position"', 'center_lat', 'latitude'] as $needle) {
        check(!str_contains($json, $needle), "leaked {$needle}");
    }
}

$owner = make_user('swown');
$bud = make_user('swbud');
$bud2 = make_user('swbud2');
$stranger = make_user('swstr');
sw_buddies($owner, $bud);
sw_buddies($owner, $bud2);
GraphService::follow($stranger, $owner); // a follower, not a buddy
$w = [];

T::test('co-walking: buddies only, limits, notifications, one shared co-walk post', function () use ($owner, $bud, $bud2, $stranger, &$w) {
    $w['s'] = sw_walk($owner);
    check_throws(fn () => CompanionService::tag($owner, $w['s'], ['user_ids' => [$stranger]]), ValidationException::class);
    check_throws(fn () => CompanionService::tag($owner, $w['s'], ['user_ids' => []]), ValidationException::class);
    sw_throws(fn () => CompanionService::tag($bud, $w['s'], ['user_ids' => [$owner]]), 404, 'NOT_FOUND');
    $list = CompanionService::tag($owner, $w['s'], ['user_ids' => [$bud, $bud2, $owner, (string) $bud]]);
    check_same([[$bud, 'invited'], [$bud2, 'invited']], array_map(static fn ($c) => [$c['user']['id'], $c['status']], $list), 'self and duplicates dropped');
    check_same(1, sw_notes($bud, 'cowalk_tag'));
    check_same(null, WalkPostService::postIdFor($w['s']), 'no post before anyone confirms');

    [$tags] = CompanionService::myTags($bud, 'invited', null, null);
    check_same([$w['s']], array_column($tags, 'session_id'));
    check(isset($tags[0]['distance_meters']) && !isset($tags[0]['route']), 'stats, no route');
    sw_throws(fn () => CompanionService::respond($stranger, $w['s'], ['decision' => 'accept']), 404, 'NOT_FOUND');
    check_throws(fn () => CompanionService::respond($bud, $w['s'], ['decision' => 'maybe']), ValidationException::class);

    $r = CompanionService::respond($bud, $w['s'], ['decision' => 'accept']);
    check_same('accepted', $r['status']);
    check($r['post_id'] !== null, 'first confirmation creates the post');
    check_same(1, sw_notes($owner, 'cowalk_accepted'));
    CompanionService::respond($bud2, $w['s'], ['decision' => 'decline']);
    $post = PostService::show($owner, $r['post_id']);
    check_same(['co_walk', 'followers'], [$post['type'], $post['visibility']], 'owner default post visibility');
    check_same([$bud], array_column($post['walk']['companions'], 'id'), 'only confirmed companions');
    check(abs($post['walk']['distance_meters'] - 1200) <= 2, 'stats');
    check(count($post['walk']['route']['polyline_shareable']) >= 1, 'shareable line');
    check_same(null, $post['walk']['route']['web_url'], 'route not public yet');
    sw_no_private($post);
    // A follower sees it in their feed; the stranger is a follower too, the declined buddy is a buddy.
    check_same($r['post_id'], PostService::show($stranger, $r['post_id'])['id']);
    $w['post'] = $r['post_id'];

    // bud (confirmed) + 10 more would exceed the limit of 10 non-declined tags.
    $extra = [];
    for ($i = 0; $i < 10; $i++) {
        $u = make_user('swx' . $i);
        sw_buddies($owner, $u);
        $extra[] = $u;
    }
    check_throws(fn () => CompanionService::tag($owner, $w['s'], ['user_ids' => $extra]), ValidationException::class);
    CompanionService::tag($owner, $w['s'], ['user_ids' => array_slice($extra, 0, 8)]); // bud + 8 + declined bud2 = 9 active
    check_same(10, count(CompanionService::list($owner, $w['s'])));

    // The owner removes the only confirmed companion: the post goes back to a route post.
    CompanionService::remove($owner, $w['s'], $bud);
    check_same('route', PostService::show($owner, $w['post'])['type']);
    CompanionService::tag($owner, $w['s'], ['user_ids' => [$bud]]);
    CompanionService::respond($bud, $w['s'], ['decision' => 'accept']);
    check_same('co_walk', PostService::show($owner, $w['post'])['type']);
    check_same($w['post'], WalkPostService::postIdFor($w['s']), 'still one post per walk');
});

T::test('co-walking: tags made while recording turn into a post once the worker processes the walk', function () use ($owner, $bud) {
    $sid = sw_walk($owner, 1200, false);
    CompanionService::tag($owner, $sid, ['user_ids' => [$bud]]);
    CompanionService::respond($bud, $sid, ['decision' => 'accept']);
    check_same(null, WalkPostService::postIdFor($sid), 'no post while recording');
    $points = (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $sid]);
    WalkSessionService::finish($owner, $sid, ['point_count' => $points]);
    WalkProcessor::process($sid);
    $postId = WalkPostService::postIdFor($sid);
    check($postId !== null, 'post created by the worker');
    check_same('co_walk', PostService::show($bud, $postId)['type']);
    WalkSessionService::delete($owner, $sid);
});

T::test('moments: rounded position for the owner, pins snapped to the shareable line or none', function () use ($owner, $bud, $stranger, &$w) {
    $photo = sw_photo($owner);
    check_throws(fn () => MomentService::create($owner, $w['s'], ['vibe_tag' => 'sunset']), ValidationException::class, 'needs photo or words');
    check_throws(fn () => MomentService::create($owner, $w['s'], ['caption' => 'x', 'vibe_tag' => 'rave']), ValidationException::class);
    check_throws(fn () => MomentService::create($owner, $w['s'], ['caption' => 'x', 'lat' => '35.3']), ValidationException::class);
    sw_throws(fn () => MomentService::create($bud, $w['s'], ['caption' => 'x']), 404, 'NOT_FOUND');

    // On the shareable stretch (600 m), 8 m north of the line: pinned on the line.
    $on = MomentService::create($owner, $w['s'], [
        'media_id' => $photo, 'vibe_tag' => 'sunset', 'caption' => 'Ηλιοβασίλεμα στα τείχη',
        'lat' => SW_LAT + 8 / 111195.08, 'lng' => sw_east(600) + 0.0000123,
    ]);
    check_same(round(SW_LAT + 8 / 111195.08, 4), $on['position']['lat'], 'owner sees the position rounded to 4 decimals');
    // Near the start (50 m): inside the masked part, no pin.
    $start = MomentService::create($owner, $w['s'], ['caption' => 'Ξεκινάμε', 'vibe_tag' => 'coffee_walk', 'lat' => SW_LAT, 'lng' => sw_east(50)]);
    // 100 m off the line: no pin.
    MomentService::create($owner, $w['s'], ['caption' => 'Παράκαμψη', 'vibe_tag' => 'sunset', 'lat' => SW_LAT + 100 / 111195.08, 'lng' => sw_east(700)]);
    // No position at all.
    MomentService::create($owner, $w['s'], ['caption' => 'Χωρίς σημείο']);
    check_same(4, count(MomentService::list($owner, $w['s'])));
    check_throws(fn () => MomentService::create($owner, $w['s'], ['media_id' => $photo, 'caption' => 'again']), ValidationException::class, 'a photo is used once');
    check_throws(fn () => PostService::create($owner, ['media_ids' => [$photo]]), ValidationException::class, 'not reusable in a post');

    $post = PostService::show($stranger, $w['post']);
    $moments = $post['walk']['moments'];
    check_same(4, count($moments));
    check_same('sunset', $post['walk']['vibe_tag'], 'most frequent vibe');
    $pinned = array_values(array_filter($moments, static fn ($m) => $m['pin'] !== null));
    check_same(1, count($pinned), 'only the moment near the shareable line gets a pin');
    check_same('Ηλιοβασίλεμα στα τείχη', $pinned[0]['caption']);
    check(abs($pinned[0]['pin']['lat'] - SW_LAT) < 0.00002, 'the pin sits on the line, not at the photo position');
    check(Geo::distance($pinned[0]['pin']['lat'], $pinned[0]['pin']['lng'], SW_LAT, sw_east(600)) < 5, 'at the right place along it');
    check_same('ready', $pinned[0]['photo']['status']);
    sw_no_private($post);

    MomentService::delete($owner, $w['s'], $start['id']);
    check_same(3, count(MomentService::list($owner, $w['s'])));
});

T::test('live cheers: buddies only, no location, rate limits, opt-in and switch', function () use ($owner, $bud, $stranger, $bud2) {
    $sid = sw_walk($owner, 600, false, true);
    WalkSessionService::addPoints($owner, $sid, ['points' => [sw_points('late', 5, time() - 60)[0]], 'live_distance_meters' => 2345]);
    $live = CheerService::liveWalks($bud);
    check_same([$sid], array_column($live, 'session_id'));
    check_same([2300, 'walking', 0, true], [$live[0]['distance_meters'], $live[0]['state'], $live[0]['cheer_count'], $live[0]['can_cheer']], 'distance rounded to 100 m');
    check_same(['session_id', 'walker', 'state', 'started_at', 'distance_meters', 'cheer_count', 'my_cheers', 'can_cheer'], array_keys($live[0]), 'nothing else: no city, no position');
    check_same([], CheerService::liveWalks($stranger), 'followers who are not buddies see nothing');
    check_same([], CheerService::liveWalks($owner), 'not your own walk');

    sw_throws(fn () => CheerService::cheer($stranger, $sid, []), 404, 'NOT_FOUND');
    sw_throws(fn () => CheerService::cheer($owner, $sid, []), 404, 'NOT_FOUND');
    check_throws(fn () => CheerService::cheer($bud, $sid, ['type' => 'boo']), ValidationException::class);
    check_same(1, CheerService::cheer($bud, $sid, ['type' => 'fire'])['cheer_count']);
    sw_throws(fn () => CheerService::cheer($bud, $sid, []), 429, 'CHEER_TOO_SOON');
    check_same(2, CheerService::cheer($bud2, $sid, [])['cheer_count']);
    check_same(2, sw_notes($owner, 'walk_cheer'), 'one per buddy');
    Database::execute("UPDATE walk_cheers SET created_at = created_at - INTERVAL 1 MINUTE WHERE session_id = :s", ['s' => $sid]);
    CheerService::cheer($bud, $sid, ['type' => 'clap']);
    check_same(2, sw_notes($owner, 'walk_cheer'), 'a second cheer while the first is unread adds no notification');
    check_same(false, CheerService::liveWalks($bud)[0]['can_cheer']);
    $mine = WalkSessionService::show($owner, $sid);
    check_same([3, ['clap', 'bravo', 'fire']], [$mine['cheer_count'], array_column($mine['cheers'], 'type')]);
    check_same($bud, $mine['cheers'][2]['sender']['id']);

    // The walker switches it off mid-walk; then the privacy setting forbids switching it on.
    CheerService::setLive($owner, $sid, ['live_cheers_enabled' => false]);
    check_same([], CheerService::liveWalks($bud));
    sw_throws(fn () => CheerService::cheer($bud2, $sid, []), 409, 'WALK_NOT_LIVE');
    Database::execute('UPDATE user_privacy_settings SET allow_live_cheers = 0 WHERE user_id = :u', ['u' => $owner]);
    sw_throws(fn () => CheerService::setLive($owner, $sid, ['live_cheers_enabled' => true]), 422, 'CHEERS_DISABLED');
    Database::execute('UPDATE user_privacy_settings SET allow_live_cheers = 1 WHERE user_id = :u', ['u' => $owner]);
    check_same(true, CheerService::setLive($owner, $sid, ['live_cheers_enabled' => true])['live_cheers_enabled']);
    // A walk with no upload for 20 minutes no longer counts as live.
    Database::execute('UPDATE walking_sessions SET last_activity_at = UTC_TIMESTAMP() - INTERVAL 21 MINUTE WHERE id = :id', ['id' => $sid]);
    check_same([], CheerService::liveWalks($bud));
    WalkSessionService::cancel($owner, $sid);
    sw_throws(fn () => CheerService::setLive($owner, $sid, ['live_cheers_enabled' => false]), 409, 'SESSION_CLOSED');
});

T::test('publish: valid walks only, public page data from the shareable line, unpublish', function () use ($owner, $bud, &$w) {
    $routeId = (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $w['s']]);
    $slug = (string) Database::fetchValue('SELECT slug FROM walking_routes WHERE id = :id', ['id' => $routeId]);
    check_same(null, RouteService::publicBySlug($slug), 'private route: no page');
    sw_throws(fn () => WalkPostService::publish($bud, $routeId, ['visibility' => 'public']), 404, 'NOT_FOUND');
    check_throws(fn () => WalkPostService::publish($owner, $routeId, ['visibility' => 'private']), ValidationException::class);

    $r = WalkPostService::publish($owner, $routeId, ['visibility' => 'public', 'text' => 'Γύρος στα τείχη']);
    check_same(['public', $w['post']], [$r['route']['visibility'], $r['post_id']], 'the existing co-walk post is reused');
    check(str_ends_with($r['web_url'], '/r/' . $slug), $r['web_url']);
    $post = PostService::show(0, $w['post']);
    check_same(['public', 'Γύρος στα τείχη', 'co_walk'], [$post['visibility'], $post['text'], $post['type']]);
    check_same($r['web_url'], $post['walk']['route']['web_url']);

    $page = RouteService::publicBySlug($slug);
    check($page !== null, 'public page data');
    sw_no_private($page);
    $points = array_merge(...array_map([Geo::class, 'decode'], $page['polyline_shareable']));
    foreach ($points as [$lat, $lng]) {
        check(Geo::distance($lat, $lng, SW_LAT, SW_LNG) >= 199 && Geo::distance($lat, $lng, SW_LAT, sw_east(1200)) >= 199, 'ends masked');
    }
    check_same(3, count($page['moments']));

    // A private profile gets no page even for a public route.
    Database::execute("UPDATE user_profiles SET profile_visibility = 'private' WHERE user_id = :u", ['u' => $owner]);
    check_same(null, RouteService::publicBySlug($slug));
    Database::execute("UPDATE user_profiles SET profile_visibility = 'public' WHERE user_id = :u", ['u' => $owner]);

    WalkPostService::unpublish($owner, $routeId);
    check_same(null, RouteService::publicBySlug($slug));
    check_same(null, PostService::show($owner, $w['post'])['walk']['route']['web_url']);
    WalkPostService::publish($owner, $routeId, ['visibility' => 'public', 'share_to_feed' => false]);
    check(RouteService::publicBySlug($slug) !== null, 'republished without touching the post');

    // A too-short walk cannot be published or tagged.
    $short = sw_walk($owner, 60);
    $shortRoute = Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $short]);
    check_same(null, $shortRoute, 'no route for a too-short walk');
    sw_throws(fn () => CompanionService::tag($owner, $short, ['user_ids' => [$bud]]), 422, 'WALK_NOT_SHAREABLE');
    WalkSessionService::delete($owner, $short);
});

T::test('co-walk album: owner and confirmed companions add photos, the adder or owner removes', function () use ($owner, $bud, $bud2, $stranger, &$w) {
    // What the app reads to offer "Add photos": the owner and confirmed companions only.
    check_same(true, PostService::show($owner, $w['post'])['walk']['can_add_photos'], 'owner may add');
    check_same(true, PostService::show($bud, $w['post'])['walk']['can_add_photos'], 'confirmed companion may add');
    foreach ([$bud2, $stranger] as $other) {
        try {
            check_same(false, PostService::show($other, $w['post'])['walk']['can_add_photos'], 'others may not');
        } catch (\Cityrova\Core\Http\HttpException) { /* cannot see the post at all */ }
    }
    $mine = sw_photo($bud);
    $r = WalkPostService::addPhotos($bud, $w['post'], ['media_ids' => [$mine]]);
    check_same([[$mine, $bud]], array_map(static fn ($m) => [$m['id'], $m['added_by']], $r['media']));
    sw_throws(fn () => WalkPostService::addPhotos($bud2, $w['post'], ['media_ids' => [sw_photo($bud2)]]), 403, 'ALBUM_NOT_ALLOWED');
    sw_throws(fn () => WalkPostService::addPhotos($stranger, $w['post'], ['media_ids' => [sw_photo($stranger)]]), 403, 'ALBUM_NOT_ALLOWED');
    check_throws(fn () => WalkPostService::addPhotos($owner, $w['post'], ['media_ids' => [$mine]]), ValidationException::class, 'someone else\'s photo');
    $ownerPhoto = sw_photo($owner);
    WalkPostService::addPhotos($owner, $w['post'], ['media_ids' => [$ownerPhoto]]);
    sw_throws(fn () => WalkPostService::removePhoto($bud, $w['post'], $ownerPhoto), 404, 'NOT_FOUND');
    WalkPostService::removePhoto($owner, $w['post'], $mine);
    check_same([$ownerPhoto], array_column(PostService::show($owner, $w['post'])['media'], 'id'));
    check_same(null, MediaService::find($mine), 'the removed photo is erased');
});

T::test('blocking drops tags between the two people and the post follows', function () use ($owner, $bud) {
    $sid = sw_walk($owner);
    CompanionService::tag($owner, $sid, ['user_ids' => [$bud]]);
    CompanionService::respond($bud, $sid, ['decision' => 'accept']);
    $postId = WalkPostService::postIdFor($sid);
    GraphService::block($bud, $owner);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walk_session_companions WHERE session_id = :s', ['s' => $sid]));
    check_same('route', PostService::show($owner, $postId)['type']);
    GraphService::unblock($bud, $owner);
    sw_buddies($owner, $bud);
    // Deleting the post frees the walk so it can be shared again.
    PostService::delete($owner, $postId);
    $routeId = (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $sid]);
    $again = WalkPostService::publish($owner, $routeId, ['visibility' => 'buddies']);
    check($again['post_id'] !== null && $again['post_id'] !== $postId, 'a new post');
    WalkSessionService::delete($owner, $sid);
});

T::test('export and account deletion cover tags, moments and cheers', function () use ($owner, $bud, &$w) {
    // The block in the previous test removed every tag between them, the first walk's included.
    CompanionService::tag($owner, $w['s'], ['user_ids' => [$bud]]);
    CompanionService::respond($bud, $w['s'], ['decision' => 'accept']);
    check_same('co_walk', PostService::show($owner, $w['post'])['type']);
    $sid = sw_walk($owner, 600, false, true);
    CheerService::cheer($bud, $sid, ['type' => 'heart']);
    $export = (new ReflectionMethod(ExportService::class, 'collect'))->invoke(null, $owner);
    $walk = array_values(array_filter($export['walks'], static fn ($s) => (int) $s['id'] === $w['s']))[0];
    check_same(3, count($walk['moments']));
    check(isset($walk['moments'][0]['position']) || isset($walk['moments'][1]['position']), 'the owner gets their own positions');
    check(count($walk['companions']) >= 1, 'tags given');
    $budExport = (new ReflectionMethod(ExportService::class, 'collect'))->invoke(null, $bud);
    check(count($budExport['cowalk_tags_received']) >= 1 && count($budExport['cheers_sent']) >= 1, 'tags received, cheers sent');

    AccountDeletionService::purgeContent($bud);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walk_session_companions WHERE companion_user_id = :u', ['u' => $bud]));
    check_same(0, (int) Database::fetchValue('SELECT cheer_count FROM walking_sessions WHERE id = :id', ['id' => $sid]), 'cheer count recounted');
    check_same('route', PostService::show($owner, $w['post'])['type'], 'the co-walk post lost its only confirmed companion');
    WalkSessionService::cancel($owner, $sid);

    AccountDeletionService::purgeContent($owner);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walk_moments WHERE user_id = :u', ['u' => $owner]));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walking_sessions WHERE user_id = :u', ['u' => $owner]));
});

Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask', 'media.process')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
