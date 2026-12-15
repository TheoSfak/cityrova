<?php

declare(strict_types=1);

namespace Cityrova\Modules\Rewards;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Lang;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\H3;
use Cityrova\Support\QrCode;

/**
 * Treasure chests and merchant coupons.
 *
 *  - Chests: each day, the first time the app asks with a position (the start of a walk), three chests are
 *    drawn around it, on public landmarks the person has not walked by yet. They pay points.
 *  - Shop chests appear along the walk: while a walk is being recorded and the app asks with where the person
 *    is, a partner shop with a live offer within PASS_M of them gets a chest at its door, holding its coupon
 *    (one a shop a day, SHOP_CHESTS a day). A chest opens during a walk, within OPEN_M of it; the coupon chest
 *    pays its coupon too (or only points, once they ran out).
 *  - Sponsored achievements: an offer tied to an achievement gives its coupon to whoever unlocks it, wherever
 *    the shop is (a shop in their own city first, when several give a gift for it).
 *  - Each offer sets how many of its coupons one person can get: per_user each week, month or for the whole
 *    offer (per_period; by default one a month). A coupon is good for the offer's valid_days and is used once,
 *    on the shop's own page (/m). The shop sees counts only, never who.
 *  - An offer is live while the shop is active and inside its free start or paid period, the offer is
 *    active, today is in its dates, and coupons are left.
 */
final class RewardService
{
    public const CHESTS = 3;
    public const OPEN_M = 40;            // how close a chest opens
    public const TRACK_M = 600;          // the walk's latest uploaded point must be this close to the chest
    public const TRACK_FRESH_MIN = 15;   // ... when it is this recent
    public const RING_MIN_M = 250;       // landmark chests lie this far
    public const RING_MAX_M = 1200;      // ... up to this far from where the day began
    public const SPACING_M = 150;        // and this far apart
    public const PASS_M = 250;           // a shop's chest appears when the walk passes this close to it
    public const SHOP_CHESTS = 3;        // shop chests a day, at most
    public const FOG_RES = 10;
    public const KEEP_CHEST_DAYS = 30;
    public const CHEST_POINTS = [5, 10, 15];
    public const HISTORY = 30;           // redemptions a shop sees in its list
    public const CATEGORIES = ['cafe', 'food', 'bakery', 'sweets', 'bar', 'shop', 'sport', 'beauty', 'culture', 'other'];
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    // ------------------------------------------------------------------ chests

    /**
     * GET /chests/today: today's chests, drawn now if a position is given and none were drawn yet; with a
     * position during a walk, a chest at each partner shop the walk passes by.
     */
    public static function chests(int $userId, ?float $lat, ?float $lng): array
    {
        $day = self::day($userId);
        if ($lat !== null && $lng !== null) {
            if (!self::chestRows($userId, $day)) {
                self::draw($userId, $day, $lat, $lng);
            }
            self::passBy($userId, $day, $lat, $lng);
        }
        return self::chestsApi($userId, $day);
    }

    /** During a recorded walk: a chest at each partner shop with a live offer within PASS_M, once a day each. */
    private static function passBy(int $userId, string $day, float $lat, float $lng): void
    {
        $walking = Database::fetchValue(
            "SELECT id FROM walking_sessions WHERE user_id = :u AND status IN ('recording','paused') LIMIT 1",
            ['u' => $userId]
        );
        if ($walking === null) {
            return;
        }
        $rows = self::chestRows($userId, $day);
        $shops = array_filter($rows, static fn (array $r): bool => $r['offer_id'] !== null);
        if (count($shops) >= self::SHOP_CHESTS) {
            return;
        }
        $had = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT o.merchant_id FROM user_chests c JOIN merchant_offers o ON o.id = c.offer_id WHERE c.user_id = :u AND c.local_day = :d',
            ['u' => $userId, 'd' => $day]
        ), 'merchant_id'));
        [$week, $month] = self::periodStarts($day);
        $offers = Database::fetchAll(
            "SELECT o.id, o.merchant_id, m.lat, m.lng FROM merchant_offers o JOIN merchants m ON m.id = o.merchant_id
             WHERE o.in_chests = 1 AND m.lat IS NOT NULL AND " . self::liveSql() . "
               AND m.lat BETWEEN :la1 AND :la2 AND m.lng BETWEEN :ln1 AND :ln2
               AND (SELECT COUNT(*) FROM user_coupons c WHERE c.user_id = :u AND c.offer_id = o.id
                    AND c.issued_at >= CASE o.per_period WHEN 'week' THEN :wk WHEN 'month' THEN :mo ELSE '1970-01-01' END) < o.per_user
             ORDER BY o.id",
            ['u' => $userId, 'wk' => $week, 'mo' => $month, 'd1' => $day, 'd2' => $day, 'd3' => $day, 'd4' => $day] + self::box($lat, $lng, self::PASS_M)
        );
        $slot = $rows ? max(array_map(static fn (array $r): int => (int) $r['slot'], $rows)) : 0;
        $left = self::SHOP_CHESTS - count($shops);
        shuffle($offers); // a shop with several offers: one of them, by chance
        foreach ($offers as $o) {
            if ($left <= 0) {
                break;
            }
            if (in_array((int) $o['merchant_id'], $had, true) || Geo::distance($lat, $lng, (float) $o['lat'], (float) $o['lng']) > self::PASS_M) {
                continue;
            }
            $slot++;
            if (Database::execute(
                'INSERT IGNORE INTO user_chests (user_id, local_day, slot, lat, lng, place_id, offer_id, points) VALUES (:u, :d, :s, :la, :ln, NULL, :o, :pt)',
                ['u' => $userId, 'd' => $day, 's' => $slot, 'la' => round((float) $o['lat'], 6), 'ln' => round((float) $o['lng'], 6), 'o' => (int) $o['id'], 'pt' => self::CHEST_POINTS[0]]
            ) > 0) {
                $had[] = (int) $o['merchant_id'];
                $left--;
            }
        }
    }

    /** POST /chests/{id}/open: during a walk, at the chest. */
    public static function open(int $userId, int $chestId, float $lat, float $lng): array
    {
        $day = self::day($userId);
        $chest = Database::fetch('SELECT * FROM user_chests WHERE id = :id AND user_id = :u', ['id' => $chestId, 'u' => $userId]);
        if (!$chest || $chest['local_day'] !== $day) {
            throw HttpException::notFound();
        }
        if ($chest['opened_at'] !== null) {
            throw new HttpException(409, 'CHEST_OPENED', __('chests.opened'));
        }
        if (Geo::distance($lat, $lng, (float) $chest['lat'], (float) $chest['lng']) > self::OPEN_M) {
            throw new HttpException(422, 'CHEST_FAR', __('chests.far'));
        }
        $session = Database::fetch(
            "SELECT id FROM walking_sessions WHERE user_id = :u AND status IN ('recording','paused') ORDER BY started_at DESC LIMIT 1",
            ['u' => $userId]
        );
        if (!$session) {
            throw new HttpException(409, 'CHEST_NO_WALK', __('chests.no_walk'));
        }
        // The walk's own track, as far as it reached the server, must have been near the chest lately.
        $last = Database::fetch(
            'SELECT latitude, longitude FROM walking_points WHERE session_id = :s AND recorded_at >= UTC_TIMESTAMP() - INTERVAL ' . self::TRACK_FRESH_MIN . ' MINUTE
             ORDER BY recorded_at DESC LIMIT 1',
            ['s' => (int) $session['id']]
        );
        if ($last && Geo::distance((float) $last['latitude'], (float) $last['longitude'], (float) $chest['lat'], (float) $chest['lng']) > self::TRACK_M) {
            throw new HttpException(422, 'CHEST_FAR', __('chests.far'));
        }
        if (Database::execute(
            'UPDATE user_chests SET opened_at = UTC_TIMESTAMP(), session_id = :s WHERE id = :id AND opened_at IS NULL',
            ['s' => (int) $session['id'], 'id' => $chestId]
        ) === 0) {
            throw new HttpException(409, 'CHEST_OPENED', __('chests.opened'));
        }
        $points = PointsService::award($userId, 'chest', 'chest', $chestId, (string) $chestId, (int) $chest['points']) ?? 0;
        $coupon = null;
        if ($chest['offer_id'] !== null) {
            $couponId = self::issue($userId, (int) $chest['offer_id'], 'chest', (string) $chestId);
            if ($couponId !== null) {
                Database::execute('UPDATE user_chests SET coupon_id = :c WHERE id = :id', ['c' => $couponId, 'id' => $chestId]);
                $coupon = self::couponApi(self::couponRow($couponId), true);
            }
        }
        return ['points' => $points, 'coupon' => $coupon] + self::chestsApi($userId, $day);
    }

    private static function draw(int $userId, string $day, float $lat, float $lng): void
    {
        $spots = [];
        // Landmarks in the ring, the ones on cells the person has not walked first.
        $places = Database::fetchAll(
            'SELECT id, lat, lng FROM city_places WHERE lat BETWEEN :la1 AND :la2 AND lng BETWEEN :ln1 AND :ln2 LIMIT 600',
            self::box($lat, $lng, self::RING_MAX_M)
        );
        $fresh = [];
        $walked = [];
        foreach ($places as $p) {
            $d = Geo::distance($lat, $lng, (float) $p['lat'], (float) $p['lng']);
            if ($d < self::RING_MIN_M || $d > self::RING_MAX_M) {
                continue;
            }
            $p['cell'] = H3::latLngToCell((float) $p['lat'], (float) $p['lng'], self::FOG_RES);
            $fresh[] = $p;
        }
        if ($fresh) {
            [$in, $params] = Database::in(array_unique(array_column($fresh, 'cell')), 'c');
            $seen = array_flip(array_map('intval', array_column(Database::fetchAll(
                "SELECT DISTINCT h3_cell_id FROM user_heatmap_visits WHERE user_id = :u AND h3_cell_id IN ({$in})",
                ['u' => $userId] + $params
            ), 'h3_cell_id')));
            foreach ($fresh as $i => $p) {
                if (isset($seen[$p['cell']])) {
                    $walked[] = $p;
                    unset($fresh[$i]);
                }
            }
            shuffle($fresh);
            shuffle($walked);
        }
        foreach (array_merge(array_values($fresh), $walked) as $p) {
            if (count($spots) >= self::CHESTS) {
                break;
            }
            if (self::spaced($spots, (float) $p['lat'], (float) $p['lng'])) {
                $spots[] = ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng'], 'place' => (int) $p['id'], 'offer' => null, 'points' => self::CHEST_POINTS[random_int(0, 2)]];
            }
        }
        // No landmarks known here: points on the ring.
        for ($tries = 0; count($spots) < self::CHESTS && $tries < 40; $tries++) {
            [$plat, $plng] = self::offset($lat, $lng, random_int(self::RING_MIN_M, (int) (self::RING_MAX_M * 0.7)), random_int(0, 359));
            if (self::spaced($spots, $plat, $plng)) {
                $spots[] = ['lat' => $plat, 'lng' => $plng, 'place' => null, 'offer' => null, 'points' => self::CHEST_POINTS[random_int(0, 2)]];
            }
        }
        foreach ($spots as $slot => $s) {
            Database::execute(
                'INSERT IGNORE INTO user_chests (user_id, local_day, slot, lat, lng, place_id, offer_id, points)
                 VALUES (:u, :d, :s, :la, :ln, :p, :o, :pt)',
                ['u' => $userId, 'd' => $day, 's' => $slot + 1, 'la' => round($s['lat'], 6), 'ln' => round($s['lng'], 6), 'p' => $s['place'], 'o' => $s['offer'], 'pt' => $s['points']]
            );
        }
    }

    private static function spaced(array $spots, float $lat, float $lng): bool
    {
        foreach ($spots as $s) {
            if (Geo::distance($lat, $lng, $s['lat'], $s['lng']) < self::SPACING_M) {
                return false;
            }
        }
        return true;
    }

    private static function chestRows(int $userId, string $day): array
    {
        return Database::fetchAll('SELECT * FROM user_chests WHERE user_id = :u AND local_day = :d ORDER BY slot', ['u' => $userId, 'd' => $day]);
    }

    private static function chestsApi(int $userId, string $day): array
    {
        $rows = self::chestRows($userId, $day);
        $el = Lang::locale() !== 'en';
        $out = [];
        foreach ($rows as $r) {
            $shop = null;
            if ($r['offer_id'] !== null) {
                // The shop is named on the map: the chest at a shop is its promotion. What is inside stays a surprise.
                $shop = Database::fetchValue(
                    'SELECT m.name FROM merchant_offers o JOIN merchants m ON m.id = o.merchant_id WHERE o.id = :o',
                    ['o' => (int) $r['offer_id']]
                );
            }
            $place = $r['place_id'] !== null ? Database::fetch('SELECT name, name_el, name_en FROM city_places WHERE id = :p', ['p' => (int) $r['place_id']]) : null;
            $out[] = [
                'id' => (int) $r['id'],
                'lat' => (float) $r['lat'],
                'lng' => (float) $r['lng'],
                'gift' => $r['offer_id'] !== null,
                'shop' => $shop !== null ? (string) $shop : null,
                'place' => $place ? (string) (($el ? $place['name_el'] : $place['name_en']) ?: $place['name']) : null,
                'points' => (int) $r['points'],
                'opened' => $r['opened_at'] !== null,
                'coupon_id' => $r['coupon_id'] !== null ? (int) $r['coupon_id'] : null,
            ];
        }
        return ['day' => $day, 'drawn' => (bool) $rows, 'chests' => $out, 'open_m' => self::OPEN_M];
    }

    // ------------------------------------------------------------------ coupons

    /** Gives a coupon of the offer, if it is live, has coupons left and the person has not reached its limit. */
    public static function issue(int $userId, int $offerId, string $source, ?string $ref): ?int
    {
        $day = self::day($userId);
        return Database::transaction(static function () use ($userId, $offerId, $source, $ref, $day): ?int {
            $o = Database::fetch(
                'SELECT o.id, o.merchant_id, o.valid_days, o.per_user, o.per_period FROM merchant_offers o JOIN merchants m ON m.id = o.merchant_id
                 WHERE o.id = :id AND ' . self::liveSql() . ' FOR UPDATE',
                ['id' => $offerId, 'd1' => $day, 'd2' => $day, 'd3' => $day, 'd4' => $day]
            );
            if (!$o) {
                return null;
            }
            // The offer row is locked, so two openings at once cannot both slip under the limit.
            [$week, $month] = self::periodStarts($day);
            $since = ['week' => $week, 'month' => $month][(string) $o['per_period']] ?? '1970-01-01 00:00:00';
            $had = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM user_coupons WHERE user_id = :u AND offer_id = :o AND issued_at >= :since',
                ['u' => $userId, 'o' => $offerId, 'since' => $since]
            );
            if ($had >= max(1, (int) $o['per_user'])) {
                return null;
            }
            for ($i = 0; $i < 5; $i++) {
                $id = 0;
                try {
                    $id = Database::insert(
                        'INSERT INTO user_coupons (user_id, offer_id, merchant_id, code, source, source_ref, month, issued_at, expires_at)
                         VALUES (:u, :o, :m, :c, :s, :r, :mo, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL :v DAY)',
                        ['u' => $userId, 'o' => $offerId, 'm' => (int) $o['merchant_id'], 'c' => self::code(), 's' => $source, 'r' => $ref, 'mo' => substr($day, 0, 7), 'v' => max(1, (int) $o['valid_days'])]
                    );
                } catch (\PDOException $e) {
                    if (($e->errorInfo[1] ?? 0) !== 1062) {
                        throw $e;
                    }
                    continue; // (very rarely) the same code: draw another
                }
                Database::execute('UPDATE merchant_offers SET issued = issued + 1 WHERE id = :id', ['id' => $offerId]);
                return $id;
            }
            return null;
        });
    }

    /** After an achievement unlocked: a sponsored one gives its coupon, wherever the shop is (own city first). */
    public static function achievementUnlocked(int $userId, string $code): ?int
    {
        $day = self::day($userId);
        $offers = array_column(Database::fetchAll(
            'SELECT o.id FROM merchant_offers o JOIN merchants m ON m.id = o.merchant_id
             LEFT JOIN user_profiles p ON p.user_id = :u
             WHERE o.achievement_code = :c AND ' . self::liveSql() . ' ORDER BY (m.city_id <=> p.city_id) DESC, o.id',
            ['u' => $userId, 'c' => $code, 'd1' => $day, 'd2' => $day, 'd3' => $day, 'd4' => $day]
        ), 'id');
        foreach ($offers as $offerId) {
            $id = self::issue($userId, (int) $offerId, 'achievement', $code);
            if ($id !== null) {
                $shop = (string) Database::fetchValue('SELECT m.name FROM user_coupons c JOIN merchants m ON m.id = c.merchant_id WHERE c.id = :id', ['id' => $id]);
                NotificationService::notify($userId, 'coupon_won', null, ['title' => $shop, 'coupon_id' => $id, 'achievement' => $code]);
                return $id;
            }
        }
        return null;
    }

    /** achievement code => the shop giving a gift for it (one in the person's city, when there is). */
    public static function achievementGifts(int $userId): array
    {
        $day = self::day($userId);
        $rows = Database::fetchAll(
            'SELECT o.achievement_code, m.name FROM merchant_offers o JOIN merchants m ON m.id = o.merchant_id
             LEFT JOIN user_profiles p ON p.user_id = :u
             WHERE o.achievement_code IS NOT NULL AND ' . self::liveSql() . ' ORDER BY (m.city_id <=> p.city_id) ASC, o.id DESC',
            ['u' => $userId, 'd1' => $day, 'd2' => $day, 'd3' => $day, 'd4' => $day]
        );
        $gifts = [];
        foreach ($rows as $r) {
            $gifts[(string) $r['achievement_code']] = (string) $r['name'];
        }
        return $gifts;
    }

    /** GET /coupons: the person's coupons, the ones to use first. */
    public static function coupons(int $userId): array
    {
        $rows = Database::fetchAll(
            'SELECT c.*, o.title_el, o.title_en, o.details_el, o.details_en, m.name, m.address, m.category, m.lat, m.lng
             FROM user_coupons c JOIN merchant_offers o ON o.id = c.offer_id JOIN merchants m ON m.id = c.merchant_id
             WHERE c.user_id = :u ORDER BY (c.redeemed_at IS NULL AND c.expires_at > UTC_TIMESTAMP()) DESC, c.issued_at DESC LIMIT 100',
            ['u' => $userId]
        );
        $items = array_map(static fn (array $r): array => self::couponApi($r, false), $rows);
        return ['items' => $items, 'active' => count(array_filter($items, static fn (array $c): bool => $c['status'] === 'active'))];
    }

    /** GET /coupons/{id}: one, with its QR for the counter. */
    public static function coupon(int $userId, int $id): array
    {
        $row = self::couponRow($id);
        if (!$row || (int) $row['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        return self::couponApi($row, true);
    }

    private static function couponRow(int $id): ?array
    {
        return Database::fetch(
            'SELECT c.*, o.title_el, o.title_en, o.details_el, o.details_en, m.name, m.address, m.category, m.lat, m.lng
             FROM user_coupons c JOIN merchant_offers o ON o.id = c.offer_id JOIN merchants m ON m.id = c.merchant_id WHERE c.id = :id',
            ['id' => $id]
        );
    }

    private static function couponApi(array $r, bool $qr): array
    {
        $el = Lang::locale() !== 'en';
        $status = $r['redeemed_at'] !== null ? 'redeemed' : (strtotime($r['expires_at'] . ' UTC') <= time() ? 'expired' : 'active');
        return [
            'id' => (int) $r['id'],
            'code' => $status === 'active' ? (string) $r['code'] : null,
            'status' => $status,
            'source' => (string) $r['source'],
            'achievement' => $r['source'] === 'achievement' ? (string) $r['source_ref'] : null,
            'title' => (string) (($el ? $r['title_el'] : $r['title_en']) ?: $r['title_el']),
            'details' => ($el ? $r['details_el'] : $r['details_en']) ?: $r['details_el'],
            'shop' => [
                'name' => (string) $r['name'],
                'address' => $r['address'],
                'category' => (string) $r['category'],
                'lat' => $r['lat'] !== null ? (float) $r['lat'] : null,
                'lng' => $r['lng'] !== null ? (float) $r['lng'] : null,
            ],
            'issued_at' => iso8601($r['issued_at']),
            'expires_at' => iso8601($r['expires_at']),
            'redeemed_at' => $r['redeemed_at'] !== null ? iso8601($r['redeemed_at']) : null,
            'qr_svg' => $qr && $status === 'active' ? QrCode::svg(self::redeemUrl((string) $r['code']), '#14324A', 2, 'QR') : null,
        ];
    }

    public static function redeemUrl(string $code): string
    {
        return absolute_url('/m/c/' . $code);
    }

    // ------------------------------------------------------------------ the shop's page

    public static function merchantByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        return Database::fetch("SELECT * FROM merchants WHERE redeem_token = :t AND status IN ('active','paused')", ['t' => $token]);
    }

    /**
     * What a code is, at this shop, without using it: valid, used (and when), expired, other_shop (a real
     * coupon of another shop: which, it is not told) or unknown; with what the coupon gives.
     */
    public static function check(int $merchantId, string $code): array
    {
        $code = self::normalize($code);
        $row = strlen($code) === 8 ? Database::fetch(
            'SELECT c.id, c.merchant_id, c.redeemed_at, c.expires_at, o.title_el, o.title_en, o.details_el, o.details_en
             FROM user_coupons c JOIN merchant_offers o ON o.id = c.offer_id WHERE c.code = :c',
            ['c' => $code]
        ) : null;
        if (!$row) {
            return ['result' => 'unknown', 'code' => $code, 'title' => null];
        }
        if ((int) $row['merchant_id'] !== $merchantId) {
            return ['result' => 'other_shop', 'code' => $code, 'title' => null];
        }
        $el = Lang::locale() !== 'en';
        $out = [
            'code' => $code,
            'id' => (int) $row['id'],
            'title' => (string) (($el ? $row['title_el'] : $row['title_en']) ?: $row['title_el']),
            'details' => ($el ? $row['details_el'] : $row['details_en']) ?: $row['details_el'],
            'expires_at' => self::local((string) $row['expires_at']),
        ];
        if ($row['redeemed_at'] !== null) {
            return ['result' => 'used', 'at' => self::local((string) $row['redeemed_at'])] + $out;
        }
        if (strtotime($row['expires_at'] . ' UTC') <= time()) {
            return ['result' => 'expired'] + $out;
        }
        return ['result' => 'valid'] + $out;
    }

    /** Marks a coupon used at this shop. The result of check(), with ok in place of valid when it was used now. */
    public static function redeem(int $merchantId, string $code): array
    {
        $r = self::check($merchantId, $code);
        if ($r['result'] !== 'valid') {
            return $r;
        }
        $done = Database::execute('UPDATE user_coupons SET redeemed_at = UTC_TIMESTAMP() WHERE id = :id AND redeemed_at IS NULL', ['id' => $r['id']]);
        return $done ? ['result' => 'ok', 'at' => self::local(gmdate('Y-m-d H:i:s'))] + $r : self::check($merchantId, $code);
    }

    /** The shop's latest redemptions: when, which offer, and the code half hidden. Never who. */
    public static function redemptions(int $merchantId): array
    {
        $el = Lang::locale() !== 'en';
        return array_map(static fn (array $r): array => [
            'at' => self::local((string) $r['redeemed_at']),
            'title' => (string) (($el ? $r['title_el'] : $r['title_en']) ?: $r['title_el']),
            'code' => substr((string) $r['code'], 0, 4) . '••••',
        ], Database::fetchAll(
            'SELECT c.redeemed_at, c.code, o.title_el, o.title_en FROM user_coupons c JOIN merchant_offers o ON o.id = c.offer_id
             WHERE c.merchant_id = :m AND c.redeemed_at IS NOT NULL ORDER BY c.redeemed_at DESC LIMIT ' . self::HISTORY,
            ['m' => $merchantId]
        ));
    }

    /**
     * The shop's numbers: totals (coupons given, used, the customers who came: distinct people who used one,
     * a count only), today's, and the last $days days one by one (Athens days), oldest first.
     */
    public static function shopStats(int $merchantId, int $days = 30): array
    {
        $zone = new \DateTimeZone('Europe/Athens');
        $today = new \DateTimeImmutable('today', $zone);
        $from = $today->modify('-' . ($days - 1) . ' days');
        $fromUtc = $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $byDay = [];
        for ($d = $from; $d <= $today; $d = $d->modify('+1 day')) {
            $byDay[$d->format('Y-m-d')] = ['day' => $d->format('Y-m-d'), 'issued' => 0, 'redeemed' => 0];
        }
        $bucket = static fn (string $utc): string => (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
        foreach (Database::fetchAll('SELECT issued_at FROM user_coupons WHERE merchant_id = :m AND issued_at >= :f', ['m' => $merchantId, 'f' => $fromUtc]) as $r) {
            $k = $bucket((string) $r['issued_at']);
            if (isset($byDay[$k])) {
                $byDay[$k]['issued']++;
            }
        }
        foreach (Database::fetchAll('SELECT redeemed_at FROM user_coupons WHERE merchant_id = :m AND redeemed_at >= :f', ['m' => $merchantId, 'f' => $fromUtc]) as $r) {
            $k = $bucket((string) $r['redeemed_at']);
            if (isset($byDay[$k])) {
                $byDay[$k]['redeemed']++;
            }
        }
        $t = Database::fetch(
            'SELECT COUNT(*) AS issued, COUNT(redeemed_at) AS redeemed, COUNT(DISTINCT CASE WHEN redeemed_at IS NOT NULL THEN user_id END) AS customers,
                    SUM(redeemed_at IS NULL AND expires_at > UTC_TIMESTAMP()) AS open
             FROM user_coupons WHERE merchant_id = :m',
            ['m' => $merchantId]
        ) ?? [];
        $last = end($byDay) ?: ['issued' => 0, 'redeemed' => 0];
        return [
            'issued' => (int) ($t['issued'] ?? 0),
            'redeemed' => (int) ($t['redeemed'] ?? 0),
            'customers' => (int) ($t['customers'] ?? 0),
            'open' => (int) ($t['open'] ?? 0),
            'today' => ['issued' => $last['issued'], 'redeemed' => $last['redeemed']],
            'days' => array_values($byDay),
        ];
    }

    /** What a shop sees: per offer, coupons given and used. Never who. */
    public static function merchantStats(int $merchantId): array
    {
        return Database::fetchAll(
            "SELECT o.id, o.title_el, o.status, o.stock, o.issued, o.starts_on, o.ends_on, o.achievement_code, o.in_chests, o.per_user, o.per_period,
                    (SELECT COUNT(*) FROM user_coupons c WHERE c.offer_id = o.id AND c.redeemed_at IS NOT NULL) AS redeemed,
                    (SELECT COUNT(*) FROM user_coupons c WHERE c.offer_id = o.id AND c.issued_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')) AS issued_month,
                    (SELECT COUNT(*) FROM user_coupons c WHERE c.offer_id = o.id AND c.redeemed_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')) AS redeemed_month
             FROM merchant_offers o WHERE o.merchant_id = :m ORDER BY o.status = 'active' DESC, o.id DESC",
            ['m' => $merchantId]
        );
    }

    private static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    /** A UTC time of the database as Athens local time, "Y-m-d H:i". */
    private static function local(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Athens'))->format('Y-m-d H:i');
    }

    // ------------------------------------------------------------------ making offers

    public const MAX_STOCK = 1000;
    public const MAX_DAYS = 184;      // an offer runs at most about six months
    public const MAX_VALID_DAYS = 30;
    public const MAX_PER_USER = 10;   // coupons of one offer for one person, per period
    public const PERIODS = ['week', 'month', 'offer'];

    /**
     * A new offer, from the shop's own page ('merchant': waits for the team) or the admin panel ('team': live).
     * Throws ValidationException with field errors.
     */
    public static function createOffer(int $merchantId, array $in, string $by): int
    {
        $errors = [];
        $title = trim((string) ($in['title_el'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 120) {
            $errors['title_el'] = __('offers.title');
        }
        $details = trim((string) ($in['details_el'] ?? ''));
        if (mb_strlen($details) > 500) {
            $errors['details_el'] = __('offers.details');
        }
        $titleEn = trim((string) ($in['title_en'] ?? ''));
        $detailsEn = trim((string) ($in['details_en'] ?? ''));
        $stock = filter_var($in['stock'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_STOCK]]);
        if ($stock === false) {
            $errors['stock'] = __('offers.stock', ['max' => self::MAX_STOCK]);
        }
        $valid = filter_var($in['valid_days'] ?? 7, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_VALID_DAYS]]);
        if ($valid === false) {
            $errors['valid_days'] = __('offers.valid_days', ['max' => self::MAX_VALID_DAYS]);
        }
        $perUser = filter_var($in['per_user'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_PER_USER]]);
        if ($perUser === false) {
            $errors['per_user'] = __('offers.per_user', ['max' => self::MAX_PER_USER]);
        }
        $period = (string) ($in['per_period'] ?? 'month');
        if (!in_array($period, self::PERIODS, true)) {
            $errors['per_user'] = __('offers.per_user', ['max' => self::MAX_PER_USER]);
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($in['starts_on'] ?? ''));
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($in['ends_on'] ?? ''));
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Athens'));
        if (!$start || $start < $today->modify('-1 day')) {
            $errors['starts_on'] = __('offers.starts_on');
        }
        if (!$end || ($start && ($end < $start || $end > $start->modify('+' . self::MAX_DAYS . ' days')))) {
            $errors['ends_on'] = __('offers.ends_on');
        }
        $chests = !empty($in['in_chests']);
        $achievement = trim((string) ($in['achievement_code'] ?? ''));
        if ($achievement !== '' && !isset(AchievementService::CATALOG[$achievement])) {
            $errors['achievement_code'] = __('offers.where');
        }
        if (!$chests && $achievement === '') {
            $errors['in_chests'] = __('offers.where');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return Database::insert(
            'INSERT INTO merchant_offers (merchant_id, status, created_by, title_el, title_en, details_el, details_en, in_chests, achievement_code,
                stock, valid_days, per_user, per_period, starts_on, ends_on, created_at, updated_at)
             VALUES (:m, :st, :by, :t, :te, :d, :de, :ch, :ac, :sk, :v, :pu, :pp, :s, :e, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                'm' => $merchantId, 'st' => $by === 'team' ? 'active' : 'pending', 'by' => $by === 'team' ? 'team' : 'merchant',
                't' => $title, 'te' => $titleEn !== '' ? mb_substr($titleEn, 0, 120) : null,
                'd' => $details !== '' ? $details : null, 'de' => $detailsEn !== '' ? mb_substr($detailsEn, 0, 500) : null,
                'ch' => $chests ? 1 : 0, 'ac' => $achievement !== '' ? $achievement : null,
                'sk' => (int) $stock, 'v' => (int) $valid, 'pu' => (int) $perUser, 'pp' => $period, 's' => $start->format('Y-m-d'), 'e' => $end->format('Y-m-d'),
            ]
        );
    }

    /**
     * A change of an offer's status. The shop may pause, resume and end its own approved offers; only the
     * team approves (pending → active) or rejects.
     */
    public static function setOfferStatus(int $merchantId, int $offerId, string $to, string $by): bool
    {
        $from = Database::fetchValue('SELECT status FROM merchant_offers WHERE id = :o AND merchant_id = :m', ['o' => $offerId, 'm' => $merchantId]);
        if ($from === null) {
            return false;
        }
        $allowed = $by === 'team'
            ? ['pending' => ['active', 'rejected'], 'active' => ['paused', 'ended'], 'paused' => ['active', 'ended'], 'rejected' => ['active'], 'ended' => ['active']]
            : ['active' => ['paused', 'ended'], 'paused' => ['active', 'ended'], 'pending' => ['ended']];
        if (!in_array($to, $allowed[$from] ?? [], true)) {
            return false;
        }
        return Database::execute(
            'UPDATE merchant_offers SET status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :o AND status = :f',
            ['s' => $to, 'o' => $offerId, 'f' => $from]
        ) > 0;
    }

    /** Emails the shop the link to its own page (where it makes offers and redeems coupons). */
    public static function sendLink(int $merchantId): bool
    {
        $m = Database::fetch('SELECT * FROM merchants WHERE id = :id', ['id' => $merchantId]);
        if (!$m || !filter_var((string) $m['contact_email'], FILTER_VALIDATE_EMAIL) || !in_array($m['status'], ['active', 'paused'], true)) {
            return false;
        }
        \Cityrova\Modules\Mail\Mailer::queue((string) $m['contact_email'], 'mail.partner_link_subject', 'partner_link', [
            'name' => (string) $m['name'],
            'url' => absolute_url('/m/' . $m['redeem_token']),
            'free_until' => $m['free_until'],
        ], 'el');
        Database::execute('UPDATE merchants SET link_sent_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $merchantId]);
        return true;
    }

    // ------------------------------------------------------------------ the website's interest form

    /** POST /partners: a shop asks to join. Stored as a lead for the team. */
    public static function lead(array $in): int
    {
        $clip = static fn (mixed $v, int $n): ?string => ($s = trim((string) ($v ?? ''))) === '' ? null : mb_substr($s, 0, $n);
        return Database::insert(
            "INSERT INTO merchants (status, name, category, city_text, address, contact_name, contact_email, contact_phone, message, redeem_token, created_at, updated_at)
             VALUES ('lead', :n, :cat, :city, :a, :cn, :ce, :cp, :msg, :t, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [
                'n' => $clip($in['name'] ?? '', 120),
                'cat' => in_array($in['category'] ?? '', self::CATEGORIES, true) ? $in['category'] : 'other',
                'city' => $clip($in['city'] ?? '', 120),
                'a' => $clip($in['address'] ?? '', 200),
                'cn' => $clip($in['contact_name'] ?? '', 120),
                'ce' => $clip($in['contact_email'] ?? '', 190),
                'cp' => $clip($in['contact_phone'] ?? '', 40),
                'msg' => $clip($in['message'] ?? '', 2000),
                't' => self::token(),
            ]
        );
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    // ------------------------------------------------------------------ housekeeping, export, deletion

    public static function housekeeping(): int
    {
        $purged = Database::execute('DELETE FROM user_chests WHERE local_day < UTC_DATE() - INTERVAL ' . self::KEEP_CHEST_DAYS . ' DAY');
        self::sendPartnerNudges();
        return $purged;
    }

    /** Queues one-time reminder emails to active partners whose free trial ends within 7 days or whose offer is low on stock. */
    public static function sendPartnerNudges(): int
    {
        $sent = 0;
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Athens'));
        $todayStr = $today->format('Y-m-d');
        $soonStr = $today->modify('+7 days')->format('Y-m-d');

        $expiring = Database::fetchAll(
            "SELECT id, name, contact_email, free_until, redeem_token
             FROM merchants
             WHERE status = 'active'
               AND free_until IS NOT NULL
               AND paid_until IS NULL
               AND free_reminder_sent_at IS NULL
               AND free_until BETWEEN :today AND :soon",
            ['today' => $todayStr, 'soon' => $soonStr]
        );
        foreach ($expiring as $m) {
            if (!filter_var((string) $m['contact_email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            \Cityrova\Modules\Mail\Mailer::queue((string) $m['contact_email'], 'mail.partner_free_ending_subject', 'partner_free_ending', [
                'name' => (string) $m['name'],
                'free_until' => (string) $m['free_until'],
                'url' => absolute_url('/m/' . $m['redeem_token']),
            ], 'el');
            Database::execute('UPDATE merchants SET free_reminder_sent_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $m['id']]);
            $sent++;
        }

        $lowStock = Database::fetchAll(
            "SELECT o.id AS offer_id, o.title_el, o.stock, o.issued,
                    m.name, m.contact_email, m.redeem_token
             FROM merchant_offers o
             JOIN merchants m ON m.id = o.merchant_id
             WHERE m.status = 'active'
               AND o.status = 'active'
               AND o.ends_on >= :today
               AND o.stock >= 10
               AND o.stock > o.issued
               AND (o.stock - o.issued) <= 5
               AND o.low_stock_notified_at IS NULL",
            ['today' => $todayStr]
        );
        foreach ($lowStock as $row) {
            if (!filter_var((string) $row['contact_email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            \Cityrova\Modules\Mail\Mailer::queue((string) $row['contact_email'], 'mail.partner_low_stock_subject', 'partner_low_stock', [
                'name' => (string) $row['name'],
                'offer_title' => (string) $row['title_el'],
                'remaining' => max(0, (int) $row['stock'] - (int) $row['issued']),
                'stock' => (int) $row['stock'],
                'url' => absolute_url('/m/' . $row['redeem_token']),
            ], 'el');
            Database::execute('UPDATE merchant_offers SET low_stock_notified_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $row['offer_id']]);
            $sent++;
        }

        return $sent;
    }

    public static function export(int $userId): array
    {
        return [
            'coupons' => array_map(static fn (array $r): array => [
                'shop' => $r['name'], 'offer' => $r['title_el'], 'source' => $r['source'],
                'issued_at' => iso8601($r['issued_at']), 'expires_at' => iso8601($r['expires_at']),
                'redeemed_at' => $r['redeemed_at'] !== null ? iso8601($r['redeemed_at']) : null,
            ], Database::fetchAll(
                'SELECT c.*, o.title_el, m.name FROM user_coupons c JOIN merchant_offers o ON o.id = c.offer_id JOIN merchants m ON m.id = c.merchant_id WHERE c.user_id = :u ORDER BY c.id',
                ['u' => $userId]
            )),
            'chests' => array_map(static fn (array $r): array => [
                'day' => $r['local_day'], 'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'],
                'points' => (int) $r['points'], 'opened_at' => $r['opened_at'] !== null ? iso8601($r['opened_at']) : null,
            ], Database::fetchAll('SELECT * FROM user_chests WHERE user_id = :u ORDER BY id', ['u' => $userId])),
        ];
    }

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM user_chests WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM user_coupons WHERE user_id = :u', ['u' => $userId]);
    }

    // ------------------------------------------------------------------ helpers

    /** The SQL condition of a live offer (aliases o and m; binds :d1–:d4 to the local day). */
    private static function liveSql(): string
    {
        return "o.status = 'active' AND m.status = 'active' AND o.issued < o.stock
            AND o.starts_on <= :d1 AND o.ends_on >= :d2
            AND (m.free_until >= :d3 OR m.paid_until >= :d4)";
    }

    /** Where this week (Monday) and this month began, for the person's day, in UTC as coupons are stamped. */
    private static function periodStarts(string $day): array
    {
        $zone = new \DateTimeZone('Europe/Athens');
        $utc = new \DateTimeZone('UTC');
        $d = new \DateTimeImmutable($day . ' 00:00:00', $zone);
        $week = $d->modify('monday this week')->setTimezone($utc)->format('Y-m-d H:i:s');
        $month = $d->modify('first day of this month')->setTimezone($utc)->format('Y-m-d H:i:s');
        return [$week, $month];
    }

    private static function day(int $userId): string
    {
        return (new \DateTimeImmutable('now', CityService::zoneOfUser($userId)))->format('Y-m-d');
    }

    private static function box(float $lat, float $lng, int $metres): array
    {
        $dLat = $metres / 111320;
        $dLng = $metres / (111320 * max(0.2, cos(deg2rad($lat))));
        return ['la1' => $lat - $dLat, 'la2' => $lat + $dLat, 'ln1' => $lng - $dLng, 'ln2' => $lng + $dLng];
    }

    private static function offset(float $lat, float $lng, int $metres, int $bearing): array
    {
        $b = deg2rad($bearing);
        return [
            $lat + ($metres * cos($b)) / 111320,
            $lng + ($metres * sin($b)) / (111320 * max(0.2, cos(deg2rad($lat)))),
        ];
    }

    private static function code(): string
    {
        $s = '';
        for ($i = 0; $i < 8; $i++) {
            $s .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return $s;
    }
}
