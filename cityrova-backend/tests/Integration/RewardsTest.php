<?php

declare(strict_types=1);

/*
 * Merchant rewards: the day's treasure chests (three, once a day, on landmarks; a shop's chest only when a
 * walk passes by it), opening them during a walk and near them (points, the shop's coupon), the offer's limit
 * per customer, stock and the partner's free or paid period, sponsored achievements (wherever the shop is),
 * the shop's own offers waiting for approval, the check and redemption at the counter (valid, used, expired,
 * another shop's), the shop's history and numbers by day, its sign-in with email and password, the free
 * start in the admin panel, the website's interest form, export and deletion.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Rewards\PartnerAccount;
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
// RW_NEAR: 110 m south of the shop, where a walk passing by it is.
const RW_LAT = 34.500000;
const RW_LNG = 25.000000;
const RW_SHOP_LAT = 34.504500;
const RW_NEAR = 34.503500;

/** The gift chests of the day's list. */
function rw_gifts(array $day): array
{
    return array_values(array_filter($day['chests'], static fn (array $c): bool => $c['gift']));
}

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
    T::test('chests: three a day around the start, on landmarks; a shop\'s only when the walk passes by it', function () {
        $shop = rw_shop();
        rw_offer($shop);
        $u = make_user('rwc');
        check_same(false, R::chests($u, null, null)['drawn'], 'nothing without a position');
        $day = R::chests($u, RW_LAT, RW_LNG);
        check_same([true, 3, 0], [$day['drawn'], count($day['chests']), count(rw_gifts($day))], 'three, none at a shop');
        foreach ($day['chests'] as $c) {
            $d = \Cityrova\Modules\Walk\Geo::distance(RW_LAT, RW_LNG, $c['lat'], $c['lng']);
            check($d >= 200 && $d <= R::RING_MAX_M, "within reach ({$d} m)");
        }
        check_same([], rw_gifts(R::chests($u, RW_NEAR, RW_LNG)), 'near the shop but not walking: none');
        rw_walking($u, RW_LAT, RW_LNG);
        check_same([], rw_gifts(R::chests($u, RW_LAT, RW_LNG)), 'walking, 500 m from the shop: none');
        $near = R::chests($u, RW_NEAR, RW_LNG);
        $mine = array_values(array_filter(rw_gifts($near), static fn (array $c): bool => $c['lat'] === RW_SHOP_LAT));
        check(count($mine) >= 1, 'walking past the shop: its chest');
        check(str_starts_with((string) $mine[0]['shop'], 'E2E Shop'), 'named after the shop');
        check_same([RW_SHOP_LAT, RW_LNG], [$mine[0]['lat'], $mine[0]['lng']], 'at the shop');
        check(count(rw_gifts($near)) <= R::SHOP_CHESTS, 'a few shops a day at most');
        $again = R::chests($u, RW_NEAR, RW_LNG);
        check_same(array_column($near['chests'], 'id'), array_column($again['chests'], 'id'), 'one a shop a day; the same chests all day');
    });

    T::test('chests: open during a walk and near; points and the coupon, once', function () {
        $shop = rw_shop();
        rw_offer($shop);
        $u = make_user('rwo');
        R::chests($u, RW_LAT, RW_LNG);
        $s = rw_walking($u, RW_SHOP_LAT, RW_LNG);
        $gift = array_values(array_filter(rw_gifts(R::chests($u, RW_NEAR, RW_LNG)), static fn (array $c): bool => str_starts_with((string) $c['shop'], 'E2E Shop')))[0];
        Database::execute("UPDATE walking_sessions SET status = 'completed' WHERE id = :s", ['s' => $s]);
        $e = check_throws(static fn () => R::open($u, $gift['id'], RW_SHOP_LAT, RW_LNG), HttpException::class);
        check_same('CHEST_NO_WALK', $e->errorCode);
        Database::execute("UPDATE walking_sessions SET status = 'recording' WHERE id = :s", ['s' => $s]);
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

    T::test('walking together: each of a group gets their own chest and coupon, within the limit per customer', function () {
        $shop = rw_shop();
        $offer = rw_offer($shop);
        $coupons = [];
        foreach (['rwg1', 'rwg2', 'rwg3'] as $tag) {
            $u = make_user($tag);
            R::chests($u, RW_LAT, RW_LNG);
            rw_walking($u, RW_SHOP_LAT, RW_LNG);
            $gift = array_values(array_filter(rw_gifts(R::chests($u, RW_NEAR, RW_LNG)), static fn (array $c): bool => (int) Database::fetchValue('SELECT offer_id FROM user_chests WHERE id = :c', ['c' => $c['id']]) === $offer));
            if (!$gift) {
                continue; // more than SHOP_CHESTS live shops stand on this spot from earlier tests: another one's chest came
            }
            $r = R::open($u, $gift[0]['id'], RW_SHOP_LAT, RW_LNG);
            $coupons[] = $r['coupon']['code'] ?? null;
            check_same(null, R::issue($u, $offer, 'chest', null), 'still one a month each');
        }
        check(count($coupons) >= 1 && !in_array(null, $coupons, true), 'each opened their own coupon');
        check_same(count($coupons), count(array_unique($coupons)), 'each a code of their own');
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
        rw_walking($late, RW_SHOP_LAT, RW_LNG);
        R::chests($late, RW_NEAR, RW_LNG);
        $used = array_map('intval', array_column(Database::fetchAll('SELECT offer_id FROM user_chests WHERE user_id = :u AND offer_id IS NOT NULL', ['u' => $late]), 'offer_id'));
        check_same([], array_values(array_intersect($used, [$one, $over])), 'no chest for an offer that is not live');
    });

    T::test('sponsored achievement: the first walk gives the shop’s coupon, with a notice, wherever the shop is', function () {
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
        // Someone in another city, who never walked by the shop, gets it too.
        $far = make_user('rwa2');
        Database::execute('UPDATE user_profiles SET city_id = NULL WHERE user_id = :u', ['u' => $far]);
        check(R::achievementUnlocked($far, 'first_walk') !== null, 'a far shop\'s gift');
        // Two shops give a gift for the same achievement: the one in the person's own city first.
        $away = rw_shop(30, null, null);
        Database::execute('UPDATE merchants SET city_id = NULL WHERE id = :m', ['m' => $away]);
        rw_offer($away, ['in_chests' => 0, 'achievement_code' => 'cards_10']);
        $home = rw_shop(30, null, null);
        rw_offer($home, ['in_chests' => 0, 'achievement_code' => 'cards_10']);
        $local = make_user('rwa3');
        $c = R::achievementUnlocked($local, 'cards_10');
        check_same($home, (int) Database::fetchValue('SELECT merchant_id FROM user_coupons WHERE id = :c', ['c' => $c]), 'own city first');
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

    T::test('the counter: a clear check before use; once, before expiry, only at its own shop; history and numbers', function () {
        $shop = rw_shop();
        $u = make_user('rwr');
        $id = R::issue($u, rw_offer($shop), 'chest', null);
        $code = (string) Database::fetchValue('SELECT code FROM user_coupons WHERE id = :c', ['c' => $id]);
        check_same('other_shop', R::check(rw_shop(), $code)['result'], 'another shop: told so');
        check_same(null, R::check(rw_shop(), $code)['title'], 'but not what it is');
        check_same('other_shop', R::redeem(rw_shop(), $code)['result'], 'and it cannot use it');
        check_same('unknown', R::redeem($shop, 'NOPE1234')['result']);
        $c = R::check($shop, $code);
        check_same(['valid', '-20% στον καφέ'], [$c['result'], $c['title']], 'what it gives');
        check_same('active', R::coupon($u, $id)['status'], 'checking uses nothing');
        $ok = R::redeem($shop, strtolower(substr($code, 0, 4)) . '-' . substr($code, 4));
        check_same('ok', $ok['result'], 'case and dashes do not matter');
        $used = R::redeem($shop, $code);
        check_same('used', $used['result']);
        check(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', (string) $used['at']) === 1, 'and when');
        check_same('used', R::check($shop, $code)['result']);
        check_same('redeemed', R::coupon($u, $id)['status']);
        check_same(null, R::coupon($u, $id)['code'], 'no code once used');
        $old = R::issue(make_user('rwx'), rw_offer($shop), 'chest', null);
        Database::execute('UPDATE user_coupons SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = :c', ['c' => $old]);
        check_same('expired', R::redeem($shop, (string) Database::fetchValue('SELECT code FROM user_coupons WHERE id = :c', ['c' => $old]))['result']);
        $stats = R::merchantStats($shop);
        check_same([2, 1], [(int) $stats[1]['issued'] + (int) $stats[0]['issued'], (int) $stats[0]['redeemed'] + (int) $stats[1]['redeemed']]);
        $history = R::redemptions($shop);
        check_same([1, substr($code, 0, 4) . '••••', '-20% στον καφέ'], [count($history), $history[0]['code'], $history[0]['title']], 'the code half hidden');
        $n = R::shopStats($shop);
        check_same([2, 1, 1, 0], [$n['issued'], $n['redeemed'], $n['customers'], $n['open']], 'given, used, customers, still open');
        check_same([30, ['issued' => 2, 'redeemed' => 1]], [count($n['days']), $n['today']]);
        check_same(['issued' => 2, 'redeemed' => 1], array_intersect_key(end($n['days']), ['issued' => 0, 'redeemed' => 0]), 'today is the last day');
        check_same(['issued' => 0, 'redeemed' => 0, 'customers' => 0], array_intersect_key(R::shopStats(rw_shop()), ['issued' => 0, 'redeemed' => 0, 'customers' => 0]), 'its own numbers only');
    });

    T::test('partner sign-in: a password of its own, checked; a forgotten one sends the link again', function () {
        $shop = rw_shop();
        Database::execute("UPDATE merchants SET contact_email = 'shop-signin@cityrova.test' WHERE id = :m", ['m' => $shop]);
        check_same('shop.pw_short', PartnerAccount::setPassword($shop, 'short', 'short'));
        check_same('shop.pw_repeat', PartnerAccount::setPassword($shop, 'Long-enough-1', 'Long-enough-2'));
        check_same(null, PartnerAccount::setPassword($shop, 'Long-enough-1', 'Long-enough-1'));
        check(str_starts_with((string) Database::fetchValue('SELECT password_hash FROM merchants WHERE id = :m', ['m' => $shop]), '$'), 'stored hashed');
        check_same($shop, (int) (PartnerAccount::check('SHOP-signin@cityrova.test ', 'Long-enough-1')['id'] ?? 0), 'email in any case');
        check_same(null, PartnerAccount::check('shop-signin@cityrova.test', 'wrong-password'));
        check_same(null, PartnerAccount::check('nobody@cityrova.test', 'Long-enough-1'));
        Database::execute("UPDATE merchants SET status = 'ended' WHERE id = :m", ['m' => $shop]);
        check_same(null, PartnerAccount::check('shop-signin@cityrova.test', 'Long-enough-1'), 'an ended partner cannot sign in');
        Database::execute("UPDATE merchants SET status = 'active', link_sent_at = NULL WHERE id = :m", ['m' => $shop]);
        $noMail = rw_shop();
        Database::execute('UPDATE merchants SET contact_email = NULL WHERE id = :m', ['m' => $noMail]);
        check_same('shop.pw_no_email', PartnerAccount::setPassword($noMail, 'Long-enough-1', 'Long-enough-1'), 'needs an email to sign in with');
        PartnerAccount::forgot('shop-signin@cityrova.test');
        check(Database::fetchValue('SELECT link_sent_at FROM merchants WHERE id = :m', ['m' => $shop]) !== null, 'the link was emailed again');
    });

    T::test('over HTTP: chests, coupons, the shop page and the partners page', function () {
        $root = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
        $u = make_user('rwh', 'public', 'E2e-rewards-pass-1');
        $login = http('POST', $root . '/api/v1/auth/login', ['email' => user_email($u), 'password' => 'E2e-rewards-pass-1', 'device_name' => 'test']);
        $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
        $r = http('GET', $root . '/api/v1/chests/today', null, $h);
        check_same([200, false], [$r['status'], $r['json']['data']['drawn'] ?? null], $r['body']);
        $r = http('POST', $root . '/api/v1/chests/today', ['lat' => RW_LAT, 'lng' => RW_LNG], $h);
        check_same([200, 3], [$r['status'], count($r['json']['data']['chests'] ?? [])], $r['body']);
        $old = http('GET', $root . '/api/v1/chests/today?lat=' . RW_LAT . '&lng=' . RW_LNG, null, $h);
        check_same([200, $r['json']['data']['chests']], [$old['status'], $old['json']['data']['chests'] ?? null], 'apps up to 0.20.0 still ask like this');
        check_same(422, http('POST', $root . '/api/v1/chests/today', ['lat' => 'x', 'lng' => RW_LNG], $h)['status']);
        check_same(401, http('POST', $root . '/api/v1/chests/today', ['lat' => RW_LAT, 'lng' => RW_LNG])['status']);
        $c = $r['json']['data']['chests'][0];
        $o = http('POST', $root . '/api/v1/chests/' . $c['id'] . '/open', ['lat' => $c['lat'], 'lng' => $c['lng']], $h);
        check_same([409, 'CHEST_NO_WALK'], [$o['status'], $o['json']['error']['code'] ?? null], $o['body']);
        check_same(200, http('GET', $root . '/api/v1/coupons', null, $h)['status']);
        check_same(401, http('GET', $root . '/api/v1/coupons')['status']);
        $shop = rw_shop();
        $token = (string) Database::fetchValue('SELECT redeem_token FROM merchants WHERE id = :m', ['m' => $shop]);
        $jar = tempnam(sys_get_temp_dir(), 'shop');
        $enter = http('GET', $root . '/m/' . $token, null, ['Accept' => 'text/html'], null, $jar);
        check_same(303, $enter['status'], 'the link moves on to /m');
        check(str_contains((string) ($enter['headers']['set-cookie'] ?? ''), 'crv_shop=' . $token), 'remembers the shop');
        $page = http('GET', $root . '/m', null, ['Accept' => 'text/html'], null, $jar);
        check_same(200, $page['status']);
        check(str_contains($page['body'], 'Σάρωση κουπονιού') && str_contains($page['body'], 'Τελευταίες εξαργυρώσεις'), 'the shop page');
        check(str_contains((string) ($page['headers']['permissions-policy'] ?? ''), 'camera=(self)'), 'the page may use the camera');
        $code = (string) Database::fetchValue('SELECT code FROM user_coupons WHERE id = :c', ['c' => R::issue(make_user('rwhc'), rw_offer($shop), 'chest', null)]);
        $check = http('GET', $root . '/m/c/' . $code, null, ['Accept' => 'text/html'], null, $jar);
        check(str_contains($check['body'], 'Έγκυρο κουπόνι') && str_contains($check['body'], '-20% στον καφέ'), 'a scanned QR: valid, and what it gives');
        preg_match('/name="_csrf" value="([^"]+)"/', $check['body'], $m);
        $r = http('POST', $root . '/m/redeem', null, ['Accept' => 'text/html'], ['code' => $code, '_csrf' => $m[1] ?? ''], $jar);
        check_same(303, $r['status'], $r['body']);
        check(str_contains(http('GET', $root . '/m', null, ['Accept' => 'text/html'], null, $jar)['body'], 'Το κουπόνι εξαργυρώθηκε'), 'redeemed');
        check(str_contains(http('GET', $root . '/m/c/' . $code, null, ['Accept' => 'text/html'], null, $jar)['body'], 'Έχει ήδη χρησιμοποιηθεί'), 'scanned again: already used');
        @unlink($jar);
        // Without the shop on this phone: the sign-in, which then opens the scanned coupon.
        $out = http('GET', $root . '/m/c/' . $code, null, ['Accept' => 'text/html']);
        check(str_contains($out['body'], 'Σύνδεση καταστήματος') && !str_contains($out['body'], '-20%'), 'a stranger sees only the sign-in');
        $st = http('POST', $root . '/m/redeem', null, ['Accept' => 'text/html'], ['code' => $code])['status'];
        check($st >= 400 && $st < 500, "and cannot redeem ({$st})");
        PartnerAccount::setPassword($shop, 'Http-shop-pass-1', 'Http-shop-pass-1');
        $jar = tempnam(sys_get_temp_dir(), 'shop');
        $form = http('GET', $root . '/m', null, ['Accept' => 'text/html'], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
        $bad = http('POST', $root . '/m/login', null, ['Accept' => 'text/html'], ['email' => 'shop@cityrova.test', 'password' => 'nope-nope', '_csrf' => $m[1] ?? ''], $jar);
        check_same(401, $bad['status']);
        preg_match('/name="_csrf" value="([^"]+)"/', $bad['body'], $m);
        $in = http('POST', $root . '/m/login', null, ['Accept' => 'text/html'], ['email' => 'shop@cityrova.test', 'password' => 'Http-shop-pass-1', 'remember' => '1', 'next' => $code, '_csrf' => $m[1] ?? ''], $jar);
        check_same(303, $in['status'], $in['body']);
        check(str_contains((string) ($in['headers']['location'] ?? ''), '/m/c/' . $code), 'back to the scanned coupon');
        check(str_contains(http('GET', $root . '/m', null, ['Accept' => 'text/html'], null, $jar)['body'], 'Σάρωση κουπονιού'), 'signed in');
        @unlink($jar);
        check_same(404, http('GET', $root . '/m/' . str_repeat('a', 32))['status']);
        $p = http('GET', $root . '/partners');
        check_same(200, $p['status']);
        check(str_contains($p['body'], 'Όροι συνεργασίας'), 'the partner terms');
        check(str_contains(http('GET', $root . '/partners?lang=en')['body'], 'Partner terms'), 'in English too');
    });

    T::test('admin: the free start is 3 months from activation, extended once by 3 more', function () {
        $root = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
        $adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
        if ($adminEmail === '') {
            echo "      (skipped: DEV_ADMIN_EMAIL not set)\n";
            return;
        }
        $id = R::lead(['name' => 'E2E Free start', 'city' => 'Ηράκλειο', 'contact_email' => 'free@cityrova.test']);
        $jar = tempnam(sys_get_temp_dir(), 'adm');
        $form = http('GET', "$root/admin/login", null, [], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
        check_same(303, http('POST', "$root/admin/login", null, [], ['email' => $adminEmail, 'password' => (string) env('DEV_ADMIN_PASSWORD', ''), '_csrf' => $m[1]], $jar)['status']);
        $page = http('GET', "$root/admin/merchants/$id", null, [], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
        http('POST', "$root/admin/merchants/$id", null, [], ['status' => 'active', 'name' => 'E2E Free start', 'category' => 'cafe', '_csrf' => $m[1]], $jar);
        $zone = new DateTimeZone('Europe/Athens');
        $three = (new DateTimeImmutable('today', $zone))->modify('+3 months')->format('Y-m-d');
        check_same($three, Database::fetchValue('SELECT free_until FROM merchants WHERE id = :m', ['m' => $id]), 'made a partner: 3 months free');
        check_same(303, http('POST', "$root/admin/merchants/$id/extend", null, [], ['_csrf' => $m[1]], $jar)['status']);
        $six = (new DateTimeImmutable($three))->modify('+3 months')->format('Y-m-d');
        check_same([$six, 1], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, Database::fetch('SELECT free_until, free_extended FROM merchants WHERE id = :m', ['m' => $id]))), 'extended by 3 more');
        http('POST', "$root/admin/merchants/$id/extend", null, [], ['_csrf' => $m[1]], $jar);
        check_same($six, Database::fetchValue('SELECT free_until FROM merchants WHERE id = :m', ['m' => $id]), 'only once');
        @unlink($jar);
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
