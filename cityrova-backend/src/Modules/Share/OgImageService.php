<?php

declare(strict_types=1);

namespace Cityrova\Modules\Share;

use Cityrova\Core\Database;
use Cityrova\Core\Lang;
use Cityrova\Core\Queue;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\RouteService;
use Cityrova\Support\Dates;

/**
 * CR-012: generated 1200×630 Open Graph images for shared links (WhatsApp, Viber, Messenger…),
 * replacing the expiring signed avatar URLs. Drawn by the worker (`og.render`) with GD, never in
 * a page request; a page only works out the image's version and queues it when it is missing.
 *
 * What an image may show is exactly what the public page shows: the shareable line of a route
 * (never the private one), a walk's meeting point name (never coordinates), the published city
 * cells (levels only), a public profile's or club's avatar. The "spec" below is that public data;
 * its hash names the file, so a change (new title, new avatar) gives a new URL.
 */
final class OgImageService
{
    public const TYPES = ['route', 'walk', 'club', 'user', 'city', 'plan'];
    public const WIDTH = 1200;
    public const HEIGHT = 630;
    private const VERSION = 3; // bump to redraw every image after a design change
    private const S = 2;       // drawn at 2× and scaled down: GD has no anti-aliasing for thick lines

    private const CHALK = [0xEE, 0xF2, 0xEF];
    private const LAND = [0xDC, 0xE5, 0xE0];
    private const INK = [0x14, 0x32, 0x4A];
    private const INK_SOFT = [0x46, 0x60, 0x6F];
    private const ROUTE = [0xC2, 0x30, 0x6F];
    private const LEMON = [0xF2, 0xC2, 0x30];
    private const ROUTE_BRIGHT = [0xE0, 0x45, 0x7E];
    private const SEA = [0x1C, 0x7C, 0x8C];
    private const HEAT = [1 => [0xF4, 0xD3, 0xE1], [0xEA, 0xA0, 0xC0], [0xDD, 0x5F, 0x92], [0xC2, 0x30, 0x6F], [0x85, 0x18, 0x4A]];

    // ------------------------------------------------------------------ specs (public data only)

    public static function routeSpec(array $route): array
    {
        $km = self::number($route['distance_meters'] / 1000);
        $minutes = $route['estimated_minutes'] ?? ($route['curated']['estimated_minutes'] ?? null)
            ?? (isset($route['duration_seconds']) ? (int) round($route['duration_seconds'] / 60) : null);
        $facts = array_filter([$km . ' km', $minutes ? __('og.minutes', ['n' => $minutes]) : null, (city_name($route['city'] ?? null) ?: null)]);
        $by = isset($route['author']['display_name']) ? __('og.by', ['name' => $route['author']['display_name']]) : null;
        return [
            'type' => 'route', 'id' => (int) $route['id'], 'locale' => Lang::locale(),
            'title' => (string) ($route['title'] ?: (!empty($route['city']) ? __('og.walk_in', ['city' => city_name($route['city'])]) : __('og.walk'))),
            'lines' => array_values(array_filter([implode(' · ', $facts), $by])),
            'pieces' => array_values($route['polyline_shareable'] ?? $route['polyline'] ?? []),
        ];
    }

    /** A shared drawn route (PlannedRouteService::publicBySlug): the line as drawn, its length and time. */
    public static function planSpec(array $route): array
    {
        $facts = array_filter([
            self::number($route['distance_meters'] / 1000) . ' km',
            __('og.minutes', ['n' => max(1, (int) round($route['estimated_seconds'] / 60))]),
            $route['ascent_meters'] ? '↑ ' . $route['ascent_meters'] . ' m' : null,
        ]);
        return [
            'type' => 'plan', 'id' => (int) $route['id'], 'locale' => Lang::locale(), 'title' => (string) $route['title'],
            'lines' => array_values(array_filter([implode(' · ', $facts), isset($route['author']['display_name']) ? __('og.by', ['name' => $route['author']['display_name']]) : null])),
            'pieces' => [$route['polyline']],
        ];
    }

    /** From the walk_events row (public walks only; the meeting point is a name, never coordinates). */
    public static function walkSpec(array $e): array
    {
        $iso = iso8601($e['starts_at']);
        $c = $e['city_id'] !== null ? CityService::find((int) $e['city_id']) : null;
        $zone = $c['timezone'] ?? null; // the walk's own city time
        $local = Dates::local($iso, $zone);
        $city = $c ? city_name($c) : null;
        $going = (int) $e['participant_count'];
        return [
            'type' => 'walk', 'id' => (int) $e['id'], 'locale' => Lang::locale(), 'title' => (string) $e['title'],
            'lines' => array_values(array_filter([
                implode(' · ', array_filter([(string) $e['meeting_point_label'], $city])),
                $e['status'] === 'cancelled' ? __('og.cancelled') : ($going > 0 ? __($going === 1 ? 'og.going_one' : 'og.going_many', ['n' => $going]) : null),
            ])),
            'date' => ['dow' => Dates::dayName($iso, $zone), 'day' => $local->format('j'), 'month' => Dates::monthName($iso, $zone), 'time' => $local->format('H:i')],
        ];
    }

    public static function clubSpec(array $club, ?int $avatarMediaId): array
    {
        $members = (int) $club['member_count'];
        return [
            'type' => 'club', 'id' => (int) $club['id'], 'locale' => Lang::locale(), 'title' => (string) $club['name'],
            'lines' => array_values(array_filter(['Walking Club' . (!empty($club['city']) ? ' · ' . city_name($club['city']) : ''), __($members === 1 ? 'og.member_one' : 'og.members', ['n' => $members])])),
            'avatar' => self::mediaKey($avatarMediaId), 'initials' => self::initials((string) $club['name']),
        ];
    }

    public static function userSpec(array $profile, ?int $avatarMediaId): array
    {
        return [
            'type' => 'user', 'id' => (int) $profile['id'], 'locale' => Lang::locale(), 'title' => (string) ($profile['display_name'] ?: '@' . $profile['username']),
            'lines' => array_values(array_filter(['@' . $profile['username'], (city_name($profile['city'] ?? null) ?: null)])),
            'avatar' => self::mediaKey($avatarMediaId), 'initials' => self::initials((string) ($profile['display_name'] ?: $profile['username'])),
        ];
    }

    public static function citySpec(array $city, array $cells, array $routes): array
    {
        $n = count($routes);
        return [
            'type' => 'city', 'id' => (int) $city['id'], 'locale' => Lang::locale(), 'title' => (string) city_name($city),
            'lines' => [$n ? __($n === 1 ? 'og.curated_one' : 'og.curated_many', ['n' => $n]) : __('og.map'), __('og.city_tagline')],
            'cells' => array_map(static fn (array $c): array => [$c['level'], $c['boundary']], array_slice($cells, 0, 800)),
            'routes' => array_merge(...array_map(static fn (array $r): array => $r['polyline'], $routes ?: [['polyline' => []]])),
        ];
    }

    /** Rebuilds the spec from the database, under the public page's rules; null if there is no public page. */
    public static function specFor(string $type, int $id): ?array
    {
        switch ($type) {
            case 'route':
                if ($r = RouteService::publicById($id)) {
                    return self::routeSpec($r);
                }
                try {
                    $c = CuratedRouteService::show(0, $id);
                } catch (\Throwable) {
                    return null;
                }
                return $c['source'] === 'team' ? self::routeSpec($c) : null;
            case 'plan':
                $p = PlannedRouteService::publicById($id);
                return $p ? self::planSpec($p) : null;
            case 'walk':
                $e = Database::fetch("SELECT * FROM walk_events WHERE id = :id AND visibility = 'public' AND status <> 'removed'", ['id' => $id]);
                return $e ? self::walkSpec($e) : null;
            case 'club':
                $row = ClubService::find($id);
                return $row && $row['status'] === 'active' ? self::clubSpec(ClubService::toApi($row, 0), $row['avatar_media_id'] !== null ? (int) $row['avatar_media_id'] : null) : null;
            case 'user':
                $p = Database::fetch(
                    "SELECT u.id, p.username, p.display_name, p.city_id, p.avatar_media_id FROM users u JOIN user_profiles p ON p.user_id = u.id
                     WHERE u.id = :id AND u.status = 'active' AND p.profile_visibility = 'public'",
                    ['id' => $id]
                );
                if (!$p) {
                    return null;
                }
                $city = $p['city_id'] !== null ? CityService::find((int) $p['city_id']) : null;
                return self::userSpec($p + ['city' => $city ? ['name' => city_name($city)] : null], $p['avatar_media_id'] !== null ? (int) $p['avatar_media_id'] : null);
            case 'city':
                $city = CityService::find($id);
                if (!$city || (int) $city['is_active'] !== 1) {
                    return null;
                }
                return self::citySpec($city, HeatmapService::city($city, ['period' => 'all'])['cells'], CuratedRouteService::forCity($id));
        }
        return null;
    }

    // ------------------------------------------------------------------ files and URLs

    public static function hash(array $spec): string
    {
        return substr(sha1(json_encode([self::VERSION, $spec], JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** The og:image URL for a spec; queues the drawing when the file does not exist yet. */
    public static function url(array $spec): string
    {
        $hash = self::hash($spec);
        $locale = Lang::locale();
        if (!is_file(self::file($spec['type'], $spec['id'], $hash, $locale))) {
            self::queue($spec['type'], $spec['id'], $locale);
        }
        $query = ['v' => $hash] + ($locale !== (string) config('app.locale', 'el') ? ['lang' => $locale] : []);
        return absolute_url('/og/' . $spec['type'] . '/' . $spec['id'] . '.png', $query);
    }

    /** One file per thing, language and version: route-12-en-<hash>.png */
    public static function file(string $type, int $id, string $hash, ?string $locale = null): string
    {
        return self::dir() . '/' . $type . '-' . $id . '-' . ($locale ?? Lang::locale()) . '-' . $hash . '.png';
    }

    public static function queue(string $type, int $id, ?string $locale = null): void
    {
        $job = ['type' => $type, 'id' => $id, 'locale' => $locale ?? Lang::locale()];
        $payload = json_encode($job, JSON_UNESCAPED_SLASHES);
        $pending = Database::fetchValue(
            "SELECT 1 FROM jobs WHERE job = 'og.render' AND payload_json = :p AND reserved_at IS NULL AND failed_at IS NULL LIMIT 1",
            ['p' => $payload]
        );
        if (!$pending) {
            Queue::push('og.render', $job, 'default');
        }
    }

    /**
     * Worker: draws the current image in one language (removing that language's older versions);
     * removes every image of the thing when it has no public page any more.
     */
    public static function render(string $type, int $id, ?string $locale = null): ?string
    {
        return Lang::using($locale, static function () use ($type, $id): ?string {
            $locale = Lang::locale();
            $spec = in_array($type, self::TYPES, true) ? self::specFor($type, $id) : null;
            if ($spec === null) {
                self::forget($type, $id);
                return null;
            }
            $old = glob(self::dir() . '/' . $type . '-' . $id . '-' . $locale . '-*.png') ?: [];
            $file = self::file($type, $id, self::hash($spec), $locale);
            if (!is_file($file)) {
                $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
                file_put_contents($tmp, self::draw($spec));
                rename($tmp, $file);
            }
            foreach ($old as $f) {
                if ($f !== $file) {
                    @unlink($f);
                }
            }
            return $file;
        });
    }

    /** 1,5 / 1.5: the decimal mark of the language. */
    private static function number(float $value): string
    {
        return Lang::locale() === 'en' ? number_format($value, 1, '.', ',') : number_format($value, 1, ',', '.');
    }

    /** The site-wide image (home, legal pages, anything without its own); written to public/assets by bin/og-default.php. */
    public static function defaultSpec(): array
    {
        return ['type' => 'site', 'id' => 0, 'title' => __('og.default_title'), 'lines' => [__('og.default_line1'), __('og.default_line2')]];
    }

    /** The site-wide image in the current language (og-default.png is Greek, og-default-en.png English). */
    public static function defaultFile(?string $locale = null): string
    {
        $locale ??= Lang::locale();
        $suffix = $locale === (string) config('app.locale', 'el') ? '' : '-' . $locale;
        return CITYROVA_ROOT . '/public/assets/img/og-default' . $suffix . '.png';
    }

    /** Deletes every version of one thing's image at once (account deletion). */
    public static function forget(string $type, int $id): void
    {
        array_map('unlink', glob(self::dir() . '/' . $type . '-' . $id . '-*.png') ?: []);
    }

    /**
     * Worker housekeeping: removes images whose page is no longer public (deleted accounts, private
     * profiles, removed clubs, unpublished routes) and drawings left half-written. Returns how many went.
     */
    public static function sweep(): int
    {
        $removed = 0;
        $public = [];
        foreach (scandir(self::dir()) ?: [] as $name) {
            $path = self::dir() . '/' . $name;
            if (str_ends_with($name, '.tmp')) {
                if (filemtime($path) < time() - 3600 && @unlink($path)) {
                    $removed++;
                }
                continue;
            }
            if (preg_match('/^(route|walk|club|user|city)-\d+-[0-9a-f]{16}\.png$/', $name)) {
                $removed += (int) @unlink($path); // named before images had a language
                continue;
            }
            if (!preg_match('/^(route|walk|club|user|city)-(\d+)-[a-z]{2}-[0-9a-f]{16}\.png$/', $name, $m)) {
                continue;
            }
            $key = $m[1] . ':' . $m[2];
            $public[$key] ??= self::specFor($m[1], (int) $m[2]) !== null;
            if (!$public[$key] && @unlink($path)) {
                $removed++;
            }
        }
        return $removed;
    }

    private static function dir(): string
    {
        $dir = CITYROVA_ROOT . '/storage/og';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir;
    }

    private static function mediaKey(?int $mediaId): ?string
    {
        if (!$mediaId) {
            return null;
        }
        $m = MediaService::find($mediaId);
        return $m && $m['status'] === 'ready' && $m['deleted_at'] === null ? (string) $m['storage_key'] : null;
    }

    private static function initials(string $name): string
    {
        $words = preg_split('/[\s._-]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['C'];
        $out = '';
        foreach (array_slice($words, 0, 2) as $w) {
            $out .= mb_strtoupper(mb_substr($w, 0, 1));
        }
        return $out;
    }

    // ------------------------------------------------------------------ drawing

    /** PNG bytes of the 1200×630 card. */
    public static function draw(array $spec): string
    {
        $s = self::S;
        $w = self::WIDTH * $s;
        $h = self::HEIGHT * $s;
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, true);
        imagefill($im, 0, 0, self::color($im, self::CHALK));
        $bold = CITYROVA_ROOT . '/resources/fonts/DejaVuSansCondensed-Bold.ttf';
        $regular = CITYROVA_ROOT . '/resources/fonts/DejaVuSansCondensed.ttf';

        // Right panel: the picture of the thing (route line, date, avatar, city cells).
        [$px, $py, $pw, $ph] = [650 * $s, 64 * $s, 486 * $s, 502 * $s];
        self::roundRect($im, $px, $py, $pw, $ph, 32 * $s, self::color($im, self::LAND));
        if ((in_array($spec['type'], ['route', 'plan'], true) && $spec['pieces']) || ($spec['type'] === 'city' && ($spec['cells'] || $spec['routes']))) {
            self::drawGrid($im, [$px, $py, $pw, $ph]);
        }
        match ($spec['type']) {
            'route' => self::drawLines($im, [$px, $py, $pw, $ph], $spec['pieces'], true),
            // A drawn route: the line as drawn, in the sea colour, so it reads as a plan, not a walk.
            'plan' => self::drawLines($im, [$px, $py, $pw, $ph], $spec['pieces'], true, self::SEA),
            'walk' => self::drawDate($im, [$px, $py, $pw, $ph], $spec['date'], $bold, $regular),
            'club', 'user' => self::drawAvatar($im, [$px, $py, $pw, $ph], $spec['avatar'] ?? null, $spec['initials'] ?? 'C', $bold),
            'city' => self::drawCity($im, [$px, $py, $pw, $ph], $spec['cells'], $spec['routes']),
            default => self::drawPattern($im, [$px, $py, $pw, $ph]),
        };

        // Left column: wordmark, title, facts, tagline.
        $x = 72 * $s;
        $ink = self::color($im, self::INK);
        $soft = self::color($im, self::INK_SOFT);
        // The wordmark: CIT, the mark as its Y, ROVA. Under it, the two lanes in short.
        $cursor = $x;
        $capTop = imagettfbbox(26 * $s, 0, $bold, 'T');
        $cap = $capTop[1] - $capTop[7];
        foreach (mb_str_split('CITYROVA') as $ch) {
            if ($ch === 'Y') {
                $cursor = self::drawMark($im, $cursor, 112 * $s, $cap) + 7 * $s;
                continue;
            }
            $box = imagettftext($im, 26 * $s, 0, $cursor, 112 * $s, $ink, $bold, $ch);
            $cursor = $box[2] + 7 * $s;
        }
        // Under it, the tagline spread to the wordmark's width: the full logo.
        $words = ['Walk.', 'Discover.', 'Connect.'];
        $widths = array_map(static function (string $word) use ($s, $bold): int {
            $b = imagettfbbox(11 * $s, 0, $bold, $word);
            return $b[2] - $b[0];
        }, $words);
        $gap = (($cursor - 7 * $s - $x) - array_sum($widths)) / 2;
        $wx = $x;
        foreach ($words as $i => $word) {
            imagettftext($im, 11 * $s, 0, (int) round($wx), 140 * $s, $soft, $bold, $word);
            $wx += $widths[$i] + $gap;
        }

        $maxWidth = 540 * $s;
        $size = 56;
        $lines = self::wrap($spec['title'], $bold, $size * $s, $maxWidth);
        if (count($lines) > 3) {
            $size = 44;
            $lines = self::wrap($spec['title'], $bold, $size * $s, $maxWidth);
        }
        $lines = self::clamp($lines, 3, $bold, $size * $s, $maxWidth);
        $y = 236 * $s;
        foreach ($lines as $line) {
            imagettftext($im, $size * $s, 0, $x, $y, $ink, $bold, $line);
            $y += (int) round($size * 1.22 * $s);
        }
        $y += 12 * $s;
        foreach (array_slice($spec['lines'] ?? [], 0, 2) as $line) {
            $fact = self::clamp(self::wrap((string) $line, $regular, 28 * $s, $maxWidth), 1, $regular, 28 * $s, $maxWidth)[0] ?? '';
            imagettftext($im, 28 * $s, 0, $x, $y, $soft, $regular, $fact);
            $y += 44 * $s;
        }
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        if ($host && $host !== 'localhost') {
            imagettftext($im, 22 * $s, 0, $x, 560 * $s, $soft, $regular, $host);
        }

        $out = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagecopyresampled($out, $im, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, $w, $h);
        imagedestroy($im);
        ob_start();
        imagepng($out, null, 6);
        imagedestroy($out);
        return (string) ob_get_clean();
    }

    /** @param list<string> $pieces encoded polylines */
    private static function drawLines(\GdImage $im, array $panel, array $pieces, bool $withStart, array $color = self::ROUTE, int $width = 11): void
    {
        $lines = array_values(array_filter(array_map(static fn (string $p): array => Geo::decode($p), $pieces), static fn ($l) => count($l) >= 2));
        if (!$lines) {
            self::drawPattern($im, $panel);
            return;
        }
        $project = self::projector($panel, array_merge(...$lines), 56 * self::S);
        foreach ([[0xFF, 0xFF, 0xFF, ($width + 8)], [...$color, $width]] as $pass) {
            $c = self::color($im, [$pass[0], $pass[1], $pass[2]]);
            $t = $pass[3] * self::S;
            foreach ($lines as $line) {
                self::polyline($im, array_map($project, $line), $c, $t);
            }
        }
        if ($withStart) {
            [$sx, $sy] = $project($lines[0][0]);
            imagefilledellipse($im, $sx, $sy, 34 * self::S, 34 * self::S, self::color($im, self::INK));
            imagefilledellipse($im, $sx, $sy, 22 * self::S, 22 * self::S, self::color($im, self::LEMON));
        }
    }

    private static function drawCity(\GdImage $im, array $panel, array $cells, array $routes): void
    {
        $points = [];
        foreach ($cells as [, $boundary]) {
            array_push($points, ...$boundary);
        }
        foreach ($routes as $p) {
            array_push($points, ...Geo::decode($p));
        }
        if (!$points) {
            self::drawPattern($im, $panel, true); // nothing published yet: neutral shapes, never fake heat
            return;
        }
        $project = self::projector($panel, $points, 48 * self::S);
        foreach ($cells as [$level, $boundary]) {
            $flat = [];
            foreach ($boundary as $pt) {
                array_push($flat, ...$project($pt));
            }
            $fill = self::HEAT[max(1, min(5, (int) $level))];
            imagefilledpolygon($im, $flat, self::colorA($im, $fill, 30));
            imagepolygon($im, $flat, self::color($im, $fill));
        }
        foreach ($routes as $p) {
            $line = Geo::decode($p);
            if (count($line) >= 2) {
                self::polyline($im, array_map($project, $line), self::color($im, [0xFF, 0xFF, 0xFF]), 12 * self::S);
                self::polyline($im, array_map($project, $line), self::color($im, self::INK), 6 * self::S);
            }
        }
    }

    private static function drawDate(\GdImage $im, array $panel, array $date, string $bold, string $regular): void
    {
        [$px, $py, $pw, $ph] = $panel;
        $s = self::S;
        $cx = $px + intdiv($pw, 2);
        $ink = self::color($im, self::INK);
        self::centered($im, $cx, $py + 150 * $s, 34 * $s, $bold, self::INK_SOFT, self::upper($date['dow']));
        self::centered($im, $cx, $py + 330 * $s, 150 * $s, $bold, self::INK, $date['day']);
        self::centered($im, $cx, $py + 400 * $s, 40 * $s, $bold, self::ROUTE, $date['month']);
        imagefilledrectangle($im, $cx - 40 * $s, $py + 428 * $s, $cx + 40 * $s, $py + 434 * $s, self::color($im, self::LEMON));
        self::centered($im, $cx, $py + 476 * $s, 30 * $s, $regular, self::INK, $date['time']);
        unset($ink);
    }

    private static function drawAvatar(\GdImage $im, array $panel, ?string $storageKey, string $initials, string $bold): void
    {
        [$px, $py, $pw, $ph] = $panel;
        $s = self::S;
        $d = 300 * $s;
        $x = $px + intdiv($pw - $d, 2);
        $y = $py + intdiv($ph - $d, 2);
        $photo = null;
        if ($storageKey !== null) {
            [$full] = MediaService::paths($storageKey);
            $photo = is_file($full) ? @imagecreatefromjpeg($full) : null;
        }
        imagefilledellipse($im, $x + intdiv($d, 2), $y + intdiv($d, 2), $d + 16 * $s, $d + 16 * $s, self::color($im, [0xFF, 0xFF, 0xFF]));
        if ($photo) {
            // Square centre crop, then a circular mask.
            $sw = imagesx($photo);
            $sh = imagesy($photo);
            $side = min($sw, $sh);
            $sq = imagecreatetruecolor($d, $d);
            imagecopyresampled($sq, $photo, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), $d, $d, $side, $side);
            $r = $d / 2;
            for ($yy = 0; $yy < $d; $yy++) {
                $half = (int) floor(sqrt(max(0, $r * $r - ($yy + 0.5 - $r) ** 2)));
                if ($half > 0) {
                    imagecopy($im, $sq, $x + (int) $r - $half, $y + $yy, (int) $r - $half, $yy, 2 * $half, 1);
                }
            }
            imagedestroy($sq);
            imagedestroy($photo);
            return;
        }
        imagefilledellipse($im, $x + intdiv($d, 2), $y + intdiv($d, 2), $d, $d, self::color($im, self::ROUTE));
        self::centered($im, $x + intdiv($d, 2), $y + intdiv($d, 2) + 44 * $s, 120 * $s, $bold, [0xFF, 0xFF, 0xFF], $initials);
    }

    /** Hexagons in the heat colours: the brand's picture for anything without one of its own. */
    private static function drawPattern(\GdImage $im, array $panel, bool $neutral = false): void
    {
        [$px, $py, $pw, $ph] = $panel;
        $s = self::S;
        $r = 40 * $s;
        $dx = (int) round(sqrt(3) * $r);
        $left = $px + intdiv($pw - (int) round(6.5 * $dx), 2) + intdiv($dx, 2);
        $top = $py + intdiv($ph - (int) round(9.5 * $r), 2) + $r;
        $levels = [[0, 0, 0, 2, 3, 0], [0, 1, 3, 4, 3, 1], [0, 2, 4, 5, 4, 2], [1, 3, 5, 4, 2, 0], [0, 2, 3, 2, 1, 0], [0, 0, 1, 1, 0, 0]];
        foreach ($levels as $row => $cols) {
            foreach ($cols as $col => $level) {
                if (!$level) {
                    continue;
                }
                $cx = $left + $col * $dx + ($row % 2 ? intdiv($dx, 2) : 0);
                $cy = $top + (int) round($row * 1.5 * $r);
                $pts = [];
                for ($k = 0; $k < 6; $k++) {
                    $a = deg2rad(60 * $k + 30);
                    $pts[] = (int) round($cx + ($r - 3 * $s) * cos($a));
                    $pts[] = (int) round($cy + ($r - 3 * $s) * sin($a));
                }
                imagefilledpolygon($im, $pts, $neutral ? self::colorA($im, [0xFF, 0xFF, 0xFF], 40 + 12 * (5 - $level)) : self::color($im, self::HEAT[$level]));
            }
        }
    }

    /** Faint white "streets" under a line or city cells, so the panel reads as a map. */
    private static function drawGrid(\GdImage $im, array $panel): void
    {
        [$px, $py, $pw, $ph] = $panel;
        $s = self::S;
        $c = self::colorA($im, [0xFF, 0xFF, 0xFF], 82);
        imagesetthickness($im, 3 * $s);
        // Irregular blocks, slightly skewed, kept inside the rounded panel.
        foreach ([58, 131, 187, 268, 330, 409] as $i => $x) {
            imageline($im, $px + $x * $s, $py + 24 * $s, $px + ($x + ($i % 2 ? 18 : -12)) * $s, $py + $ph - 24 * $s, $c);
        }
        foreach ([66, 152, 214, 301, 377, 441] as $i => $y) {
            imageline($im, $px + 24 * $s, $py + $y * $s, $px + $pw - 24 * $s, $py + ($y + ($i % 2 ? -14 : 20)) * $s, $c);
        }
        imagesetthickness($im, 1);
    }

    /** Greek capitals drop the accents ("Σάββατο" → "ΣΑΒΒΑΤΟ"). */
    private static function upper(string $text): string
    {
        return strtr(mb_strtoupper($text), ['Ά' => 'Α', 'Έ' => 'Ε', 'Ή' => 'Η', 'Ί' => 'Ι', 'Ό' => 'Ο', 'Ύ' => 'Υ', 'Ώ' => 'Ω', 'Ϊ́' => 'Ϊ', 'Ϋ́' => 'Ϋ']);
    }

    /** Maps [lat,lng] into the panel (equirectangular, fitted, centred). */
    private static function projector(array $panel, array $points, int $pad): \Closure
    {
        [$px, $py, $pw, $ph] = $panel;
        $lats = array_column($points, 0);
        $lngs = array_column($points, 1);
        [$minLat, $maxLat, $minLng, $maxLng] = [min($lats), max($lats), min($lngs), max($lngs)];
        $k = cos(deg2rad(($minLat + $maxLat) / 2));
        $spanX = max(($maxLng - $minLng) * $k, 1e-6);
        $spanY = max($maxLat - $minLat, 1e-6);
        $scale = min(($pw - 2 * $pad) / $spanX, ($ph - 2 * $pad) / $spanY);
        $ox = $px + ($pw - $spanX * $scale) / 2;
        $oy = $py + ($ph - $spanY * $scale) / 2;
        return static fn (array $pt): array => [
            (int) round($ox + ($pt[1] - $minLng) * $k * $scale),
            (int) round($oy + ($maxLat - $pt[0]) * $scale),
        ];
    }

    /**
     * The CITYROVA mark (public/assets/img/brand/mark-on-light.svg) standing on $baseline, $height tall,
     * from $left. Returns its right edge.
     */
    private static function drawMark(\GdImage $im, int $left, int $baseline, int $height): int
    {
        $k = $height / 75; // the mark's box is 64 × 75 on its 100 grid, from (18, 12)
        $at = static fn (float $x, float $y): array => [(int) round($left + ($x - 18) * $k), (int) round($baseline - $height + ($y - 12) * $k)];
        $lane = static function (float $from, float $to) use ($at): array {
            $pts = [];
            // M from,18 C from,37 to,39 to,53 V82: a cubic, then straight down.
            for ($i = 0; $i <= 16; $i++) {
                $t = $i / 16;
                $u = 1 - $t;
                $x = $u ** 3 * $from + 3 * $u * $u * $t * $from + 3 * $u * $t * $t * $to + $t ** 3 * $to;
                $y = $u ** 3 * 18 + 3 * $u * $u * $t * 37 + 3 * $u * $t * $t * 39 + $t ** 3 * 53;
                $pts[] = $at($x, $y);
            }
            $pts[] = $at($to, 82);
            return $pts;
        };
        $width = max(2, (int) round(11 * $k));
        self::polyline($im, $lane(24, 44), self::color($im, self::ROUTE_BRIGHT), $width);
        self::polyline($im, $lane(76, 56), self::color($im, self::SEA), $width);
        $home = (int) round(12 * $k);
        foreach ([24, 76] as $hx) {
            [$cx, $cy] = $at($hx, 18);
            imagefilledellipse($im, $cx, $cy, $home, $home, self::color($im, self::INK));
        }
        return (int) round($left + 64 * $k);
    }

    /** A thick polyline with round joins and caps. */
    private static function polyline(\GdImage $im, array $pts, int $color, int $thickness): void
    {
        imagesetthickness($im, $thickness);
        $n = count($pts);
        for ($i = 1; $i < $n; $i++) {
            imageline($im, $pts[$i - 1][0], $pts[$i - 1][1], $pts[$i][0], $pts[$i][1], $color);
        }
        imagesetthickness($im, 1);
        foreach ($pts as [$x, $y]) {
            imagefilledellipse($im, $x, $y, $thickness, $thickness, $color);
        }
    }

    private static function roundRect(\GdImage $im, int $x, int $y, int $w, int $h, int $r, int $color): void
    {
        imagefilledrectangle($im, $x + $r, $y, $x + $w - $r, $y + $h, $color);
        imagefilledrectangle($im, $x, $y + $r, $x + $w, $y + $h - $r, $color);
        foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, 2 * $r, 2 * $r, $color);
        }
    }

    private static function centered(\GdImage $im, int $cx, int $baseline, int $size, string $font, array $rgb, string $text): void
    {
        $box = imagettfbbox($size, 0, $font, $text);
        imagettftext($im, $size, 0, $cx - intdiv($box[2] - $box[0], 2) - $box[0], $baseline, self::color($im, $rgb), $font, $text);
    }

    /** @return list<string> */
    private static function wrap(string $text, string $font, int $size, int $max): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && self::width($try, $font, $size) > $max) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines;
    }

    /** At most $n lines; the last one ends with "…" when text was cut (also mid-word for one long word). */
    private static function clamp(array $lines, int $n, string $font, int $size, int $max): array
    {
        $cut = count($lines) > $n;
        $lines = array_slice($lines, 0, $n);
        if (!$lines) {
            return $lines;
        }
        $last = array_pop($lines);
        if ($cut || self::width($last, $font, $size) > $max) {
            while (mb_strlen($last) > 1 && self::width($last . '…', $font, $size) > $max) {
                $last = mb_substr($last, 0, -1);
            }
            $last = rtrim($last) . '…';
        }
        $lines[] = $last;
        return $lines;
    }

    private static function width(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);
        return $box[2] - $box[0];
    }

    private static function color(\GdImage $im, array $rgb): int
    {
        return imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
    }

    private static function colorA(\GdImage $im, array $rgb, int $alpha): int
    {
        return imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha);
    }
}
