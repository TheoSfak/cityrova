<?php

declare(strict_types=1);

/*
 * Walking Buddy invite links against the development database: one link per person, a tap makes both follow each
 * other (accepted, even with private profiles), a new link retires the old one, blocks and unknown codes are 404,
 * the deep link and the Play referrer open it, and "follow back" lists who is one tap away.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Modules\Social\BuddyInviteService;
use Cityrova\Modules\Social\GraphService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

$status = static function (callable $fn): int {
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->status;
    }
    return 0;
};

$ana = make_user('bi_ana', 'private');
$bob = make_user('bi_bob', 'private');
$cat = make_user('bi_cat', 'public');

T::test('buddy invite: one stable link per person, at /b/{code}', function () use ($ana) {
    $a = BuddyInviteService::mine($ana);
    check((bool) preg_match('/^[a-z0-9]{10}$/', $a['code']), 'code shape');
    check(str_ends_with($a['url'], '/b/' . $a['code']), 'url');
    check_same($a, BuddyInviteService::mine($ana), 'same link the second time');
});

T::test('buddy invite: the tap makes both follow each other at once, private profiles included', function () use ($ana, $bob) {
    $code = BuddyInviteService::mine($ana)['code'];
    $p = BuddyInviteService::preview($bob, $code);
    check_same($ana, $p['inviter']['id']);
    check(!$p['is_self'] && !$p['is_buddy'], 'not buddies yet');
    $r = BuddyInviteService::accept($bob, $code);
    check_same(false, $r['already']);
    check(GraphService::areBuddies($ana, $bob), 'buddies');
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :a AND event_type = 'buddy_joined' AND actor_user_id = :b", ['a' => $ana, 'b' => $bob]), 'inviter told');
    check_same(true, BuddyInviteService::accept($bob, $code)['already'], 'a second tap changes nothing');
    check(BuddyInviteService::preview($bob, $code)['is_buddy']);
});

T::test('buddy invite: a pending request is accepted by the tap', function () use ($cat, $bob) {
    GraphService::follow($cat, $bob); // bob is private: pending
    check_same('pending', GraphService::followStatus($cat, $bob));
    BuddyInviteService::accept($cat, BuddyInviteService::mine($bob)['code']);
    check_same('accepted', GraphService::followStatus($cat, $bob));
    check(GraphService::areBuddies($cat, $bob));
});

T::test('buddy invite: own link, unknown code, new link and blocks', function () use ($ana, $cat, $status) {
    $old = BuddyInviteService::mine($ana)['code'];
    check_same(422, $status(fn () => BuddyInviteService::accept($ana, $old)), 'own link');
    check(BuddyInviteService::preview($ana, $old)['is_self']);
    check_same(404, $status(fn () => BuddyInviteService::preview($cat, 'zzzzzzzzzz')), 'unknown');
    check_same(404, $status(fn () => BuddyInviteService::preview($cat, '../x')), 'bad shape');
    $new = BuddyInviteService::reset($ana)['code'];
    check($new !== $old, 'new code');
    check_same(404, $status(fn () => BuddyInviteService::accept($cat, $old)), 'old link retired');
    GraphService::block($ana, $cat);
    check_same(404, $status(fn () => BuddyInviteService::preview($cat, $new)), 'blocked looks like nothing');
    check_same(404, $status(fn () => BuddyInviteService::accept($cat, $new)));
    check(!GraphService::isFollowing($cat, $ana));
    GraphService::unblock($ana, $cat);
});

T::test('buddy invite: the App Link path and the Play referrer open it', function () use ($ana, $cat) {
    $code = BuddyInviteService::mine($ana)['code'];
    $l = DeepLinkService::resolve($cat, '/b/' . $code);
    check_same('invite', $l['type']);
    check_same($code, $l['code']);
    check_same($ana, $l['id']);
    check_same(['invite', $code], DeepLinkService::referrer('referrer=invite%3A' . $code));
    check_same('invite', DeepLinkService::resolve($cat, 'invite:' . $code)['type']);
    check(str_contains(\Cityrova\Support\PlayStore::url('invite', $code), 'referrer=invite%3A' . $code), 'store link carries it');
});

T::test('follow back: people who follow me and I do not follow yet', function () use ($ana, $cat) {
    $dan = make_user('bi_dan', 'public');
    GraphService::follow($dan, $ana); // ana is private: pending, not listed
    check_same([], array_column(GraphService::followBack($ana, 20), 'id'), 'a request is not a follower yet');
    GraphService::acceptRequest($ana, $dan);
    $list = GraphService::followBack($ana, 20);
    check_same([$dan], array_column($list, 'id'));
    check_same(true, $list[0]['follows_you']);
    check_same('none', $list[0]['following']);
    GraphService::follow($ana, $dan);
    check_same([], GraphService::followBack($ana, 20), 'buddies now');
    check(GraphService::areBuddies($ana, $dan));
});

cleanup_test_users();
