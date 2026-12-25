<?php

declare(strict_types=1);

/*
 * Phase 2 (Social Core) against the development database, calling the services directly.
 * Covers media EXIF/GPS stripping, the post visibility rule, feeds, the follow graph, blocks,
 * clubs, walk pings, reports + moderation, notifications, data export and account deletion purge.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Media\MediaUrl;
use Cityrova\Modules\Moderation\ReportService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Ping\PingService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\User\UserService;
use Cityrova\Support\Cursor;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** Post ids visible to $viewer among $ids. */
$visibleIds = static function (int $viewer, array $ids): array {
    return array_values(array_filter($ids, static fn (int $id) => PostService::findVisible($viewer, $id) !== null));
};
$feedIds = static fn (array $page): array => array_map(static fn ($p) => $p['id'], $page[0]);

T::test('media: GD re-encode strips EXIF/GPS, applies orientation, builds variants', function () {
    $owner = make_user('media');
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif(64, 32));
    check(in_array('FFE1', jpeg_markers((string) file_get_contents($tmp)), true), 'fixture has an APP1 segment');
    check(str_contains((string) file_get_contents($tmp), 'GPSLatitude-TEST'), 'fixture carries the marker');

    $media = MediaService::store($owner, $tmp, 'post');
    @unlink($tmp);
    check_same('processing', $media['status']);
    check_same(null, $media['url'], 'no URL before processing');

    MediaService::process($media['id']);
    $row = MediaService::find($media['id']);
    check_same('ready', $row['status']);
    check_same(1, (int) $row['exif_stripped']);
    check_same('image/jpeg', $row['mime_type']);
    // Orientation 6 = rotate 90° clockwise, so 64×32 becomes 32×64.
    check_same([32, 64], [(int) $row['width'], (int) $row['height']], 'orientation applied');

    [$full, $thumb] = MediaService::paths($row['storage_key']);
    foreach ([$full, $thumb] as $path) {
        $bytes = (string) file_get_contents($path);
        check(!in_array('FFE1', jpeg_markers($bytes), true), 'no APP1/EXIF segment in ' . basename($path));
        check(!str_contains($bytes, 'GPSLatitude-TEST'), 'marker removed from ' . basename($path));
        check(!str_contains($bytes, 'Exif'), 'no Exif header in ' . basename($path));
    }
    check(!is_file(CITYROVA_ROOT . '/storage/uploads/incoming/' . $row['storage_key']), 'original deleted');
});

T::test('media: rejects non-images, large thumbnails are capped, URLs are signed', function () {
    $owner = make_user('media2');
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, "<?php echo 'not an image';");
    check_throws(fn () => MediaService::store($owner, $tmp, 'post'), ValidationException::class, 'PHP file rejected');
    file_put_contents($tmp, 'GIF89a' . str_repeat("\0", 20));
    check_throws(fn () => MediaService::store($owner, $tmp, 'post'), ValidationException::class, 'GIF rejected');

    $img = imagecreatetruecolor(3000, 1200);
    imagepng($img, $tmp);
    imagedestroy($img);
    $media = MediaService::store($owner, $tmp, 'post');
    @unlink($tmp);
    MediaService::process($media['id']);
    $api = MediaService::toApi(MediaService::find($media['id']));
    check_same(2048, $api['width'], 'long edge capped at 2048');
    [, $thumb] = MediaService::paths(MediaService::find($media['id'])['storage_key']);
    check_same(480, getimagesize($thumb)[0], 'thumb long edge 480');

    parse_str((string) parse_url($api['url'], PHP_URL_QUERY), $q);
    check(MediaUrl::verify($media['id'], 'full', (int) $q['e'], $q['s']), 'signature valid');
    check(!MediaUrl::verify($media['id'], 'thumb', (int) $q['e'], $q['s']), 'signature bound to variant');
    check(!MediaUrl::verify($media['id'] + 1, 'full', (int) $q['e'], $q['s']), 'signature bound to id');
    check(!MediaUrl::verify($media['id'], 'full', (int) $q['e'] + 3600, $q['s']), 'signature bound to expiry');
    check(!MediaUrl::verify($media['id'], 'full', time() - 10, $q['s']), 'expired URLs rejected');
});

T::test('follow graph: public auto-accepts, private needs approval, buddies are mutual', function () {
    $ana = make_user('ana', 'public');
    $bob = make_user('bob', 'private');
    check_same('accepted', GraphService::follow($bob, $ana));
    check_same('pending', GraphService::follow($ana, $bob));
    check(!GraphService::areBuddies($ana, $bob), 'pending is not a buddy');
    check_same('follow_request', Database::fetchValue('SELECT event_type FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $bob]));
    GraphService::acceptRequest($bob, $ana);
    check(GraphService::areBuddies($ana, $bob), 'mutual accepted = buddies');
    $rel = GraphService::relationship($ana, $bob);
    check($rel['is_buddy'] && $rel['follows_you'] && $rel['following'] === 'accepted', 'relationship object');
    check_throws(fn () => GraphService::follow($ana, $ana), HttpException::class);

    // A private profile switching to public admits waiting requests.
    $cid = make_user('cid', 'public');
    $dee = make_user('dee', 'private');
    GraphService::follow($cid, $dee);
    Cityrova\Modules\User\UserService::updateProfile($dee, ['profile_visibility' => 'public']);
    check_same('accepted', GraphService::followStatus($cid, $dee));
});

T::test('block removes follows both ways and hides users everywhere', function () use ($visibleIds) {
    $eva = make_user('eva', 'public');
    $fil = make_user('fil', 'public');
    GraphService::follow($eva, $fil);
    GraphService::follow($fil, $eva);
    $post = PostService::create($eva, ['text' => 'Πρωινή βόλτα στο λιμάνι', 'visibility' => 'public'])['id'];
    check_same([$post], $visibleIds($fil, [$post]));

    GraphService::block($eva, $fil);
    check_same(null, GraphService::followStatus($eva, $fil));
    check_same(null, GraphService::followStatus($fil, $eva));
    check_same([], $visibleIds($fil, [$post]), 'blocked user cannot see posts');
    check_throws(fn () => ProfileViewService::byId($fil, $eva), HttpException::class, 'profile hidden from blocked');
    check_throws(fn () => GraphService::follow($fil, $eva), HttpException::class, 'cannot follow blocker');
    $search = array_column(GraphService::search($fil, 'E2E Eva', 20), 'id');
    check(!in_array($eva, $search, true), 'search hides blocked');
    GraphService::unblock($eva, $fil);
    check_same([$post], $visibleIds($fil, [$post]), 'visible again after unblock');
});

T::test('search results say how the viewer stands with each person', function () {
    $run = bin2hex(random_bytes(3));
    $me = make_user('srme', 'public');
    $pub = make_user('srpub', 'public');
    $priv = make_user('srpriv', 'private');
    $fan = make_user('srfan', 'public');
    foreach ([$pub => 'Αλκυόνη', $priv => 'Αλκμήνη', $fan => 'Αλκης'] as $id => $n) {
        UserService::updateProfile($id, ['display_name' => "E2E {$n} {$run}"]); // also rebuilds the search words
    }
    GraphService::follow($me, $pub);
    GraphService::follow($me, $priv); // a request: the profile is private
    GraphService::follow($fan, $me);
    $byId = [];
    foreach (GraphService::search($me, 'E2E Αλκ', 30) as $row) {
        $byId[$row['id']] = $row;
    }
    check_same(['accepted', false, 'public'], [$byId[$pub]['following'], $byId[$pub]['follows_you'], $byId[$pub]['profile_visibility']]);
    check_same(['pending', 'private'], [$byId[$priv]['following'], $byId[$priv]['profile_visibility']]);
    check_same(['none', true, false], [$byId[$fan]['following'], $byId[$fan]['follows_you'], $byId[$fan]['is_self']]);
    check(!array_key_exists('date_of_birth', $byId[$fan]) && !array_key_exists('email', $byId[$fan]), 'no private fields');
});

T::test('profile post count is what the viewer can see of them', function () {
    $author = make_user('pcauthor', 'public');
    $fan = make_user('pcfan', 'public');
    $passer = make_user('pcpasser', 'public');
    GraphService::follow($fan, $author);
    PostService::create($author, ['text' => 'Για όλους', 'visibility' => 'public']);
    PostService::create($author, ['text' => 'Για όσους με ακολουθούν', 'visibility' => 'followers']);
    PostService::create($author, ['text' => 'Μόνο εγώ', 'visibility' => 'private']);
    check_same(3, ProfileViewService::byId($author, $author)['counts']['posts'], 'all of their own');
    check_same(2, ProfileViewService::byId($fan, $author)['counts']['posts'], 'a follower');
    check_same(1, ProfileViewService::byId($passer, $author)['counts']['posts'], 'someone else');
    check_same(1, count(PostService::userFeed($passer, $author, null, 20)[0]), 'the same as the list');
});

T::test('visibility rule: public/followers/buddies/private for every kind of viewer', function () use ($visibleIds) {
    $author = make_user('author', 'private');
    $follower = make_user('follower');
    $buddy = make_user('buddy');
    $stranger = make_user('stranger');
    GraphService::follow($follower, $author);
    GraphService::acceptRequest($author, $follower);
    GraphService::follow($buddy, $author);
    GraphService::acceptRequest($author, $buddy);
    GraphService::follow($author, $buddy);

    $p = [];
    foreach (['public', 'followers', 'buddies', 'private'] as $v) {
        $p[$v] = PostService::create($author, ['text' => "post $v", 'visibility' => $v])['id'];
    }
    $all = array_values($p);
    check_same($all, $visibleIds($author, $all), 'owner sees all');
    // The author's profile is private, so even "public" posts are for followers only.
    check_same([], $visibleIds(0, $all), 'anonymous, private profile');
    check_same([], $visibleIds($stranger, $all), 'stranger, private profile');
    check_same([$p['public'], $p['followers']], $visibleIds($follower, $all), 'follower');
    check_same([$p['public'], $p['followers'], $p['buddies']], $visibleIds($buddy, $all), 'buddy');

    Database::execute('UPDATE user_profiles SET profile_visibility = \'public\' WHERE user_id = :u', ['u' => $author]);
    check_same([$p['public']], $visibleIds(0, $all), 'anonymous, public profile');
    check_same([$p['public']], $visibleIds($stranger, $all), 'stranger, public profile');

    // Moderation removal and suspension hide content from everyone (removed also from the owner).
    Database::execute('UPDATE posts SET moderation_status = \'removed\' WHERE id = :id', ['id' => $p['public']]);
    check_same([], $visibleIds($author, [$p['public']]));
    Database::execute('UPDATE users SET status = \'suspended\' WHERE id = :u', ['u' => $author]);
    check_same([], $visibleIds($buddy, $all), 'suspended author hidden');
    Database::execute('UPDATE users SET status = \'active\' WHERE id = :u', ['u' => $author]);
});

T::test('posts: validation, photos, reactions, comments, saves, edits, delete', function () {
    $me = make_user('poster');
    $fan = make_user('fan');
    GraphService::follow($fan, $me);
    check_throws(fn () => PostService::create($me, ['text' => '   ']), ValidationException::class, 'empty post');
    check_throws(fn () => PostService::create($me, ['text' => 'x', 'visibility' => 'everyone']), ValidationException::class, 'bad visibility');
    check_throws(fn () => PostService::create($me, ['text' => 'x', 'media_ids' => range(1, 11)]), ValidationException::class, 'too many photos');

    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif());
    $media = MediaService::store($me, $tmp, 'post');
    $other = MediaService::store($fan, $tmp, 'post');
    @unlink($tmp);
    MediaService::process($media['id']);
    check_throws(fn () => PostService::create($me, ['media_ids' => [$other['id']]]), ValidationException::class, "someone else's photo");

    $post = PostService::create($me, ['text' => 'Ηλιοβασίλεμα', 'media_ids' => [$media['id']], 'visibility' => 'public']);
    check_same('photo', $post['type']);
    check_same(1, count($post['media']));
    check(str_contains((string) $post['media'][0]['thumb_url'], '/media/' . $media['id'] . '/thumb?e='), 'signed thumb URL');
    check_throws(fn () => PostService::create($me, ['media_ids' => [$media['id']]]), ValidationException::class, 'photo reuse');

    $after = PostService::react($fan, $post['id'], 'kudos');
    check_same(1, $after['reaction_count']);
    check_same('kudos', $after['my_reaction']);
    PostService::react($fan, $post['id'], 'fire');
    $after = PostService::show($fan, $post['id']);
    check_same(1, $after['reaction_count'], 'changing type does not double count');
    check_same(['fire' => 1], (array) $after['reactions']);
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'post_reaction'", ['u' => $me]), 'one reaction notification');

    $c = PostService::comment($fan, $post['id'], ['body' => 'Τέλειο!']);
    $reply = PostService::comment($me, $post['id'], ['body' => 'Ευχαριστώ', 'parent_comment_id' => $c['id']]);
    check_same($c['id'], $reply['parent_comment_id']);
    check_same(2, PostService::show($me, $post['id'])['comment_count']);
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'comment_reply'", ['u' => $fan]));
    PostService::deleteComment($me, $c['id']); // post owner may delete others' comments
    check_same(1, PostService::show($me, $post['id'])['comment_count']);

    PostService::save($fan, $post['id']);
    check(PostService::show($fan, $post['id'])['saved'], 'saved');
    check_same([$post['id']], array_column(PostService::savedFeed($fan, null, 10)[0], 'id'));

    $edited = PostService::update($me, $post['id'], ['text' => 'Ηλιοβασίλεμα στο Κούλε', 'visibility' => 'followers']);
    check_same('followers', $edited['visibility']);
    check_throws(fn () => PostService::update($fan, $post['id'], ['text' => 'hack']), HttpException::class, 'only owner edits');

    $key = MediaService::find($media['id'])['storage_key'];
    PostService::delete($me, $post['id']);
    check_same(null, PostService::findVisible($me, $post['id']));
    check(!is_file(MediaService::paths($key)[0]), 'photo files erased with the post');
});

T::test('feeds: home (following + clubs − muted), public, user, cursor pagination', function () use ($feedIds) {
    $me = make_user('reader');
    $friend = make_user('friend');
    $noisy = make_user('noisy');
    $stranger = make_user('stranger2');
    GraphService::follow($me, $friend);
    GraphService::follow($me, $noisy);
    $mine = PostService::create($me, ['text' => 'δικό μου', 'visibility' => 'private'])['id'];
    $f1 = PostService::create($friend, ['text' => 'φίλος 1', 'visibility' => 'followers'])['id'];
    $f2 = PostService::create($friend, ['text' => 'φίλος 2', 'visibility' => 'public'])['id'];
    $n1 = PostService::create($noisy, ['text' => 'θόρυβος', 'visibility' => 'public'])['id'];
    $s1 = PostService::create($stranger, ['text' => 'άγνωστος', 'visibility' => 'public'])['id'];

    $home = $feedIds(PostService::homeFeed($me, null, 50));
    foreach ([$mine, $f1, $f2, $n1] as $id) {
        check(in_array($id, $home, true), "home has $id");
    }
    check(!in_array($s1, $home, true), 'home excludes strangers');
    GraphService::mute($me, $noisy);
    check(!in_array($n1, $feedIds(PostService::homeFeed($me, null, 50)), true), 'muted hidden from home');

    $public = $feedIds(PostService::publicFeed(0, 1, null, 50));
    check(in_array($s1, $public, true) && in_array($f2, $public, true), 'public feed has public posts');
    check(!in_array($f1, $public, true) && !in_array($mine, $public, true), 'public feed excludes non-public');

    [$page1, $cursor] = PostService::userFeed($me, $friend, null, 1);
    check_same([$f2], array_column($page1, 'id'));
    check($cursor !== null, 'next cursor');
    [$page2, $cursor2] = PostService::userFeed($me, $friend, $cursor, 1);
    check_same([$f1], array_column($page2, 'id'));
    check_same(null, $cursor2, 'last page');
    check_same(PHP_INT_MAX, Cursor::decode('garbage!'), 'bad cursor means newest');
});

T::test('clubs: create, join public/private, approve, roles, last admin, archive', function () use ($visibleIds) {
    $admin = make_user('clubadmin');
    $walker = make_user('walker');
    $outsider = make_user('outsider');
    check_throws(fn () => ClubService::create($admin, ['name' => 'ab', 'city_id' => 1]), ValidationException::class, 'name too short');
    $open = ClubService::create($admin, ['name' => 'E2E Περπατητές Ηρακλείου', 'city_id' => 1]);
    check(str_starts_with($open['slug'], 'e2e-perpatites-irakleiou'), 'transliterated slug: ' . $open['slug']);
    check_same(['role' => 'admin', 'status' => 'active'], $open['membership']);
    check_same('active', ClubService::join($walker, $open['id']));
    check_same(2, ClubService::show($walker, $open['id'])['member_count']);

    $closed = ClubService::create($admin, ['name' => 'E2E Κλειστή ομάδα', 'city_id' => 1, 'visibility' => 'private']);
    check_same('pending', ClubService::join($walker, $closed['id']));
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'club_join_request'", ['u' => $admin]));
    $clubPost = PostService::create($admin, ['text' => 'Μόνο για μέλη', 'club_id' => $closed['id'], 'visibility' => 'public', 'post_type' => 'club_announcement']);
    check_same('club', $clubPost['visibility'], 'club posts are forced to club visibility');
    check_same([], $visibleIds($walker, [$clubPost['id']]), 'pending member cannot see');
    check_throws(fn () => PostService::create($walker, ['text' => 'x', 'club_id' => $closed['id']]), HttpException::class, 'pending cannot post');
    ClubService::approve($admin, $closed['id'], $walker);
    check_same([$clubPost['id']], $visibleIds($walker, [$clubPost['id']]), 'member sees');
    check_same([], $visibleIds($outsider, [$clubPost['id']]), 'outsider does not');
    check_throws(fn () => PostService::create($walker, ['text' => 'x', 'club_id' => $closed['id'], 'post_type' => 'club_announcement']), HttpException::class, 'only staff announce');
    check_throws(fn () => ClubService::members($outsider, $closed['id'], 'active', null, 10), HttpException::class, 'private member list');

    // The only admin cannot leave while others remain.
    $e = check_throws(fn () => ClubService::leave($admin, $closed['id']), HttpException::class);
    check_same(409, $e->status);
    ClubService::setRole($admin, $closed['id'], $walker, 'admin');
    ClubService::leave($admin, $closed['id']);
    ClubService::leave($walker, $closed['id']);
    check_same('archived', ClubService::find($closed['id'])['status'], 'empty club archived');

    ClubService::removeMember($admin, $open['id'], $walker, true);
    check_throws(fn () => ClubService::join($walker, $open['id']), HttpException::class, 'banned cannot rejoin');
});

T::test('walk pings: buddies only, one active, responses, chat access', function () {
    $host = make_user('host');
    $buddy = make_user('pingbuddy');
    $quiet = make_user('quiet');
    $follower = make_user('oneway');
    foreach ([$buddy, $quiet] as $u) {
        GraphService::follow($u, $host);
        GraphService::follow($host, $u);
    }
    GraphService::follow($follower, $host);
    Database::execute('UPDATE user_privacy_settings SET allow_walk_pings = 0 WHERE user_id = :u', ['u' => $quiet]);

    $ping = PingService::create($host, ['message' => 'Πάμε μια βόλτα στα Ενετικά τείχη;', 'area_label' => 'Κέντρο']);
    check_same(['in' => 0, 'maybe' => 0], $ping['counts']);
    $e = check_throws(fn () => PingService::create($host, ['message' => 'κι άλλη']), HttpException::class);
    check_same(409, $e->status, 'one active ping');

    $notified = array_map('intval', array_column(Database::fetchAll("SELECT user_id FROM notifications WHERE event_type = 'walk_ping' AND actor_user_id = :h", ['h' => $host]), 'user_id'));
    check_same([$buddy], $notified, 'only buddies who allow pings are notified');

    check(in_array($ping['id'], array_column(PingService::list($buddy), 'id'), true), 'buddy sees ping');
    check(!in_array($ping['id'], array_column(PingService::list($follower), 'id'), true), 'one-way follower does not');
    check_throws(fn () => PingService::respond($follower, $ping['id'], 'in'), HttpException::class);
    check_throws(fn () => PingService::messages($buddy, $ping['id'], 0), HttpException::class, 'chat needs a response first');

    $seen = PingService::respond($buddy, $ping['id'], 'in');
    check_same('in', $seen['my_response']);
    check_same(null, $seen['responders'], 'responders are visible to the creator only');
    $hostView = PingService::show($host, $ping['id']);
    check_same(1, $hostView['counts']['in']);
    check_same($buddy, $hostView['responders'][0]['user']['id']);

    PingService::postMessage($buddy, $ping['id'], ['body' => 'Σε 10 λεπτά στην Πλατεία Λιονταριών']);
    $msgs = PingService::messages($host, $ping['id'], 0);
    check_same(1, count($msgs));
    check_same([], PingService::messages($host, $ping['id'], $msgs[0]['id']), 'after_id polling');

    [, $meta] = PingService::messagesWithMeta($buddy, $ping['id'], 0);
    check_same(true, $meta['chat_open'], 'chat open while the ping is active');
    check_same($msgs[0]['id'], $meta['last_id']);

    PingService::cancel($host, $ping['id']);
    check_throws(fn () => PingService::postMessage($buddy, $ping['id'], ['body' => 'hello?']), HttpException::class, 'closed chat');
    check_same(1, count(PingService::messages($buddy, $ping['id'], 0)), 'still readable after close');
    [, $meta] = PingService::messagesWithMeta($buddy, $ping['id'], 0);
    check_same(false, $meta['chat_open'], 'chat closed after cancel');
    $told = array_map('intval', array_column(Database::fetchAll(
        "SELECT user_id FROM notifications WHERE event_type = 'ping_cancelled' AND actor_user_id = :h", ['h' => $host]), 'user_id'));
    check_same([$buddy], $told, 'responders hear the ping was cancelled');
    check(!in_array($ping['id'], array_column(PingService::list($buddy), 'id'), true), 'a cancelled ping leaves the list');
});

T::test('walk pings: pings from a muted buddy stay out of the list and the notifications', function () {
    $host = make_user('mutedhost');
    $muter = make_user('muter');
    $other = make_user('notmuter');
    foreach ([$muter, $other] as $u) {
        GraphService::follow($u, $host);
        GraphService::follow($host, $u);
    }
    GraphService::mute($muter, $host);
    $ping = PingService::create($host, ['message' => 'Βόλτα στο λιμάνι;', 'area_label' => 'Λιμάνι']);
    $notified = array_map('intval', array_column(Database::fetchAll(
        "SELECT user_id FROM notifications WHERE event_type = 'walk_ping' AND actor_user_id = :h", ['h' => $host]), 'user_id'));
    check_same([$other], $notified, 'the buddy who muted is not notified');
    check(!in_array($ping['id'], array_column(PingService::list($muter), 'id'), true), 'nor sees it in the list');
    check(in_array($ping['id'], array_column(PingService::list($other), 'id'), true), 'the other buddy does');
    GraphService::unmute($muter, $host);
    check(in_array($ping['id'], array_column(PingService::list($muter), 'id'), true), 'unmuting brings it back');
});

T::test('walk invites to one buddy: only the two see it, chat at once, one open per pair', function () {
    $host = make_user('invhost');
    $friend = make_user('invfriend');
    $other = make_user('invother');
    $stranger = make_user('invstranger');
    foreach ([$friend, $other] as $u) {
        GraphService::follow($u, $host);
        GraphService::follow($host, $u);
    }

    $e = check_throws(fn () => PingService::create($host, ['message' => 'Βόλτα;', 'invitee_user_id' => $stranger]), ValidationException::class);
    check(isset($e->fields['invitee_user_id']), 'only a Walking Buddy can be invited');
    check_throws(fn () => PingService::create($host, ['message' => 'Βόλτα;', 'invitee_user_id' => $host]), ValidationException::class, 'not yourself');

    $broadcast = PingService::create($host, ['message' => 'Βόλτα για όλους;']);
    $invite = PingService::create($host, ['message' => 'Πάμε οι δυο μας στο λιμάνι;', 'area_label' => 'Λιμάνι', 'invitee_user_id' => $friend]);
    check_same($friend, $invite['invitee']['id'], 'the invite names its invitee');
    check_same(true, $invite['can_chat']);
    $e = check_throws(fn () => PingService::create($host, ['message' => 'κι άλλη', 'invitee_user_id' => $friend]), HttpException::class);
    check_same(409, $e->status, 'one open invite per pair');
    PingService::create($host, ['message' => 'κι εσύ;', 'invitee_user_id' => $other]); // another buddy is fine, next to the broadcast

    check_same([$friend], array_map('intval', array_column(Database::fetchAll(
        "SELECT user_id FROM notifications WHERE event_type = 'walk_invite' AND actor_user_id = :h AND payload_json LIKE :p",
        ['h' => $host, 'p' => '%"ping_id":' . $invite['id'] . '%']), 'user_id')), 'only the invitee is notified');

    $friendList = PingService::list($friend);
    check_same($invite['id'], $friendList[0]['id'], 'the invite comes first for its invitee');
    check(in_array($broadcast['id'], array_column($friendList, 'id'), true), 'the broadcast still shows');
    check(!in_array($invite['id'], array_column(PingService::list($other), 'id'), true), 'another buddy never sees it');
    check_throws(fn () => PingService::show($other, $invite['id']), HttpException::class, 'nor opens it');
    check_throws(fn () => PingService::messages($other, $invite['id'], 0), HttpException::class);

    $seen = PingService::show($friend, $invite['id']);
    check_same([null, true], [$seen['my_response'], $seen['can_chat']], 'the invitee may chat without answering');
    check_same(false, PingService::show($other, $broadcast['id'])['can_chat'], 'a broadcast still needs an answer');
    PingService::postMessage($friend, $invite['id'], ['body' => 'Ναι! Στις 7 στο Κούλε;']);
    [$msgs, $meta] = PingService::messagesWithMeta($host, $invite['id'], 0);
    check_same([1, 2000], [count($msgs), $meta['poll_after_ms']], 'the chat polls every 2 s');

    PingService::cancel($host, $invite['id']);
    check(in_array($friend, array_map('intval', array_column(Database::fetchAll(
        "SELECT user_id FROM notifications WHERE event_type = 'ping_cancelled' AND actor_user_id = :h", ['h' => $host]), 'user_id')), true),
        'the invitee hears it was cancelled, even without answering');
    check_same(true, (bool) PingService::create($host, ['message' => 'Ξανά;', 'invitee_user_id' => $friend])['id'], 'a new invite after the old one ended');
});

T::test('walk invite to some buddies: only they see it, the author alone sees who was asked, one at a time', function () {
    $host = make_user('grphost');
    [$ann, $bill, $left, $stranger] = [make_user('grpann'), make_user('grpbill'), make_user('grpleft'), make_user('grpstranger')];
    foreach ([$ann, $bill, $left] as $u) {
        GraphService::follow($u, $host);
        GraphService::follow($host, $u);
    }
    $make = static fn (mixed $ids) => PingService::create($host, ['message' => 'Βόλτα οι τρεις μας;', 'invitee_user_ids' => $ids]);
    foreach ([[], 'x', [0], [$ann, $stranger], [$ann, $host], [[$ann]], range(1, PingService::MAX_INVITEES + 1)] as $bad) {
        $e = check_throws(fn () => $make($bad), ValidationException::class, json_encode($bad));
        check(isset($e->fields['invitee_user_ids']));
    }
    check_same([], PingService::list($host), 'nothing was made');

    $g = $make([$ann, $bill, (string) $ann]);
    $names = array_column($g['invitees'], 'id');
    sort($names);
    check_same([[$ann, $bill], 2, null], [$names, $g['invited_count'], $g['invitee']]);
    check_same(409, check_throws(fn () => $make([$ann, $left]), HttpException::class)->status, 'one to some at a time');
    $all = PingService::create($host, ['message' => 'Και όλοι οι άλλοι;']);
    check_same([null, null], [$all['invitees'], $all['invited_count']], 'next to one to all');

    $told = array_map('intval', array_column(Database::fetchAll(
        "SELECT user_id FROM notifications WHERE event_type = 'walk_invite' AND actor_user_id = :h ORDER BY user_id", ['h' => $host]), 'user_id'));
    check_same([$ann, $bill], $told, 'each hears it once');
    check_same([$all['id']], array_column(PingService::list($left), 'id'), 'the one left out sees only the one to all');
    foreach ([fn () => PingService::show($left, $g['id']), fn () => PingService::respond($left, $g['id'], 'in'), fn () => PingService::messages($left, $g['id'], 0)] as $try) {
        check_same(404, check_throws($try, HttpException::class)->status);
    }
    $seen = PingService::list($ann)[0];
    check_same([$g['id'], null, 2, false], [$seen['id'], $seen['invitees'], $seen['invited_count'], $seen['can_chat']], 'ann knows how many, not who, and answers before the chat');

    check_same(true, PingService::respond($ann, $g['id'], 'in')['can_chat']);
    check_same([$ann], array_map(static fn ($a) => $a['user']['id'], PingService::pulse($host)['answers']));
    PingService::cancel($host, $all['id']);
    PingService::seen($host, $g['id'], [$ann]);
    check_same(5000, PingService::pulse($host)['poll_after_ms'], 'bill may still answer');
    PingService::respond($bill, $g['id'], 'in');
    PingService::seen($host, $g['id'], [$bill]);
    check_same(null, PingService::pulse($host)['poll_after_ms'], 'all said yes and heard back');

    // Someone blocked is out, and when nobody is left it still does not open to everyone.
    GraphService::block($ann, $host);
    GraphService::block($bill, $host);
    check_same([[], 0], [PingService::show($host, $g['id'])['invitees'], PingService::show($host, $g['id'])['invited_count']]);
    check_same([], PingService::list($left));

    PingService::cancel($host, $g['id']);
    $one = $make([$left]);
    check_same([$left, null, true], [$one['invitee']['id'], $one['invitees'], PingService::show($left, $one['id'])['can_chat']], 'one person is an invite to one');
});

T::test('walk invite chat push: the people off the chat screen only, bursts coalesced, no message text', function () {
    Config::set('push.driver', 'log');
    $log = CITYROVA_ROOT . '/storage/push/push.log';
    $logBefore = is_file($log) ? (string) file_get_contents($log) : null;
    $host = make_user('icphost');
    $friend = make_user('icpfriend');
    GraphService::follow($friend, $host);
    GraphService::follow($host, $friend);
    foreach ([$host, $friend] as $u) {
        NotificationService::registerDevice($u, ['token' => 'e2e-token-' . $u . '-' . bin2hex(random_bytes(8)), 'platform' => 'android']);
    }
    $invite = PingService::create($host, ['message' => 'Βόλτα;', 'invitee_user_id' => $friend]);
    $m1 = PingService::postMessage($host, $invite['id'], ['body' => 'Μυστικό σημείο']);
    $m2 = PingService::postMessage($host, $invite['id'], ['body' => 'Δεύτερο']);
    check((bool) Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'ping.chat_push' AND queue = 'push' AND payload_json LIKE :p", ['p' => '%"message_id":' . $m2['id'] . '%']), 'push job queued');

    $lines = static function (int $from) use ($log): array {
        clearstatcache();
        return is_file($log) ? array_values(array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", substr((string) file_get_contents($log), $from))))) : [];
    };
    clearstatcache();
    $offset = is_file($log) ? filesize($log) : 0;
    PingService::deliverPush($invite['id'], $m1['id']);
    check_same([], $lines($offset), 'an older message in a burst does not push');
    PingService::deliverPush($invite['id'], $m2['id']);
    $sent = $lines($offset);
    check_same([$friend], array_column($sent, 'user_id'), 'the invitee, not the sender');
    check(!str_contains(json_encode($sent, JSON_UNESCAPED_UNICODE), 'Μυστικό'), 'no message text');
    check_same(['ping_message', (string) $invite['id']], [$sent[0]['data']['type'], $sent[0]['data']['ping_id']]);

    PingService::messages($friend, $invite['id'], 0); // the friend opens the chat
    $m3 = PingService::postMessage($host, $invite['id'], ['body' => 'Τρίτο']);
    clearstatcache();
    $offset = filesize($log);
    PingService::deliverPush($invite['id'], $m3['id']);
    check_same([], $lines($offset), 'no push to someone on the chat screen');
    Database::execute("DELETE FROM jobs WHERE job = 'ping.chat_push'");
    $logBefore === null ? @unlink($log) : file_put_contents($log, $logBefore);
});

T::test('reports: dedupe, auto-flag at three reporters, moderation removes content', function () use ($visibleIds) {
    $author = make_user('reported', 'public');
    $post = PostService::create($author, ['text' => 'spam spam', 'visibility' => 'public'])['id'];
    $reporters = [make_user('rep1'), make_user('rep2'), make_user('rep3')];
    check_throws(fn () => ReportService::create($author, ['target_type' => 'post', 'target_id' => $post, 'reason' => 'spam']), ValidationException::class, 'own content');
    $first = ReportService::create($reporters[0], ['target_type' => 'post', 'target_id' => $post, 'reason' => 'spam']);
    $again = ReportService::create($reporters[0], ['target_type' => 'post', 'target_id' => $post, 'reason' => 'spam']);
    check_same($first['id'], $again['id'], 'duplicate report collapses');
    ReportService::create($reporters[1], ['target_type' => 'post', 'target_id' => $post, 'reason' => 'spam']);
    check_same('visible', Database::fetchValue('SELECT moderation_status FROM posts WHERE id = :id', ['id' => $post]));
    ReportService::create($reporters[2], ['target_type' => 'post', 'target_id' => $post, 'reason' => 'harassment', 'details' => 'Επαναλαμβανόμενο']);
    check_same('flagged', Database::fetchValue('SELECT moderation_status FROM posts WHERE id = :id', ['id' => $post]));
    check_same([$post], $visibleIds(0, [$post]), 'flagged stays visible until reviewed');

    $queue = array_values(array_filter(ReportService::queue(), static fn ($r) => $r['target_type'] === 'post' && (int) $r['target_id'] === $post));
    check_same(3, (int) $queue[0]['reports']);

    $mod = make_user('moderator');
    ReportService::resolve($mod, 'post', $post, 'remove_content', 'spam wave', '127.0.0.1');
    check_same([], $visibleIds(0, [$post]), 'removed for everyone');
    check_same(0, (int) Database::fetchValue("SELECT COUNT(*) FROM user_reports WHERE target_type = 'post' AND target_id = :id AND status = 'open'", ['id' => $post]));
    check_same('remove_content', Database::fetchValue("SELECT action FROM moderation_actions WHERE target_type = 'post' AND target_id = :id", ['id' => $post]));

    ReportService::resolve($mod, 'post', $post, 'suspend_user', null, '127.0.0.1');
    check_same('suspended', Database::fetchValue('SELECT status FROM users WHERE id = :id', ['id' => $author]));
});

T::test('notifications: list, unread count, mark read, blocked actors hidden, devices', function () {
    $me = make_user('notified', 'public');
    $a = make_user('actor1');
    $b = make_user('actor2');
    GraphService::follow($a, $me);
    GraphService::follow($b, $me);
    check_same(2, NotificationService::unreadCount($me));
    [$items] = NotificationService::list($me, null, 10);
    check_same('new_follower', $items[0]['type']);
    check_same($b, $items[0]['actor']['id']);
    GraphService::block($me, $b);
    [$items] = NotificationService::list($me, null, 10);
    check_same([$a], array_map(static fn ($n) => $n['actor']['id'], $items), 'blocked actor hidden');
    NotificationService::markRead($me, [$items[0]['id']]);
    check(NotificationService::list($me, null, 10)[0][0]['read'], 'marked read');

    $token = 'fcm-test-' . bin2hex(random_bytes(12));
    NotificationService::registerDevice($me, ['token' => $token, 'platform' => 'android']);
    NotificationService::registerDevice($a, ['token' => $token, 'platform' => 'android']);
    check_same($a, (int) Database::fetchValue('SELECT user_id FROM notification_devices WHERE push_token = :t', ['t' => $token]), 'token moves to the new account');
    NotificationService::removeDevice($a, $token);
    check_same(null, Database::fetchValue('SELECT 1 FROM notification_devices WHERE push_token = :t', ['t' => $token]));
});

T::test('data export: JSON with posts and photo links, emailed token, expiry', function () {
    $me = make_user('exporter');
    $friend = make_user('exportfriend');
    GraphService::follow($me, $friend);
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif());
    $media = MediaService::store($me, $tmp, 'post');
    @unlink($tmp);
    MediaService::process($media['id']);
    PostService::create($me, ['text' => 'για το αρχείο', 'media_ids' => [$media['id']]]);

    $req = ExportService::request($me);
    check_throws(fn () => ExportService::request($me), HttpException::class, 'one export per day');
    ExportService::build($req['id']);
    $row = Database::fetch('SELECT * FROM data_exports WHERE id = :id', ['id' => $req['id']]);
    check_same('ready', $row['status']);
    $data = json_decode((string) file_get_contents(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json'), true);
    check_same('cityrova-export-v1', $data['format']);
    check_same('για το αρχείο', $data['posts'][0]['text_content']);
    check(str_contains($data['posts'][0]['photos'][0], '/media/' . $media['id'] . '/full'), 'photo link');
    check_same(1, count($data['following']));
    check(!isset($data['account']['password_hash']), 'no password hash');

    $mail = Database::fetchValue("SELECT payload_json FROM jobs WHERE job = 'mail.send' AND payload_json LIKE :to ORDER BY id DESC LIMIT 1", ['to' => '%' . user_email($me) . '%']);
    check(preg_match('#/account/export/([A-Za-z0-9_-]+)#', (string) $mail, $m) === 1, 'download link emailed');
    check(ExportService::pathForToken($m[1]) !== null, 'token resolves');
    check_same(null, ExportService::pathForToken($m[1] . 'x'), 'wrong token');
    Database::execute('UPDATE data_exports SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = :id', ['id' => $req['id']]);
    check_same(null, ExportService::pathForToken($m[1]), 'expired token');
    ExportService::purge();
    check(!is_file(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json'), 'expired file removed');
    Database::execute("DELETE FROM jobs WHERE job = 'mail.send' AND payload_json LIKE :to", ['to' => '%' . user_email($me) . '%']);
});

T::test('account deletion purges social data and hands clubs over', function () {
    $leaving = make_user('leaving');
    $stays = make_user('stays');
    GraphService::follow($leaving, $stays);
    GraphService::follow($stays, $leaving);
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif());
    $media = MediaService::store($leaving, $tmp, 'post');
    @unlink($tmp);
    MediaService::process($media['id']);
    $key = MediaService::find($media['id'])['storage_key'];
    $own = PostService::create($leaving, ['text' => 'θα σβηστεί', 'media_ids' => [$media['id']]])['id'];
    $theirs = PostService::create($stays, ['text' => 'μένει', 'visibility' => 'public'])['id'];
    PostService::comment($leaving, $theirs, ['body' => 'σχόλιο']);
    PostService::react($leaving, $theirs, 'heart');
    $club = ClubService::create($leaving, ['name' => 'E2E Club διαδοχής', 'city_id' => 1]);
    ClubService::join($stays, $club['id']);
    PingService::create($leaving, ['message' => 'Βόλτα;']);
    ReportService::create($leaving, ['target_type' => 'post', 'target_id' => $theirs, 'reason' => 'other']);

    Database::transaction(static fn () => AccountDeletionService::purgeContent($leaving));

    check_same(null, Database::fetchValue('SELECT 1 FROM posts WHERE id = :id', ['id' => $own]), 'own posts erased');
    check(!is_file(MediaService::paths($key)[0]), 'photo files erased');
    $after = PostService::show($stays, $theirs);
    check_same(0, $after['comment_count'], 'comment count recounted');
    check_same(0, $after['reaction_count'], 'reaction count recounted');
    check_same(null, GraphService::followStatus($stays, $leaving), 'follows gone');
    $m = ClubService::membership($club['id'], $stays);
    check_same('admin', $m['role'], 'club handed to remaining member');
    check_same(1, (int) ClubService::find($club['id'])['member_count']);
    check_same(null, PingService::activeFor($leaving), 'pings gone');
    check_same(null, Database::fetchValue('SELECT reporter_user_id FROM user_reports WHERE target_type = \'post\' AND target_id = :id', ['id' => $theirs]), 'report kept, reporter unlinked');
});

cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
Database::execute("DELETE FROM jobs WHERE job IN ('media.process', 'account.export')");
Database::execute("DELETE FROM jobs WHERE queue = 'mail' AND payload_json LIKE '%e2e-%@cityrova.test%'");
