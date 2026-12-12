<?php

declare(strict_types=1);

/*
 * Merchant rewards: the day's treasure chests (three, once a day, one at a partner shop with a live offer),
 * opening them during a walk and near them (points, the shop's coupon), one coupon per shop and person and
 * month, stock and the partner's free or paid period, sponsored achievements, the shop's own offers waiting
 * for approval, redemption at the counter, the website's interest form, export and deletion.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Rewards\RewardService as R;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
Database::execute("DELETE FROM merchants WHERE name LIKE 'E2E %'");

// Out at sea south of Crete: no landmarks, so chests fall back to the ring; the shop sits 500 m north.
const RW_LAT = 34.500000;
const RW_LNG = 25.000000;
const RW_SHOP_LAT = 34.504500;

/** A partner shop in city 1. $free: days of free start left (negative: it ended). */
function rw_shop(int $free = 90, ?float $lat = RW_SHOP_LAT, ?float $lng = RW_LNG): int
{
    return (int) Database::insert(
        "INSERT INTO merchants (status, name, category, city_id, lat, lng, contact_email, free_until, redeem_token, created_at, updated_at)
         VALUES ('active', :n, 'cafe', 1, :la, :ln, 'shop@cityrova.test', UTC_DATE() + INTERVAL :f DAY, :t, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['n' => 'E2E Shop ' . bin2hex(random_bytes(3)), 'la' => $lat, 'ln' => $lng, 'f' => $free, 't' => R::token()]
    );
}

/** A live team offer of the shop. */
function rw_offer(int $shop, array $over = []): int
{
    return R::createOffer($shop, $over + [
        'title_el' => '-20% στον καφέ', 'details_el' => 'Ένα ρόφημα', 'stock' => 10, 'valid_days' => 7, 'in_chests' => 1,
        'starts_on' => gmdate('Y-m-d'), 'ends_on' => gmdate('Y-m-d', time() + 30 * 86400),
    ], 'team');
}

/** A walk being recorded now, with a fix at [lat, lng] a minute ago. */
function rw_walking(int $userId, float $lat, float $lng): int
{
    $s = (int) Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, started_at, last_activity_at, visibility, city_id, created_at, updated_at)
         VALUES (:u, :c, 'recording', UTC_TIMESTAMP() - INTERVAL 20 MINUTE, UTC_TIMESTAMP(), 'private', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-rw-' . bin2hex(random_bytes(6))]
    );
    Database::insert(
        'INSERT INTO walking_points (session_id, segment_number, sequence_number, client_point_id, latitude, longitude, recorded_at, is_accepted)
         VALUES (:s, 1, 1, :c, :la, :ln, UTC_TIMESTAMP() - INTERVAL 1 MINUTE, 1)',
        ['s' => $s, 'c' => 'rw1', 'la' => $lat, 'ln' => $lng]
    );
    return $s;
}

try {
    T::test('chests: three a day around the start, one at a partner shop, drawn once', function () {
        $shop = rw_shop();
        rw_offer($shop);
        $u = make_user('rwc');
        check_same(false, R::chests($u, null, null)['drawn'], 'nothing without a position');
        $day = R::chests($u, RW_LAT, RW_LNG);
        check_same([true, 3], [$day['drawn'], count($day['chests'])]);
        $gift = array_values(array_filter($day['chests'], static fn (array $c): bool => $c['gift']));
        check_same(1, count($gift), 'one coupon chest');
        check(str_starts_with((string) $gift[0]['shop'], 'E2E Shop'), 'named after the shop');
        check_same([RW_SHOP_LAT, RW_LNG], [$gift[0]['lat'], $gift[0]['lng']], 'at the shop');
        foreach ($day['chests'] as $c) {
            $d = \Cityrova\Modules\Walk\Geo::distance(RW_LAT, RW_LNG, $c['lat'], $c['lng']);
            check($d >= 200 && $d <= R::SHOP_MAX_M, "within reach ({$d} m)");
        }
        $again = R::chests($u, RW_LAT + 0.05, RW_LNG);
        check_same(array_column($day['chests'], 'id'), array_column($again['chests'], 'id'), 'the same chests all day');
    });

    T::test('chests: open during a walk and near; points and the coupon, once', function () {
        $shop = rw_shop();
        rw_offer($shop);
        $u = make_user('rwo');
        $gift = array_values(array_filter(R::chests($u, RW_LAT, RW_LNG)['chests'], static fn (array $c): bool => $c['gift']))[0];
        $e = check_throws(static fn () => R::open($u, $gift['id'], RW_SHOP_LAT, RW_LNG), HttpException::class);
        check_same('CHEST_NO_WALK', $e->errorCode);
        rw_walking($u, RW_SHOP_LAT, RW_LNG);
        $e = check_throws(static fn () => R::open($u, $gift['id'], RW_SHOP_LAT + 0.001, RW_LNG), HttpException::class);
        check_same('CHEST_FAR', $e->errorCode, '110 m away is too far');
        $r = R::open($u, $gift['id'], RW_SHOP_LAT + 0.0002, RW_LNG);
        check_same(5, $r['points']);
        check(is_array($r['coupon']) && strlen((string) $r['coupon']['code']) === 8, 'a coupon with its code');
        check(str_contains((string) $r['coupon']['qr_svg'], '<svg'), 'and its QR');
        check_same('active', $r['coupon']['status']);
        $e = check_throws(static fn () => R::open($u, $gift['id'], RW_SHOP_LAT, RW_LNG), HttpException::class);
        check_same('CHEST_OPENED', $e->errorCode);
        check_same(1, R::coupons($u)['active']);
        // Someone else's chest is not found.
        $other = make_user('rwo2');
        check_throws(static fn () => R::open($other, $gift['id'], RW_SHOP_LAT, RW_LNG), HttpException::class);
        check_throws(static fn () => R::coupon($other, (int) $r['coupon']['id']), HttpException::class, 'nor their coupon');
    });

    T::test('chests: the walk track must have been near; a stale one does not count', function () {
        $u = make_user('rwt');
        $chest = R::chests($u, RW_LAT, RW_LNG)['chests'][0];
        rw_walking($u, RW_LAT + 0.05, RW_LNG); // the latest uploaded fix is 5 km away
        $e = check_throws(static fn () => R::open($u, $chest['id'], $chest['lat'], $chest['lng']), HttpException::class);
        check_same('CHEST_FAR', $e->errorCode);
    });

    T::test('coupons: the offer\'s limit per customer; stock; only while the partner is in its free or paid period', function () {
        $shop = rw_shop();
        $a = rw_offer($shop);
        $u = make_user('rwm');
        $first = R::issue($u, $a, 'chest', null);
        check($first !== null, 'the first');
        check_same(null, R::issue($u, $a, 'chest', null), 'by default not a second this month');
        Database::execute('UPDATE user_coupons SET issued_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE id = :id', ['id' => $first]);
        check(R::issue($u, $a, 'chest', null) !== null, 'again next month');
        $twice = rw_offer($shop, ['title_el' => 'Δωρεάν κουλούρι', 'per_user' => 2, 'per_period' => 'week']);
        check(R::issue($u, $twice, 'chest', null) !== null && R::issue($u, $twice, 'chest', null) !== null, 'two a week');
        check_same(null, R::issue($u, $twice, 'chest', null), 'not a third this week');
        $once = rw_offer($shop, ['title_el' => 'Μία φορά', 'per_period' => 'offer']);
        $c = R::issue($u, $once, 'chest', null);
        Database::execute('UPDATE user_coupons SET issued_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE id = :id', ['id' => $c]);
        check_same(null, R::issue($u, $once, 'chest', null), 'once for the whole offer');
        $e = check_throws(static fn () => rw_offer($shop, ['per_user' => 11]), ValidationException::class);
        check(isset($e->fields['per_user']), 'at most 10 per customer');
        $one = rw_offer(rw_shop(), ['stock' => 1]);
        check(R::issue(make_user('rws1'), $one, 'chest', null) !== null, 'the last one');
        check_same(null, R::issue(make_user('rws2'), $one, 'chest', null), 'none left');
        $over = rw_offer(rw_shop(-1));
        check_same(null, R::issue($u, $over, 'chest', null), 'the free start ended and nothing paid');
        $late = make_user('rwl');
        R::chests($late, RW_LAT, RW_LNG);
        $used = array_map('intval', array_column(Database::fetchAll('SELECT offer_id FROM user_chests WHERE user_id = :u AND offer_id IS NOT NULL', ['u' => $late]), 'offer_id'));
        check_same([], array_values(array_intersect($used, [$one, $over])), 'no chest for an offer that is not live');
    });

    T::test('sponsored achievement: the first walk gives the shop’s coupon in its city, with a notice', function () {
        $shop = rw_shop(30, null, null);
        rw_offer($shop, ['in_chests' => 0, 'achievement_code' => 'first_walk']);
        $u = make_user('rwa');
        check_same(true, isset(AchievementService::list($u)['gifts']['first_walk']), 'shown on the achievement');
        Database::insert(
            "INSERT INTO walking_sessions (user_id, client_session_id, status, started_at, finished_at, last_activity_at, active_duration_seconds, distance_meters,
                visibility, validation_status, city_id, created_at, updated_at)
             VALUES (:u, :c, 'completed', UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 1800, 2500, 'private', 'valid', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            ['u' => $u, 'c' => 'e2e-rwa-' . bin2hex(random_bytes(6))]
        );
        AchievementService::check($u);
        $list = R::coupons($u)['items'];
        check_same([1, 'achievement', 'first_walk'], [count($list), $list[0]['source'], $list[0]['achievement']]);
        check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'coupon_won'", ['u' => $u]));
        // Someone in another city gets the achievement but no coupon.
        $far = make_user('rwa2');
        Database::execute('UPDATE user_profiles SET city_id = NULL WHERE user_id = :u', ['u' => $far]);
        check_same(null, R::achievementUnlocked($far, 'first_walk'));
    });

    T::test('the shop’s own offers wait for approval; it cannot approve them', function () {
        $shop = rw_shop();
        $e = check_throws(static fn () => R::createOffer($shop, ['title_el' => 'x', 'stock' => 0, 'starts_on' => '2020-01-01', 'ends_on' => 'no'], 'merchant'), ValidationException::class);
        foreach (['title_el', 'stock', 'starts_on', 'ends_on', 'in_chests'] as $f) {
            check(isset($e->fields[$f]), "error on {$f}");
        }
        $id = R::createOffer($shop, ['title_el' => 'Δωρεάν χυμός', 'stock' => 5, 'valid_days' => 3, 'in_chests' => 1, 'starts_on' => gmdate('Y-m-d'), 'ends_on' => gmdate('Y-m-d', time() + 86400 * 10)], 'merchant');
        check_same('pending', Database::fetchValue('SELECT status FROM merchant_offers WHERE id = :o', ['o' => $id]));
        check_same(null, R::issue(make_user('rwp'), $id, 'chest', null), 'not live while pending');
        check_same(false, R::setOfferStatus($shop, $id, 'active', 'merchant'), 'the shop cannot approve');
        check_same(true, R::setOfferStatus($shop, $id, 'active', 'team'));
        check_same(true, R::setOfferStatus($shop, $id, 'paused', 'merchant'), 'but can pause');
        check_same(false, R::setOfferStatus(rw_shop(), $id, 'active', 'team'), 'only on its own shop');
    });

    T::test('redemption at the counter: once, before expiry, only at its own shop', function () {
        $shop = rw_shop();
        $u = make_user('rwr');
        $id = R::issue($u, rw_offer($shop), 'chest', null);
        $code = (string) Database::fetchValue('SELECT code FROM user_coupons WHERE id = :c', ['c' => $id]);
        check_same('unknown', R::redeem(rw_shop(), $code)['result'], 'another shop');
        check_same('unknown', R::redeem($shop, 'NOPE1234')['result']);
        check_same('ok', R::redeem($shop, strtolower(substr($code, 0, 4)) . '-' . substr($code, 4))['result'], 'case and dashes do not matter');
        check_same('used', R::redeem($shop, $code)['result']);
        check_same('redeemed', R::coupon($u, $id)['status']);
        check_same(null, R::coupon($u, $id)['code'], 'no code once used');
        $old = R::issue(make_user('rwx'), rw_offer($shop), 'chest', null);
        Database::execute('UPDATE user_coupons SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = :c', ['c' => $old]);
        check_same('expired', R::redeem($shop, (string) Database::fetchValue('SELECT code FROM user_coupons WHERE id = :c', ['c' => $old]))['result']);
        $stats = R::merchantStats($shop);
        check_same([2, 1], [(int) $stats[1]['issued'] + (int) $stats[0]['issued'], (int) $stats[0]['redeemed'] + (int) $stats[1]['redeemed']]);
    });

    T::test('over HTTP: chests, coupons, the shop page and the partners page', function () {
        $root = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
        $u = make_user('rwh', 'public', 'E2e-rewards-pass-1');
        $login = http('POST', $root . '/api/v1/auth/login', ['email' => user_email($u), 'password' => 'E2e-rewards-pass-1', 'device_name' => 'test']);
        $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
        $r = http('GET', $root . '/api/v1/chests/today', null, $h);
        check_same([200, false], [$r['status'], $r['json']['data']['drawn'] ?? null], $r['body']);
        $r = http('GET', $root . '/api/v1/chests/today?lat=' . RW_LAT . '&lng=' . RW_LNG, null, $h);
        check_same([200, 3], [$r['status'], count($r['json']['data']['chests'] ?? [])], $r['body']);
        $c = $r['json']['data']['chests'][0];
        $o = http('POST', $root . '/api/v1/chests/' . $c['id'] . '/open', ['lat' => $c['lat'], 'lng' => $c['lng']], $h);
        check_same([409, 'CHEST_NO_WALK'], [$o['status'], $o['json']['error']['code'] ?? null], $o['body']);
        check_same(200, http('GET', $root . '/api/v1/coupons', null, $h)['status']);
        check_same(401, http('GET', $root . '/api/v1/coupons')['status']);
        $token = (string) Database::fetchValue('SELECT redeem_token FROM merchants WHERE id = :m', ['m' => rw_shop()]);
        $page = http('GET', $root . '/m/' . $token);
        check_same(200, $page['status']);
        check(str_contains($page['body'], 'Εξαργύρωση κουπονιού'), 'the shop page');
        check(str_contains((string) ($page['headers']['set-cookie'] ?? json_encode($page['headers'])), 'crv_shop'), 'remembers the shop');
        check_same(404, http('GET', $root . '/m/' . str_repeat('a', 32))['status']);
        $p = http('GET', $root . '/partners');
        check_same(200, $p['status']);
        check(str_contains($p['body'], 'Όροι συνεργασίας'), 'the partner terms');
        check(str_contains(http('GET', $root . '/partners?lang=en')['body'], 'Partner terms'), 'in English too');
    });

    T::test('the interest form is a lead; export and deletion', function () {
        $id = R::lead(['name' => 'E2E Lead', 'city' => 'Ηράκλειο', 'contact_email' => 'lead@cityrova.test', 'category' => 'bakery', 'message' => 'Θέλουμε!']);
        check_same(['lead', 'bakery'], array_values(Database::fetch('SELECT status, category FROM merchants WHERE id = :m', ['m' => $id])));
        check_same(null, R::merchantByToken((string) Database::fetchValue('SELECT redeem_token FROM merchants WHERE id = :m', ['m' => $id])), 'a lead has no page');
        $u = make_user('rwe');
        R::chests($u, RW_LAT, RW_LNG);
        R::issue($u, rw_offer(rw_shop()), 'chest', null);
        $ex = R::export($u);
        check_same([1, 3], [count($ex['coupons']), count($ex['chests'])]);
        R::purgeUser($u);
        check_same(['coupons' => [], 'chests' => []], R::export($u));
    });
} finally {
    cleanup_test_users();
    Database::execute("DELETE FROM merchants WHERE name LIKE 'E2E %'");
}
