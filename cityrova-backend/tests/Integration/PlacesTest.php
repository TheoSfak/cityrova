<?php

declare(strict_types=1);

/*
 * Place cards: a city's landmarks from OpenStreetMap (kinds, inside the neighbourhoods only, one card per
 * place, rare ones with a Wikipedia article and its summary as their story); cards from earlier walks added
 * quietly; a walk unlocking the places within reach, with points and one notice, once; the album (locked
 * cards without a name, stories in the right language, 404 for nothing); sets and achievements; the bingo
 * square only from its first week; export and deletion. Over HTTP: signed in only, and on the fog map.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Lang;
use Cityrova\Modules\Bingo\BingoService;
use Cityrova\Modules\Explore\ExploreService as E;
use Cityrova\Modules\Explore\PlaceService as P;
use Cityrova\Support\H3;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

Database::execute("DELETE FROM cities WHERE slug = 'e2e-places-city'");
$cityId = Database::insert(
    "INSERT INTO cities (slug, name, name_en, country_code, timezone, center_lat, center_lng, population, is_active, created_at)
     VALUES ('e2e-places-city', 'Τοπιούπολη', 'Placeton', 'GR', 'Europe/Athens', 34.3, 24.6, 50000, 1, UTC_TIMESTAMP())"
);
$city = \Cityrova\Modules\City\CityService::find($cityId);

/** A point $north and $east metres from another. */
function pl_at(float $lat, float $lng, float $north, float $east): array
{
    return [$lat + $north / 111320, $lng + $east / (111320 * cos(deg2rad($lat)))];
}

/** A finished walk through the cells of these points, with an end time. */
function pl_walk(int $userId, int $cityId, array $points, string $finished): int
{
    $s = Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :f, :l, 1800, 2500, 'private', 'valid', :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-pl-' . bin2hex(random_bytes(6)), 's' => $finished, 'f' => $finished, 'l' => $finished, 'city' => $cityId]
    );
    $cells = [];
    foreach ($points as [$lat, $lng]) {
        $cells[H3::latLngToCell($lat, $lng, 10)] = true;
    }
    foreach (array_keys($cells) as $cell) {
        Database::execute(
            'INSERT INTO user_heatmap_visits (user_id, session_id, h3_cell_id, city_cell_id, area_cell_id, visit_date, visit_count, is_shareable)
             VALUES (:u, :s, :h, :p, :a, :d, 1, 0)',
            ['u' => $userId, 's' => $s, 'h' => $cell, 'p' => H3::cellToParent($cell, 9), 'a' => E::areaOf($cell), 'd' => substr($finished, 0, 10)]
        );
    }
    return $s;
}

$points = static fn (int $u, string $reason): int => (int) Database::fetchValue(
    'SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = :r', ['u' => $u, 'r' => $reason]
);
$notes = static fn (int $u): int => (int) Database::fetchValue(
    "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'place_cards'", ['u' => $u]
);
$cards = static fn (int $u): array => array_map('intval', array_column(Database::fetchAll(
    'SELECT place_id FROM user_place_cards WHERE user_id = :u ORDER BY place_id', ['u' => $u]
), 'place_id'));

// Neighbourhoods first (named, so places may follow), every one with streets.
E::$transport = static function (string $url, string $body): array {
    $elements = [];
    for ($i = 0, $n = substr_count(urldecode($body), 'out count;'); $i < $n; $i++) {
        $elements[] = ['type' => 'count', 'tags' => ['ways' => '100']];
    }
    return ['status' => 200, 'body' => json_encode(['elements' => $elements])];
};
$districts = E::districts($city);
E::fetchNames($cityId);
E::$transport = null;
$c = [(float) $districts[0]['center_lat'], (float) $districts[0]['center_lng']];
$d2 = [(float) $districts[1]['center_lat'], (float) $districts[1]['center_lng']];

$museum = pl_at($c[0], $c[1], 200, 0);
$church = pl_at($c[0], $c[1], -300, 300);
$fountain = pl_at($c[0], $c[1], 0, -400);
$view = $d2;
$requests = [];
P::$transport = static function (string $url, ?string $body) use ($museum, $church, $fountain, $view, &$requests): array {
    $requests[] = [$url, $body];
    if ($body === null) {
        // Wikipedia: the Greek article only.
        if (!str_contains($url, 'el.wikipedia')) {
            return ['status' => 404, 'body' => '{}'];
        }
        return ['status' => 200, 'body' => json_encode([
            'type' => 'standard',
            'extract' => 'Το Μουσείο Δοκιμής ιδρύθηκε το 1900. ' . str_repeat('Έχει πολλές αίθουσες με ευρήματα. ', 40),
            'content_urls' => ['mobile' => ['page' => 'https://el.m.wikipedia.org/wiki/Μουσείο_Δοκιμής']],
        ])];
    }
    $node = static fn (int $id, array $at, array $tags): array => ['type' => 'node', 'id' => $id, 'lat' => $at[0], 'lon' => $at[1], 'tags' => $tags];
    return ['status' => 200, 'body' => json_encode(['elements' => [
        $node(1, $museum, ['tourism' => 'museum', 'name' => 'Μουσείο Δοκιμής', 'name:en' => 'Test Museum', 'wikipedia' => 'el:Μουσείο Δοκιμής']),
        $node(2, $church, ['amenity' => 'place_of_worship', 'name' => 'Άγιος Δοκιμός']),
        // The same church as a building: one card.
        ['type' => 'way', 'id' => 3, 'center' => ['lat' => $church[0] + 0.0003, 'lon' => $church[1]], 'tags' => ['building' => 'church', 'amenity' => 'place_of_worship', 'name' => 'Άγιος Δοκιμός']],
        $node(4, $fountain, ['amenity' => 'fountain', 'name' => 'Κρήνη Δοκιμής']),
        $node(5, $view, ['tourism' => 'viewpoint', 'name' => 'Θέα Δοκιμής']),
        // Two pieces of a city wall far apart, with one article: one card.
        ['type' => 'way', 'id' => 10, 'center' => ['lat' => $view[0] + 0.004, 'lon' => $view[1]], 'tags' => ['historic' => 'citywalls', 'name' => 'Τείχη Δοκιμής', 'wikipedia' => 'el:Τείχη Δοκιμής']],
        ['type' => 'way', 'id' => 11, 'center' => ['lat' => $view[0] - 0.004, 'lon' => $view[1]], 'tags' => ['historic' => 'citywalls', 'name' => 'Τείχη Δοκιμής', 'wikipedia' => 'el:Τείχη Δοκιμής']],
        // Not cards: a plaque, a roadside shrine, a park out at sea, a museum with no name.
        $node(6, $church, ['historic' => 'memorial', 'memorial' => 'plaque', 'name' => 'Πλάκα']),
        $node(7, $fountain, ['historic' => 'wayside_shrine', 'name' => 'Εικονοστάσι']),
        $node(8, [33.0, 24.6], ['leisure' => 'park', 'name' => 'Πάρκο στη θάλασσα']),
        $node(9, $museum, ['tourism' => 'museum']),
    ]])];
};

try {
    T::test('places: OpenStreetMap kinds inside the neighbourhoods, one card per place, rare ones with a story', function () use ($cityId, &$requests, $museum, $points, $notes, $cards, $city) {
        check_same('fortress', P::kindOf(['historic' => 'castle']));
        check_same('ruins', P::kindOf(['historic' => 'castle', 'ruins' => 'castle', 'castle_type' => 'palace']), 'Knossos');
        check_same('monument', P::kindOf(['historic' => 'memorial', 'memorial' => 'statue']));
        check_same(null, P::kindOf(['historic' => 'memorial', 'memorial' => 'plaque']));
        check_same('lighthouse', P::kindOf(['man_made' => 'lighthouse', 'historic' => 'yes']));
        check_same(null, P::kindOf(['shop' => 'bakery']));

        // Someone walked past the museum before the city's places came: their card arrives quietly.
        $early = make_user('plea');
        pl_walk($early, $cityId, [$museum], (new DateTimeImmutable('-3 days'))->format('Y-m-d') . ' 09:00:00');

        P::fetch($cityId);
        $rows = Database::fetchAll('SELECT * FROM city_places WHERE city_id = :c ORDER BY osm_id', ['c' => $cityId]);
        check_same(['museum', 'worship', 'fountain', 'viewpoint', 'fortress'], array_column($rows, 'kind'));
        check_same([1, 0, 0, 0, 1], array_map('intval', array_column($rows, 'rare')));
        check_same('el:Μουσείο Δοκιμής', $rows[0]['wikipedia']);
        check(str_contains((string) end($requests)[1], 'nwr'), 'one Overpass call with only the box');
        check(!str_contains((string) end($requests)[1], 'user'), 'no user data');
        check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE job = 'places.stories' AND payload_json = :p", ['p' => json_encode(['city_id' => $cityId])]));

        check_same([(int) $rows[0]['id']], $cards($early), 'the earlier walk unlocked the museum');
        check_same(null, Database::fetchValue('SELECT session_id FROM user_place_cards WHERE user_id = :u', ['u' => $early]));
        check_same(0, $points($early, 'place_card_rare') + $points($early, 'place_card'), 'no points for the past');
        check_same(0, $notes($early), 'no notice for the past');

        P::fetchStories($cityId);
        $story = (string) Database::fetchValue('SELECT story_el FROM city_places WHERE id = :id', ['id' => $rows[0]['id']]);
        check(str_starts_with($story, 'Το Μουσείο Δοκιμής ιδρύθηκε το 1900.'), $story);
        check(mb_strlen($story) <= P::STORY_CHARS && str_ends_with($story, '.'), 'cut at a sentence');
        check_same(null, Database::fetchValue('SELECT story_en FROM city_places WHERE id = :id', ['id' => $rows[0]['id']]));
        check(Database::fetchValue('SELECT stories_at FROM explore_cities WHERE city_id = :c', ['c' => $cityId]) !== null);

        // Fetched once: ensure() queues nothing more.
        Database::execute("DELETE FROM jobs WHERE job = 'places.fetch' AND payload_json = :p", ['p' => json_encode(['city_id' => $cityId])]);
        P::ensure($cityId);
        check_same(0, (int) Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE job = 'places.fetch' AND payload_json = :p", ['p' => json_encode(['city_id' => $cityId])]));
        // A failed call throws, for the queue to try again.
        P::$transport = fn () => ['status' => 429, 'body' => ''];
        check_throws(fn () => P::fetch($cityId), RuntimeException::class);
    });

    T::test('a walk unlocks the places within reach: points, one notice, once; others are not reached', function () use ($cityId, $museum, $church, $fountain, $points, $notes, $cards) {
        $ids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM city_places WHERE city_id = :c ORDER BY osm_id', ['c' => $cityId]), 'id'));
        $a = make_user('plwa');
        $now = gmdate('Y-m-d H:i:s');
        // Past the museum and the church; 400 m from the fountain.
        $s = pl_walk($a, $cityId, [$museum, $church, pl_at($fountain[0], $fountain[1], 400, 0)], $now);
        $sorted = static function (array $l): array {
            sort($l);
            return $l;
        };
        check_same($sorted([$ids[0], $ids[1]]), $sorted(P::walkProcessed($s)));
        check_same($sorted([$ids[0], $ids[1]]), $cards($a));
        check_same(10, $points($a, 'place_card_rare'));
        check_same(3, $points($a, 'place_card'));
        check_same(1, $notes($a));
        $payload = json_decode((string) Database::fetchValue("SELECT payload_json FROM notifications WHERE user_id = :u AND event_type = 'place_cards'", ['u' => $a]), true);
        check_same([$ids[0], 2, 1], [$payload['place'], $payload['count'], $payload['rare']], 'the rare one is named first');
        check_same('Μουσείο Δοκιμής', $payload['name'], 'in the Greek-speaking recipient\'s language');

        // Processing the walk again changes nothing.
        check_same([], P::walkProcessed($s));
        check_same(13, $points($a, 'place_card_rare') + $points($a, 'place_card'));
        check_same(1, $notes($a));

        // About 80 m from the fountain still reaches it.
        $s2 = pl_walk($a, $cityId, [pl_at($fountain[0], $fountain[1], 0, 80)], $now);
        $cell = H3::latLngToCell(...array_merge(pl_at($fountain[0], $fountain[1], 0, 80), [10]));
        [$clat, $clng] = H3::cellToLatLng($cell);
        $dist = \Cityrova\Modules\Walk\Geo::distance($clat, $clng, $fountain[0], $fountain[1]);
        check_same($dist <= P::UNLOCK_M ? [$ids[2]] : [], P::walkProcessed($s2), 'reach is the cell\'s centre within ' . P::UNLOCK_M . ' m (' . round($dist) . ' m)');
    });

    T::test('the album: owner only, locked cards without a name, stories in the right language, sets and achievements', function () use ($cityId, $city, $museum, $church, $fountain, $view) {
        $ids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM city_places WHERE city_id = :c ORDER BY osm_id', ['c' => $cityId]), 'id'));
        $a = make_user('plal');
        $b = make_user('plbl');
        $now = gmdate('Y-m-d H:i:s');
        P::walkProcessed(pl_walk($a, $cityId, [$museum, $church, $fountain], $now));

        $album = Lang::using('el', fn () => P::album($a, 'e2e-places-city'));
        check_same(true, $album['ready']);
        check_same([5, 3, 2, 1], [$album['total'], $album['unlocked'], $album['rare']['total'], $album['rare']['unlocked']]);
        $byId = array_column($album['cards'], null, 'id');
        check_same(null, $byId[$ids[3]]['name'], 'a locked card keeps its name');
        check_same(false, $byId[$ids[3]]['unlocked']);
        check_same('Μουσείο Δοκιμής', $byId[$ids[0]]['name']);
        check_same('Test Museum', Lang::using('en', fn () => P::album($a, 'e2e-places-city'))['cards'][array_search($ids[0], array_column($album['cards'], 'id'), true)]['name']);
        $centre = array_values(array_filter($album['areas'], fn ($x) => $x['total'] === 3))[0];
        check_same(3, $centre['unlocked']);

        // Someone else's album is their own.
        check_same(0, P::album($b, 'e2e-places-city')['unlocked']);

        $card = Lang::using('en', fn () => P::card($a, $ids[0]));
        check_same('el', $card['story_lang'], 'English asks, only Greek exists');
        check(str_starts_with((string) $card['story'], 'Το Μουσείο'));
        check_same('https://el.m.wikipedia.org/wiki/Μουσείο_Δοκιμής', $card['source']);
        check(is_int($card['walk_id']));
        $locked = P::card($a, $ids[3]);
        check_same(false, $locked['unlocked']);
        check(!array_key_exists('story', $locked) && $locked['name'] === null, 'nothing of a locked card\'s story');
        check_same(404, (function () {
            try {
                P::card(1, 2147483000);
            } catch (HttpException $e) {
                return $e->status;
            }
            return 0;
        })());

        // Every card of the centre: a set. Achievements count cards, rare ones and sets.
        check_same(['place_cards' => 3, 'place_cards_rare' => 1, 'place_sets' => 1], P::stats($a));
        check(in_array('cards_set', array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u', ['u' => $a]), 'code'), true), 'a whole neighbourhood');

        // The fog map shows every card, locked ones without a name.
        $pins = E::show($a, 'e2e-places-city')['places'];
        check_same(5, count($pins));
        check_same(2, count(array_filter($pins, fn ($p) => $p['name'] === null)));

        // Export, and deletion.
        check_same(3, count(P::export($a)));
        P::purgeUser($a);
        check_same(0, P::stats($a)['place_cards']);
    });

    T::test('the bingo square for place cards only from its first week', function () {
        check(!in_array('cards_2', BingoService::card('2026-12-07'), true), 'cards already dealt stay the same');
        $seen = false;
        $week = new DateTimeImmutable('2026-12-14');
        for ($i = 0; $i < 60 && !$seen; $i++) {
            $seen = in_array('cards_2', BingoService::card($week->modify("+{$i} weeks")->format('Y-m-d')), true);
        }
        check($seen, 'it turns up after 14 December');
    });

    T::test('place cards over HTTP: the album and a card, signed in only', function () use ($cityId, $museum) {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
        $a = make_user('plht', 'public', 'E2e-places-pass-1');
        $r = http('POST', $base . '/auth/login', ['email' => user_email($a), 'password' => 'E2e-places-pass-1', 'device_name' => 'test']);
        check_same(200, $r['status']);
        $h = ['Authorization' => 'Bearer ' . $r['json']['data']['tokens']['access_token']];
        P::walkProcessed(pl_walk($a, $cityId, [$museum], gmdate('Y-m-d H:i:s')));
        $album = http('GET', $base . '/places?city=e2e-places-city', null, $h);
        check_same(200, $album['status'], $album['body']);
        check_same(1, $album['json']['data']['unlocked']);
        $id = $album['json']['data']['cards'][0]['id'];
        $card = http('GET', $base . '/places/' . $id, null, $h);
        check_same(200, $card['status']);
        check(is_string($card['json']['data']['story']));
        check_same(404, http('GET', $base . '/places/2147483000', null, $h)['status']);
        check_same(401, http('GET', $base . '/places')['status']);
        check_same(401, http('GET', $base . '/places/' . $id)['status']);
    });
} finally {
    E::$transport = null;
    P::$transport = null;
    cleanup_test_users();
    Database::execute("DELETE FROM jobs WHERE job IN ('explore.names', 'places.fetch', 'places.stories') AND payload_json LIKE :p", ['p' => '%"city_id":' . $cityId . '}%']);
    Database::execute("DELETE FROM cities WHERE slug = 'e2e-places-city'");
}
