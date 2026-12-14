<?php

declare(strict_types=1);

/*
 * Phase 6 over HTTP against the running site: an admin uploads a curated GPX route through the
 * panel (multipart, CSRF), it appears on the public City Explorer (Leaflet, inert JSON, CSP with
 * the tile host), in the sitemap and on its /r/ page; the map API (public tile config, personal
 * and city heatmaps behind auth, curated list, discovery) and its validation; the admin deletes it.
 */

use Cityrova\Core\Database;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$password = 'Map-the-city-' . bin2hex(random_bytes(3));
$walker = make_user('exapi', 'public', $password);
$login = http('POST', "$base/api/v1/auth/login", ['email' => user_email($walker), 'password' => $password]);
check_same(200, $login['status'], 'login');
$auth = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
$x = ['jar' => tempnam(sys_get_temp_dir(), 'crx'), 'id' => null, 'slug' => null];
$title = 'Γύρος λιμανιού e2e ' . bin2hex(random_bytes(2));

/** POSTs multipart form data (with files given as CURLFile) and returns status + Location. */
function ex_multipart(string $url, array $fields, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30,
    ]);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    preg_match('/^location:\s*(\S+)/mi', $raw, $m);
    return ['status' => $status, 'location' => $m[1] ?? '', 'body' => $raw];
}

function ex_csrf(string $html): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}

T::test('admin: curated pages need a signed-in curator; a GPX upload creates a published route', function () use ($base, $title, &$x) {
    foreach (['/admin/curated', '/admin/curated/new', '/admin/heatmaps'] as $path) {
        $r = http('GET', $base . $path, null, ['Accept' => 'text/html']);
        check_same(302, $r['status'], $path);
    }
    $adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
    if ($adminEmail === '') {
        echo "      (admin part skipped: DEV_ADMIN_EMAIL not set)\n";
        return;
    }
    $form = http('GET', "$base/admin/login", null, [], null, $x['jar']);
    $ok = http('POST', "$base/admin/login", null, [], ['email' => $adminEmail, 'password' => (string) env('DEV_ADMIN_PASSWORD', ''), '_csrf' => ex_csrf($form['body'])], $x['jar']);
    check_same(303, $ok['status'], 'admin login');
    check_same(200, http('GET', "$base/admin/heatmaps", null, [], null, $x['jar'])['status']);
    $new = http('GET', "$base/admin/curated/new", null, [], null, $x['jar']);
    check_same(200, $new['status']);
    check(str_contains($new['body'], 'name="gpx"'), 'GPX field');

    $pts = '';
    foreach (range(0, 1500, 50) as $m) {
        $pts .= sprintf('<trkpt lat="%.6f" lon="%.6f"/>', 35.3431 + 0.0005 * sin($m / 250), 25.1375 + $m / (111195.08 * cos(deg2rad(35.3431))));
    }
    $gpxFile = tempnam(sys_get_temp_dir(), 'gpx');
    file_put_contents($gpxFile, '<?xml version="1.0"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg>' . $pts . '</trkseg></trk></gpx>');
    $cityId = (int) Database::fetchValue("SELECT id FROM cities WHERE slug = 'heraklion'");
    $fields = ['_csrf' => ex_csrf($new['body']), 'title' => $title, 'description' => 'Από την Κουλέ ως τον Μόλο.', 'city_id' => (string) $cityId, 'difficulty' => 'easy', 'estimated_minutes' => '', 'sort_order' => '0', 'status' => 'published'];

    $missing = ex_multipart("$base/admin/curated", $fields, $x['jar']);
    check_same(422, $missing['status'], 'the GPX file is required');
    check_same(403, ex_multipart("$base/admin/curated", ['_csrf' => 'nope'] + $fields + ['gpx' => new CURLFile($gpxFile, 'application/gpx+xml', 'route.gpx')], $x['jar'])['status'], 'CSRF');
    $bad = tempnam(sys_get_temp_dir(), 'gpx');
    file_put_contents($bad, '<?xml version="1.0"?><!DOCTYPE gpx [<!ENTITY x SYSTEM "file:///etc/passwd">]><gpx><trk><trkseg><trkpt lat="35" lon="25"/></trkseg></trk></gpx>');
    check_same(422, ex_multipart("$base/admin/curated", $fields + ['gpx' => new CURLFile($bad, 'application/gpx+xml', 'evil.gpx')], $x['jar'])['status'], 'entities are refused');
    @unlink($bad);

    $r = ex_multipart("$base/admin/curated", $fields + ['gpx' => new CURLFile($gpxFile, 'application/gpx+xml', 'route.gpx')], $x['jar']);
    @unlink($gpxFile);
    check_same(303, $r['status'], 'created: ' . substr($r['body'], 0, 300));
    check((bool) preg_match('#/admin/curated/(\d+)$#', $r['location'], $m), 'redirects to the edit page');
    $x['id'] = (int) $m[1];
    $x['slug'] = (string) Database::fetchValue('SELECT slug FROM walking_routes WHERE id = :id', ['id' => $x['id']]);
    $edit = http('GET', "$base/admin/curated/{$x['id']}", null, [], null, $x['jar']);
    check(str_contains($edit['body'], e($title)), 'edit page shows it');
    check(str_contains(http('GET', "$base/admin/curated", null, [], null, $x['jar'])['body'], e($title)), 'listed');
});

T::test('public City Explorer, sitemap and the curated /r/ page', function () use ($base, $title, &$x) {
    $index = http('GET', "$base/explore", null, ['Accept' => 'text/html']);
    check_same(200, $index['status']);
    check(str_contains($index['body'], '/explore/heraklion'), 'Heraklion listed');

    $page = http('GET', "$base/explore/heraklion", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'vendor/leaflet/leaflet.js') && str_contains($page['body'], 'js/explore.js'), 'map scripts');
    check(str_contains($page['body'], 'id="explore-data"'), 'inert map JSON');
    $csp = $page['headers']['content-security-policy'] ?? '';
    check(str_contains($csp, "img-src 'self' data: https://tile.openstreetmap.org"), 'CSP allows the raster tile host as images');
    check(str_contains($csp, "connect-src 'self' https://tiles.openfreemap.org"), 'CSP lets the vector map fetch from its style host');
    check_same(404, http('GET', "$base/explore/atlantis", null, ['Accept' => 'text/html'])['status']);
    preg_match('#<script type="application/json" id="explore-data">(.*?)</script>#s', $page['body'], $m);
    $data = json_decode(html_entity_decode($m[1] ?? 'null'), true) ?? json_decode($m[1] ?? 'null', true);
    check(is_array($data) && isset($data['tiles']['tile_url'], $data['tiles']['style_url'], $data['cells'], $data['routes']), 'map JSON parses');
    check_same('el', $data['lang'], 'labels follow the page language');
    foreach ($data['cells'] as $c) {
        check_same(['l', 'b'], array_keys($c), 'levels and shapes only');
    }
    if ($x['id'] === null) {
        return;
    }
    check(str_contains($page['body'], e($title)), 'curated card');
    $route = array_values(array_filter($data['routes'], static fn ($r) => $r['title'] === $title))[0] ?? null;
    check($route !== null && count($route['lines'][0]) > 10, 'route line on the map');
    check(str_ends_with($route['url'], '/r/' . $x['slug']), 'links to its page');

    $sitemap = http('GET', "$base/sitemap.xml");
    check_same(200, $sitemap['status']);
    check(str_starts_with($sitemap['headers']['content-type'] ?? '', 'application/xml'), 'XML');
    check(str_contains($sitemap['body'], '/explore/heraklion</loc>') && str_contains($sitemap['body'], '/r/' . $x['slug'] . '</loc>'), 'city and route listed');
    check((bool) preg_match('#/r/' . preg_quote($x['slug'], '#') . '</loc><lastmod>\d{4}-\d{2}-\d{2}</lastmod>#', $sitemap['body']), 'route has its lastmod');
    check((bool) preg_match('#/explore/heraklion</loc><lastmod>\d{4}-\d{2}-\d{2}</lastmod>#', $sitemap['body']), 'city has its lastmod');
    // For AI agents: the home page's JSON-LD and Link header, llms.txt and the /contact link
    $home = http('GET', "$base/");
    check(str_contains($home['headers']['link'] ?? '', '/llms.txt>; rel="describedby"'), 'Link header to llms.txt');
    check((bool) preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $home['body'], $ld), 'JSON-LD on the home page');
    $types = array_column(json_decode($ld[1], true)['@graph'] ?? [], '@type');
    check($types === ['Organization', 'WebSite', 'MobileApplication'], 'Organization, WebSite and MobileApplication');
    check(str_contains($home['body'], '/contact"'), 'contact linked from the home page');
    $llms = http('GET', "$base/llms.txt");
    check_same(200, $llms['status']);
    check(str_starts_with($llms['body'], "# CITYROVA\n") && str_contains($llms['body'], '/explore)'), 'llms.txt');

    $r = http('GET', "$base/r/{$x['slug']}", null, ['Accept' => 'text/html']);
    check_same(200, $r['status']);
    check(str_contains($r['body'], e($title)) && str_contains($r['body'], 'Από την Κουλέ ως τον Μόλο.'), 'title and description');
});

T::test('Europe: countries, a country\'s cities, one city, country pages and the new site pages', function () use ($base) {
    $countries = http('GET', "$base/api/v1/countries");
    check_same(200, $countries['status']);
    $codes = array_column($countries['json']['data'], 'code');
    check(count($codes) >= 30 && in_array('GR', $codes, true) && in_array('GB', $codes, true) && in_array('CH', $codes, true), 'EU, UK and CH');
    check_same(['code', 'name', 'name_en', 'cities'], array_keys($countries['json']['data'][0]));

    $de = http('GET', "$base/api/v1/cities?country=de");
    check_same(200, $de['status']);
    check(count($de['json']['data']) > 50 && $de['json']['data'][0]['name_en'] === 'Berlin', 'German cities, largest first');
    check_same(['DE'], array_values(array_unique(array_column($de['json']['data'], 'country_code'))));
    check_same(422, http('GET', "$base/api/v1/cities?country=deu")['status']);

    $one = http('GET', "$base/api/v1/cities/{$de['json']['data'][0]['id']}");
    check_same([200, 'DE', 'Europe/Berlin'], [$one['status'], $one['json']['data']['country_code'], $one['json']['data']['timezone']]);
    check_same(404, http('GET', "$base/api/v1/cities/999999999")['status']);

    $page = http('GET', "$base/explore/country/pt?lang=en", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'Lisbon'), 'Portuguese cities listed');
    check_same(404, http('GET', "$base/explore/country/zz", null, ['Accept' => 'text/html'])['status']);

    foreach (['/how-it-works', '/organisers', '/help', '/about', '/safety', '/explore', '/privacy', '/terms'] as $path) {
        $el = http('GET', "$base$path?lang=el", null, ['Accept' => 'text/html']);
        $en = http('GET', "$base$path?lang=en", null, ['Accept' => 'text/html']);
        check_same([200, 200], [$el['status'], $en['status']], $path);
        check(str_contains($en['body'], 'aria-current="page"'), "$path marked in the menu");
        $text = str_replace('Ελληνικά', '', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $en['body'])));
        check(!preg_match('/\p{Greek}{3,}/u', $text), "$path has no Greek text in English");
    }
});

T::test('map API: public tile config, heatmaps and curated routes behind auth, validation', function () use ($base, $auth, $title, &$x) {
    $cfg = http('GET', "$base/api/v1/map/config");
    check_same(200, $cfg['status']);
    check_same(['tile_url', 'attribution', 'attribution_url', 'max_zoom', 'style_url', 'style_attribution'], array_keys($cfg['json']['data']));
    check_same('OpenFreeMap', $cfg['json']['data']['style_attribution'][0]['text'] ?? null, 'vector map credits');
    foreach (['/heatmap/personal', '/heatmap/city?city=heraklion', '/routes/curated?city=heraklion', '/routes/discover?bbox=35.3,25.1,35.4,25.2'] as $path) {
        check_same(401, http('GET', "$base/api/v1$path")['status'], $path);
    }

    $mine = http('GET', "$base/api/v1/heatmap/personal?period=month", null, $auth);
    check_same([200, [], 0], [$mine['status'], $mine['json']['data']['cells'], $mine['json']['data']['stats']['walks']]);
    check_same(422, http('GET', "$base/api/v1/heatmap/personal?period=decade", null, $auth)['status']);

    $city = http('GET', "$base/api/v1/heatmap/city?city=heraklion&period=all", null, $auth);
    check_same(200, $city['status']);
    check_same([5, 24, 9], [$city['json']['data']['k_anonymity'], $city['json']['data']['delay_hours'], $city['json']['data']['resolution']]);
    check(!preg_match('/_count"|"user|session/', $city['body']), 'no counts, no people');
    foreach ($city['json']['data']['cells'] as $c) {
        check_same(['id', 'level', 'boundary'], array_keys($c));
    }
    check_same(404, http('GET', "$base/api/v1/heatmap/city?city=atlantis", null, $auth)['status']);
    check_same(422, http('GET', "$base/api/v1/heatmap/city?city=heraklion&period=month&month=2026-13", null, $auth)['status']);
    check_same(422, http('GET', "$base/api/v1/routes/discover?bbox=35,24,37,26", null, $auth)['status']);

    if ($x['id'] === null) {
        return;
    }
    $list = http('GET', "$base/api/v1/routes/curated?city=heraklion", null, $auth);
    check_same(200, $list['status']);
    $item = array_values(array_filter($list['json']['data'], static fn ($r) => $r['id'] === $x['id']))[0] ?? null;
    check($item !== null, 'listed in the app');
    check_same([$title, 'team', null, 'easy'], [$item['title'], $item['source'], $item['author'], $item['difficulty']]);
    check(abs($item['distance_meters'] - 1500) < 80, 'distance: ' . $item['distance_meters']);
    $one = http('GET', "$base/api/v1/routes/curated/{$x['id']}", null, $auth);
    check_same([200, []], [$one['status'], $one['json']['data']['photos']]);
    check_same(404, http('GET', "$base/api/v1/routes/curated/999999999", null, $auth)['status']);
    $near = http('GET', "$base/api/v1/routes/discover?bbox=35.33,25.12,35.35,25.17", null, $auth);
    check(in_array($x['id'], array_column($near['json']['data']['curated'], 'id'), true), 'discovered in view');
});

T::test('admin: deleting the team route takes it off every page', function () use ($base, $auth, &$x) {
    if ($x['id'] === null) {
        return;
    }
    $edit = http('GET', "$base/admin/curated/{$x['id']}", null, [], null, $x['jar']);
    $del = http('POST', "$base/admin/curated/{$x['id']}/delete", null, [], ['_csrf' => ex_csrf($edit['body'])], $x['jar']);
    check_same(303, $del['status']);
    check_same(false, (bool) Database::fetchValue('SELECT 1 FROM walking_routes WHERE id = :id', ['id' => $x['id']]));
    check_same(404, http('GET', "$base/r/{$x['slug']}", null, ['Accept' => 'text/html'])['status']);
    check_same(404, http('GET', "$base/api/v1/routes/curated/{$x['id']}", null, $auth)['status']);
    check((bool) Database::fetchValue("SELECT 1 FROM audit_logs WHERE action = 'curated.remove' AND target_id = :id", ['id' => $x['id']]), 'audited');
    $x['id'] = null;
});

if ($x['id'] !== null) {
    Database::execute('DELETE FROM walking_routes WHERE id = :id', ['id' => $x['id']]);
}
@unlink($x['jar']);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
