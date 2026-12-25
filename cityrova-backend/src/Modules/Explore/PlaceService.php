<?php

declare(strict_types=1);

namespace Cityrova\Modules\Explore;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Lang;
use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\H3;

/**
 * Place cards: a city's landmarks that a walk unlocks into the person's album.
 *
 *  - Places come from OpenStreetMap, once per city, after its neighbourhoods are named (job places.fetch, one
 *    Overpass call with only the neighbourhoods' box): museums, viewpoints, castles and walls, ruins,
 *    monuments, churches, fountains, parks, squares, lighthouses, public art, inside the neighbourhoods,
 *    at most MAX_PLACES. A place with a Greek or English Wikipedia article is a rare card, and that
 *    article's summary is its story (job places.stories, one request per article, no user data).
 *  - A walk unlocks a place when one of its cells (about 70 m) has its centre within UNLOCK_M of it. Every
 *    cell counts, privacy zones too: the album is private, like the fog. A card once unlocked stays.
 *  - A new card pays place_card (rare: place_card_rare) and one notice per walk; cards from walks made before
 *    a city's places arrived are added quietly, without points.
 *  - Others never see the album. Only the achievements show, like any achievement.
 */
final class PlaceService
{
    public const UNLOCK_M = 100;
    public const MAX_PLACES = 250;
    public const STORY_CHARS = 700;
    /** Cards a neighbourhood needs before "all its cards" counts as a set. */
    public const SET_MIN = 3;
    /** Two places with the same name this close are one (a church's point and its building); so are those with one article. */
    private const SAME_M = 200;
    /** Kinds, best first when a city has more places than MAX_PLACES. */
    public const KINDS = ['fortress', 'ruins', 'museum', 'lighthouse', 'viewpoint', 'monument', 'square', 'fountain',
        'worship', 'park', 'gallery', 'attraction', 'historic', 'artwork'];
    private const SKIP_HISTORIC = ['wayside_shrine', 'wayside_cross', 'boundary_stone', 'milestone', 'memorial_plaque', 'yes', 'district'];

    /** Tests: replaces HTTP. fn(string $url, ?string $body): array{status:int, body:string}; a null body is a GET. */
    public static $transport = null;

    // ------------------------------------------------------------------ the places of a city

    /** The kind of an OpenStreetMap feature, or null for one that is not a card. */
    public static function kindOf(array $tags): ?string
    {
        $t = static fn (string $k): string => (string) ($tags[$k] ?? '');
        if ($t('man_made') === 'lighthouse') {
            return 'lighthouse';
        }
        $tourism = $t('tourism');
        if ($tourism === 'museum') {
            return 'museum';
        }
        if ($tourism === 'gallery') {
            return 'gallery';
        }
        if ($tourism === 'viewpoint') {
            return 'viewpoint';
        }
        $historic = $t('historic');
        // An excavated palace or town tagged as a castle is still an ancient site.
        if (in_array($historic, ['archaeological_site', 'ruins'], true) || !in_array($t('ruins'), ['', 'no'], true) || $t('archaeological_site') !== '') {
            return 'ruins';
        }
        if (in_array($historic, ['castle', 'fort', 'citywalls', 'city_gate', 'bastion', 'tower'], true)) {
            return 'fortress';
        }
        if ($historic === 'memorial' && in_array($t('memorial'), ['plaque', 'stolperstein', 'blue_plaque'], true)) {
            return null;
        }
        if ($historic === 'monument' || $historic === 'memorial') {
            return 'monument';
        }
        if ($t('amenity') === 'fountain' || $historic === 'fountain') {
            return 'fountain';
        }
        if ($t('amenity') === 'place_of_worship' || in_array($historic, ['church', 'monastery', 'chapel', 'mosque'], true)) {
            return 'worship';
        }
        if ($t('place') === 'square') {
            return 'square';
        }
        if ($t('leisure') === 'park') {
            return 'park';
        }
        if ($tourism === 'artwork') {
            return 'artwork';
        }
        if ($tourism === 'attraction') {
            return 'attraction';
        }
        if ($historic !== '' && !in_array($historic, self::SKIP_HISTORIC, true)) {
            return 'historic';
        }
        return null;
    }

    /** "el:Τίτλος" style links to a Greek or English article, by language. */
    private static function articles(array $tags): array
    {
        $out = [];
        foreach (['wikipedia', 'wikipedia:el', 'wikipedia:en'] as $key) {
            $v = trim((string) ($tags[$key] ?? ''));
            if ($v === '') {
                continue;
            }
            if ($key !== 'wikipedia') {
                $v = substr($key, 10) . ':' . preg_replace('/^(el|en):/', '', $v);
            }
            if (preg_match('/^(el|en):(.+)$/u', $v, $m)) {
                $out[$m[1]] ??= $m[2];
            }
        }
        return $out;
    }

    /**
     * Job: one Overpass call for a city's places (after its neighbourhoods are named), then the cards from
     * walks already made there, quietly. Throws on a failed call, so the queue tries again later.
     */
    public static function fetch(int $cityId): void
    {
        $url = (string) config('maps.overpass_url', '');
        $city = CityService::find($cityId);
        if ($url === '' || !$city) {
            return;
        }
        $areas = [];
        foreach (ExploreService::districts($city) as $d) {
            $areas[(int) $d['area_cell_id']] = true;
        }
        if (!$areas) {
            return;
        }
        $all = array_merge(...array_map(static fn (int $a): array => H3::cellToBoundary($a), array_keys($areas)));
        $box = sprintf('%.5f,%.5f,%.5f,%.5f', min(array_column($all, 0)), min(array_column($all, 1)), max(array_column($all, 0)), max(array_column($all, 1)));
        $query = '[out:json][timeout:120];('
            . 'nwr["tourism"~"^(museum|gallery|viewpoint|attraction|artwork)$"]["name"](' . $box . ');'
            . 'nwr["historic"]["name"](' . $box . ');'
            . 'nwr["amenity"~"^(place_of_worship|fountain)$"]["name"](' . $box . ');'
            . 'nwr["leisure"="park"]["name"](' . $box . ');'
            . 'nwr["place"="square"]["name"](' . $box . ');'
            . 'nwr["man_made"="lighthouse"]["name"](' . $box . ');'
            . ');out center tags;';
        $res = self::http($url, 'data=' . rawurlencode($query));
        if ($res['status'] !== 200) {
            throw new \RuntimeException('Overpass answered ' . $res['status']);
        }
        $lat0 = (float) $city['center_lat'];
        $lng0 = (float) $city['center_lng'];
        $found = [];
        foreach ((array) (json_decode($res['body'], true)['elements'] ?? []) as $e) {
            $tags = (array) ($e['tags'] ?? []);
            $lat = $e['lat'] ?? $e['center']['lat'] ?? null;
            $lng = $e['lon'] ?? $e['center']['lon'] ?? null;
            $kind = self::kindOf($tags);
            $name = trim((string) ($tags['name'] ?? ''));
            if ($lat === null || $lng === null || $kind === null || $name === '' || !isset($e['type'], $e['id'])) {
                continue;
            }
            $area = H3::latLngToCell((float) $lat, (float) $lng, ExploreService::AREA_RES);
            if (!isset($areas[$area])) {
                continue;
            }
            $articles = self::articles($tags);
            $found[] = [
                'type' => substr((string) $e['type'], 0, 1), 'id' => (int) $e['id'], 'kind' => $kind,
                'name' => mb_substr($name, 0, 120),
                'el' => isset($tags['name:el']) ? mb_substr((string) $tags['name:el'], 0, 120) : null,
                'en' => isset($tags['name:en']) ? mb_substr((string) $tags['name:en'], 0, 120) : null,
                'lat' => (float) $lat, 'lng' => (float) $lng, 'area' => $area,
                'rare' => $articles ? 1 : 0,
                'wikipedia' => $articles ? mb_substr(implode('|', array_map(static fn ($l, $t) => $l . ':' . $t, array_keys($articles), $articles)), 0, 200) : null,
                'rank' => [$articles ? 0 : 1, array_search($kind, self::KINDS, true), Geo::distance($lat0, $lng0, (float) $lat, (float) $lng)],
            ];
        }
        usort($found, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
        $kept = [];
        foreach ($found as $p) {
            $key = mb_strtolower($p['name']);
            foreach ($kept as $k) {
                // The pieces of a city wall share one article: one card, the piece nearest the centre.
                if (($p['wikipedia'] !== null && $k['wikipedia'] === $p['wikipedia'])
                    || (mb_strtolower($k['name']) === $key && Geo::distance($k['lat'], $k['lng'], $p['lat'], $p['lng']) < self::SAME_M)) {
                    continue 2;
                }
            }
            $kept[] = $p;
            if (count($kept) >= self::MAX_PLACES) {
                break;
            }
        }
        Database::transaction(static function () use ($kept, $cityId): void {
            foreach ($kept as $p) {
                Database::execute(
                    'INSERT INTO city_places (city_id, osm_type, osm_id, kind, name, name_el, name_en, lat, lng, area_cell_id, rare, wikipedia, created_at)
                     VALUES (:c, :t, :o, :k, :n, :el, :en, :lat, :lng, :a, :r, :w, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE kind = VALUES(kind), name = VALUES(name), name_el = VALUES(name_el), name_en = VALUES(name_en),
                        lat = VALUES(lat), lng = VALUES(lng), area_cell_id = VALUES(area_cell_id), rare = VALUES(rare), wikipedia = VALUES(wikipedia)',
                    ['c' => $cityId, 't' => $p['type'], 'o' => $p['id'], 'k' => $p['kind'], 'n' => $p['name'], 'el' => $p['el'], 'en' => $p['en'],
                        'lat' => round($p['lat'], 6), 'lng' => round($p['lng'], 6), 'a' => $p['area'], 'r' => $p['rare'], 'w' => $p['wikipedia']]
                );
            }
            Database::execute('UPDATE explore_cities SET places_at = UTC_TIMESTAMP() WHERE city_id = :c', ['c' => $cityId]);
        });
        if ((string) config('maps.wikipedia_summary_url', '') !== '') {
            Queue::push('places.stories', ['city_id' => $cityId]);
        }
        self::unlockPast($cityId);
    }

    /** Queues a city's places once, when its neighbourhoods are named and its places are not there yet. */
    public static function ensure(int $cityId): void
    {
        if ((string) config('maps.overpass_url', '') === '') {
            return;
        }
        $row = Database::fetch('SELECT names_at, places_at FROM explore_cities WHERE city_id = :c', ['c' => $cityId]);
        if (!$row || $row['names_at'] === null || $row['places_at'] !== null) {
            return;
        }
        $payload = json_encode(['city_id' => $cityId]);
        if (Database::fetchValue(
            "SELECT 1 FROM jobs WHERE job = 'places.fetch' AND payload_json = :p AND failed_at IS NULL LIMIT 1",
            ['p' => $payload]
        ) === null) {
            Queue::push('places.fetch', ['city_id' => $cityId]);
        }
    }

    /** Job: the Wikipedia summaries of a city's rare places, in Greek and English where there is an article. */
    public static function fetchStories(int $cityId): void
    {
        $template = (string) config('maps.wikipedia_summary_url', '');
        if ($template === '') {
            return;
        }
        foreach (Database::fetchAll(
            'SELECT id, wikipedia FROM city_places WHERE city_id = :c AND wikipedia IS NOT NULL AND story_el IS NULL AND story_en IS NULL',
            ['c' => $cityId]
        ) as $p) {
            foreach (explode('|', (string) $p['wikipedia']) as $link) {
                [$lang, $title] = array_pad(explode(':', $link, 2), 2, '');
                if (!in_array($lang, ['el', 'en'], true) || $title === '') {
                    continue;
                }
                $url = strtr($template, ['{lang}' => $lang, '{title}' => rawurlencode(str_replace(' ', '_', $title))]);
                try {
                    $res = self::http($url, null);
                } catch (\Throwable $e) {
                    Logger::warning('Wikipedia summary failed', ['place' => (int) $p['id'], 'error' => $e->getMessage()]);
                    continue;
                }
                $data = $res['status'] === 200 ? json_decode($res['body'], true) : null;
                $text = is_array($data) && ($data['type'] ?? '') !== 'disambiguation' ? trim((string) ($data['extract'] ?? '')) : '';
                if ($text === '') {
                    continue;
                }
                $source = (string) ($data['content_urls']['mobile']['page'] ?? $data['content_urls']['desktop']['page'] ?? '');
                Database::execute(
                    $lang === 'en'
                        ? 'UPDATE city_places SET story_en = :s, source_en = :u WHERE id = :id'
                        : 'UPDATE city_places SET story_el = :s, source_el = :u WHERE id = :id',
                    ['s' => self::trimStory($text), 'u' => str_starts_with($source, 'https://') ? mb_substr($source, 0, 300) : null, 'id' => $p['id']]
                );
            }
        }
        Database::execute('UPDATE explore_cities SET stories_at = UTC_TIMESTAMP() WHERE city_id = :c', ['c' => $cityId]);
    }

    /** A story cut at a sentence's end within STORY_CHARS. */
    public static function trimStory(string $text): string
    {
        $text = preg_replace('/\s+/u', ' ', $text);
        if (mb_strlen($text) <= self::STORY_CHARS) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::STORY_CHARS);
        $end = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '; '));
        return $end > self::STORY_CHARS / 3 ? mb_substr($cut, 0, $end + 1) : rtrim($cut) . '…';
    }

    /** @return array{status:int, body:string} GET when $body is null, else a form POST. */
    private static function http(string $url, ?string $body): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($url, $body);
        }
        if ($body !== null) {
            return ExploreService::post($url, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: CITYROVA/1.0 (+https://cityrova.gr)'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new \RuntimeException($error ?: 'no response');
        }
        return ['status' => $status, 'body' => (string) $response];
    }

    // ------------------------------------------------------------------ unlocking

    /**
     * The places within reach of a set of cells, not yet in the person's album.
     * @param int[] $cells
     * @return array<int, array> place rows
     */
    private static function reached(int $userId, array $cells, ?int $cityId = null): array
    {
        if (!$cells) {
            return [];
        }
        $centres = array_map(static fn (int $c): array => H3::cellToLatLng($c), $cells);
        $lats = array_column($centres, 0);
        $lngs = array_column($centres, 1);
        $padLat = self::UNLOCK_M / 111320;
        $padLng = self::UNLOCK_M / (111320 * max(0.2, cos(deg2rad($lats[0]))));
        $params = ['u' => $userId, 'a' => min($lats) - $padLat, 'b' => max($lats) + $padLat, 'c' => min($lngs) - $padLng, 'd' => max($lngs) + $padLng];
        $sql = 'SELECT p.* FROM city_places p
                WHERE p.lat BETWEEN :a AND :b AND p.lng BETWEEN :c AND :d
                  AND NOT EXISTS (SELECT 1 FROM user_place_cards k WHERE k.user_id = :u AND k.place_id = p.id)';
        if ($cityId !== null) {
            $sql .= ' AND p.city_id = :city';
            $params['city'] = $cityId;
        }
        $out = [];
        foreach (Database::fetchAll($sql, $params) as $p) {
            foreach ($centres as [$lat, $lng]) {
                if (abs($lat - (float) $p['lat']) <= $padLat && Geo::distance($lat, $lng, (float) $p['lat'], (float) $p['lng']) <= self::UNLOCK_M) {
                    $out[(int) $p['id']] = $p;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * A walk was processed: the places it passed join the album, each pays points, and one notice says so.
     * Also makes sure the walk's city has its places. Returns the new places' ids.
     */
    public static function walkProcessed(int $sessionId): array
    {
        $s = Database::fetch('SELECT id, user_id, city_id, finished_at FROM walking_sessions WHERE id = :s', ['s' => $sessionId]);
        if (!$s) {
            return [];
        }
        if ($s['city_id'] !== null) {
            self::ensure((int) $s['city_id']);
        }
        $userId = (int) $s['user_id'];
        $cells = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT h3_cell_id FROM user_heatmap_visits WHERE session_id = :s', ['s' => $sessionId]
        ), 'h3_cell_id'));
        $places = self::reached($userId, $cells);
        $new = [];
        foreach ($places as $id => $p) {
            if (Database::execute(
                'INSERT IGNORE INTO user_place_cards (user_id, place_id, session_id, unlocked_at) VALUES (:u, :p, :s, COALESCE(:f, UTC_TIMESTAMP()))',
                ['u' => $userId, 'p' => $id, 's' => $sessionId, 'f' => $s['finished_at']]
            ) > 0) {
                $new[] = $id;
                PointsService::award($userId, (int) $p['rare'] ? 'place_card_rare' : 'place_card', 'place', $id, 'place:' . $id);
            }
        }
        if ($new) {
            self::notify($userId, array_map(static fn (int $id): array => $places[$id], $new));
            AchievementService::check($userId);
        }
        return $new;
    }

    /** A city's places just arrived: everyone's earlier walks there fill their albums, quietly and without points. */
    public static function unlockPast(int $cityId): void
    {
        $areas = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT area_cell_id FROM city_places WHERE city_id = :c', ['c' => $cityId]
        ), 'area_cell_id'));
        if (!$areas) {
            return;
        }
        [$in, $params] = Database::in($areas, 'a');
        $touched = [];
        foreach (Database::fetchAll("SELECT DISTINCT user_id FROM user_heatmap_visits WHERE area_cell_id IN ($in)", $params) as $row) {
            $userId = (int) $row['user_id'];
            $cells = array_map('intval', array_column(Database::fetchAll(
                "SELECT DISTINCT h3_cell_id FROM user_heatmap_visits WHERE user_id = :u AND area_cell_id IN ($in)",
                ['u' => $userId] + $params
            ), 'h3_cell_id'));
            foreach (array_chunk($cells, 400) as $chunk) {
                foreach (array_keys(self::reached($userId, $chunk, $cityId)) as $id) {
                    Database::execute(
                        'INSERT IGNORE INTO user_place_cards (user_id, place_id, session_id, unlocked_at) VALUES (:u, :p, NULL, UTC_TIMESTAMP())',
                        ['u' => $userId, 'p' => $id]
                    );
                    $touched[$userId] = $userId;
                }
            }
        }
        AchievementService::checkMany(array_values($touched));
    }

    /** One notice for a walk's new cards, naming the first one (rare first) in the recipient's language. */
    private static function notify(int $userId, array $places): void
    {
        usort($places, static fn (array $a, array $b): int => (int) $b['rare'] <=> (int) $a['rare']);
        $locale = (string) (Database::fetchValue('SELECT locale FROM users WHERE id = :u', ['u' => $userId]) ?: 'el');
        NotificationService::notify($userId, 'place_cards', null, [
            'place' => (int) $places[0]['id'],
            'name' => Lang::using($locale, static fn (): string => self::name($places[0])),
            'count' => count($places),
            'rare' => count(array_filter($places, static fn (array $p): bool => (bool) (int) $p['rare'])),
        ]);
    }

    // ------------------------------------------------------------------ the album (owner only)

    /** A place's name in the request's language. */
    public static function name(array $p): string
    {
        $local = Lang::locale() === 'en' ? $p['name_en'] : $p['name_el'];
        return is_string($local) && $local !== '' ? $local : (string) $p['name'];
    }

    /** A card as the album lists it: a locked card keeps its name to itself. */
    private static function toCard(array $p, array $areaNames): array
    {
        $open = $p['unlocked_at'] !== null;
        return [
            'id' => (int) $p['id'],
            'kind' => $p['kind'],
            'rare' => (bool) (int) $p['rare'],
            'unlocked' => $open,
            'unlocked_at' => $open ? iso8601($p['unlocked_at']) : null,
            'name' => $open ? self::name($p) : null,
            'area' => H3::toString((int) $p['area_cell_id']),
            'area_name' => $areaNames[(int) $p['area_cell_id']] ?? null,
            'lat' => round((float) $p['lat'], 5),
            'lng' => round((float) $p['lng'], 5),
        ];
    }

    private static function areaNames(array $city): array
    {
        $names = [];
        foreach (ExploreService::districts($city) as $d) {
            $names[(int) $d['area_cell_id']] = ExploreService::name($d);
        }
        return $names;
    }

    private static function rows(int $userId, int $cityId): array
    {
        return Database::fetchAll(
            'SELECT p.*, k.unlocked_at FROM city_places p
             LEFT JOIN user_place_cards k ON k.place_id = p.id AND k.user_id = :u
             WHERE p.city_id = :c ORDER BY (k.unlocked_at IS NULL), k.unlocked_at DESC, p.rare DESC, p.id',
            ['u' => $userId, 'c' => $cityId]
        );
    }

    /** GET /places?city=: the person's album for a city, with its neighbourhoods' progress. */
    public static function album(int $userId, ?string $slug): array
    {
        $city = ExploreService::cityFor($userId, $slug);
        if (!$city) {
            return ['city' => null];
        }
        self::ensure((int) $city['id']);
        $names = self::areaNames($city);
        $rows = self::rows($userId, (int) $city['id']);
        $areas = [];
        foreach ($rows as $p) {
            $a = (int) $p['area_cell_id'];
            $areas[$a] ??= ['id' => H3::toString($a), 'name' => $names[$a] ?? null, 'total' => 0, 'unlocked' => 0];
            $areas[$a]['total']++;
            $areas[$a]['unlocked'] += $p['unlocked_at'] !== null ? 1 : 0;
        }
        $state = Database::fetch('SELECT names_at, places_at FROM explore_cities WHERE city_id = :c', ['c' => $city['id']]);
        $rare = array_filter($rows, static fn (array $p): bool => (bool) (int) $p['rare']);
        return [
            'city' => CityService::toApi($city) + ['center' => ['lat' => (float) $city['center_lat'], 'lng' => (float) $city['center_lng']]],
            // Places not fetched yet (a new city): the app says they are on their way.
            'ready' => $state !== null && $state['places_at'] !== null,
            'total' => count($rows),
            'unlocked' => count(array_filter($rows, static fn (array $p): bool => $p['unlocked_at'] !== null)),
            'rare' => ['total' => count($rare), 'unlocked' => count(array_filter($rare, static fn (array $p): bool => $p['unlocked_at'] !== null))],
            'unlock_m' => self::UNLOCK_M,
            'areas' => array_values($areas),
            'cards' => array_map(static fn (array $p): array => self::toCard($p, $names), $rows),
        ];
    }

    /** For the fog map: every card of a city, locked ones without a name. */
    public static function pins(int $userId, array $city): array
    {
        $names = self::areaNames($city);
        return array_map(static fn (array $p): array => self::toCard($p, $names), self::rows($userId, (int) $city['id']));
    }

    /** GET /places/{id}: one card. Unlocked: its name, story and where the story comes from. */
    public static function card(int $userId, int $placeId): array
    {
        $p = Database::fetch(
            'SELECT p.*, k.unlocked_at, k.session_id FROM city_places p
             LEFT JOIN user_place_cards k ON k.place_id = p.id AND k.user_id = :u WHERE p.id = :id',
            ['u' => $userId, 'id' => $placeId]
        );
        $city = $p ? CityService::find((int) $p['city_id']) : null;
        if (!$p || !$city) {
            throw HttpException::notFound();
        }
        $card = self::toCard($p, self::areaNames($city)) + ['city' => $city['slug']];
        if ($p['unlocked_at'] === null) {
            return $card;
        }
        $lang = Lang::locale() === 'en' ? 'en' : 'el';
        $other = $lang === 'en' ? 'el' : 'en';
        $use = $p['story_' . $lang] !== null ? $lang : ($p['story_' . $other] !== null ? $other : null);
        $session = $p['session_id'] !== null && Database::fetchValue(
            "SELECT 1 FROM walking_sessions WHERE id = :s AND user_id = :u AND status = 'completed'", ['s' => $p['session_id'], 'u' => $userId]
        ) !== null ? (int) $p['session_id'] : null;
        return $card + [
            'story' => $use ? $p['story_' . $use] : null,
            'story_lang' => $use,
            'source' => $use ? $p['source_' . $use] : null,
            'walk_id' => $session,
        ];
    }

    // ------------------------------------------------------------------ places in posts

    /** A place the person may put on a post: one whose card they unlocked by walking there, outside their privacy zones. */
    public static function attachable(int $userId, int $placeId): int
    {
        $p = Database::fetch(
            'SELECT p.id, p.lat, p.lng FROM city_places p JOIN user_place_cards k ON k.place_id = p.id AND k.user_id = :u WHERE p.id = :id',
            ['u' => $userId, 'id' => $placeId]
        );
        if (!$p) {
            throw new \Cityrova\Core\Http\ValidationException(['place_id' => __('posts.place_locked')]);
        }
        foreach (\Cityrova\Modules\Walk\PrivacyZoneService::activeCircles($userId) as $zone) {
            if (\Cityrova\Modules\Walk\Geo::distance((float) $p['lat'], (float) $p['lng'], $zone['lat'], $zone['lng']) <= $zone['radius']) {
                throw new \Cityrova\Core\Http\ValidationException(['place_id' => __('posts.place_private')]);
            }
        }
        return (int) $p['id'];
    }

    /**
     * What a post says about its place. The name shows to everyone who sees the post, also to someone whose own card is
     * still locked: the author chose to say it.
     * @param list<int> $ids
     * @return array<int,array{id:int,name:string,kind:string}>
     */
    public static function labels(array $ids): array
    {
        $ids = array_values(array_filter($ids));
        if (!$ids) {
            return [];
        }
        [$in, $params] = Database::in($ids, 'pn');
        $out = [];
        foreach (Database::fetchAll("SELECT id, kind, name, name_el, name_en FROM city_places WHERE id IN ({$in})", $params) as $p) {
            $out[(int) $p['id']] = ['id' => (int) $p['id'], 'name' => self::name($p), 'kind' => $p['kind']];
        }
        return $out;
    }

    // ------------------------------------------------------------------ achievements, export, deletion

    /** For achievements: cards, rare cards, and neighbourhoods whose cards (SET_MIN or more) are all unlocked. */
    public static function stats(int $userId): array
    {
        $row = Database::fetch(
            'SELECT COUNT(*) AS n, COALESCE(SUM(p.rare), 0) AS r FROM user_place_cards k JOIN city_places p ON p.id = k.place_id WHERE k.user_id = :u',
            ['u' => $userId]
        );
        $sets = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM (
                SELECT p.area_cell_id FROM city_places p
                LEFT JOIN user_place_cards k ON k.place_id = p.id AND k.user_id = :u
                WHERE p.area_cell_id IN (SELECT p2.area_cell_id FROM user_place_cards k2 JOIN city_places p2 ON p2.id = k2.place_id WHERE k2.user_id = :u2)
                GROUP BY p.area_cell_id
                HAVING COUNT(*) >= :min AND COUNT(*) = COUNT(k.place_id)
             ) s',
            ['u' => $userId, 'u2' => $userId, 'min' => self::SET_MIN]
        );
        return ['place_cards' => (int) $row['n'], 'place_cards_rare' => (int) $row['r'], 'place_sets' => $sets];
    }

    public static function export(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'place' => $r['name'],
            'kind' => $r['kind'],
            'unlocked_at' => iso8601($r['unlocked_at']),
        ], Database::fetchAll(
            'SELECT p.name, p.kind, k.unlocked_at FROM user_place_cards k JOIN city_places p ON p.id = k.place_id WHERE k.user_id = :u ORDER BY k.unlocked_at',
            ['u' => $userId]
        ));
    }

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM user_place_cards WHERE user_id = :u', ['u' => $userId]);
    }
}
