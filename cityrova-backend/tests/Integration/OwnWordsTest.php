<?php

declare(strict_types=1);

/*
 * Phase 10 step 2 against the development database: your own words, editable. Editing your own
 * comment (only the author, while the post is visible, marked "edited"), deleting your own message
 * in a ping chat (only the sender, gone for everyone, reported to open screens through deleted_ids),
 * and reports keeping the text as it was when reported, cleared with the account.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Moderation\ReportService;
use Cityrova\Modules\Ping\PingService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** The HTTP status an action fails with. */
function ow_status(callable $fn): int
{
    return check_throws($fn, HttpException::class)->status;
}

T::test('comments: only the author edits, the post owner still deletes, "edited" is shown', function () {
    $owner = make_user('owa');
    $author = make_user('owb');
    $stranger = make_user('owc');
    $post = PostService::create($owner, ['text' => 'Βόλτα στο Κούλε', 'visibility' => 'public'])['id'];
    $c = PostService::comment($author, $post, ['body' => 'Ωραία διαδρομή']);
    check_same(null, $c['edited_at'], 'a new comment is not edited');
    check_same(true, $c['can_edit']);

    $notes = (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u', ['u' => $owner]);
    $same = PostService::editComment($author, $c['id'], ['body' => 'Ωραία διαδρομή']);
    check_same(null, $same['edited_at'], 'saving the same text is not an edit');

    $edited = PostService::editComment($author, $c['id'], ['body' => 'Ωραία διαδρομή, πάμε ξανά!']);
    check_same('Ωραία διαδρομή, πάμε ξανά!', $edited['body']);
    check($edited['edited_at'] !== null, 'the edit is marked');
    check_same($c['created_at'], $edited['created_at'], 'the time written stays');

    check_same(404, ow_status(fn () => PostService::editComment($owner, $c['id'], ['body' => 'όχι'])), 'the post owner cannot edit');
    check_same(404, ow_status(fn () => PostService::editComment($stranger, $c['id'], ['body' => 'όχι'])), 'a stranger cannot edit');
    check_throws(fn () => PostService::editComment($author, $c['id'], ['body' => '']), ValidationException::class, 'empty');
    check_throws(fn () => PostService::editComment($author, $c['id'], ['body' => str_repeat('α', 1001)]), ValidationException::class, 'too long');
    check_same('Ωραία διαδρομή, πάμε ξανά!', Database::fetchValue('SELECT body FROM comments WHERE id = :id', ['id' => $c['id']]));

    [$asOwner] = PostService::comments($owner, $post, null, null);
    check_same([false, true], [$asOwner[0]['can_edit'], $asOwner[0]['can_delete']], 'the owner sees delete, not edit');
    check($asOwner[0]['edited_at'] !== null, 'others see it was edited');
    check_same($notes, (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u', ['u' => $owner]), 'an edit notifies no one');

    // The post goes out of sight: no more editing.
    GraphService::block($owner, $author);
    check_same(404, ow_status(fn () => PostService::editComment($author, $c['id'], ['body' => 'μετά'])));
    GraphService::unblock($owner, $author);

    PostService::deleteComment($owner, $c['id']);
    check_same(404, ow_status(fn () => PostService::editComment($author, $c['id'], ['body' => 'μετά'])), 'a deleted comment stays deleted');
});

T::test('reports keep the text as it was, and it goes with the account', function () {
    $owner = make_user('owr');
    $author = make_user('ows');
    $reporter = make_user('owt');
    $post = PostService::create($owner, ['text' => 'Δημόσια', 'visibility' => 'public'])['id'];
    $c = PostService::comment($author, $post, ['body' => 'Κάτι άσχημο'])['id'];
    ReportService::create($reporter, ['target_type' => 'comment', 'target_id' => $c, 'reason' => 'harassment']);
    PostService::editComment($author, $c, ['body' => 'Τίποτα']);
    $snap = Database::fetchValue("SELECT content_snapshot FROM user_reports WHERE target_type = 'comment' AND target_id = :c", ['c' => $c]);
    check_same('Κάτι άσχημο', $snap, 'the moderator sees what was reported');
    check_same('Τίποτα', ReportService::preview('comment', $c)['text'], 'and the text as it is now');

    AccountDeletionService::purgeContent($author);
    check_same(null, Database::fetchValue("SELECT content_snapshot FROM user_reports WHERE target_type = 'comment' AND target_id = :c", ['c' => $c]));
});

T::test('ping chat: the sender deletes their own message, others learn it through deleted_ids', function () {
    $host = make_user('owh');
    $buddy = make_user('owi');
    $quiet = make_user('owj');
    foreach ([$buddy, $quiet] as $u) {
        GraphService::follow($host, $u);
        GraphService::follow($u, $host);
    }
    $ping = PingService::create($host, ['message' => 'Βόλτα στο λιμάνι;', 'area_label' => 'Λιμάνι'])['id'];
    PingService::respond($buddy, $ping, 'in');
    $mine = PingService::postMessage($buddy, $ping, ['body' => 'Έρχομαι σε δέκα'])['id'];
    $theirs = PingService::postMessage($host, $ping, ['body' => 'Τέλεια'])['id'];

    check_same(404, ow_status(fn () => PingService::deleteMessage($host, $ping, $mine)), 'the host cannot delete another\'s message');
    check_same(403, ow_status(fn () => PingService::deleteMessage($quiet, $ping, $mine)), 'a buddy outside the chat cannot');
    check_same(404, ow_status(fn () => PingService::deleteMessage($buddy, $ping + 1000000, $mine)));

    ReportService::create($host, ['target_type' => 'ping_message', 'target_id' => $mine, 'reason' => 'spam']);
    PingService::deleteMessage($buddy, $ping, $mine);
    check_same(404, ow_status(fn () => PingService::deleteMessage($buddy, $ping, $mine)), 'once');
    check_same('', Database::fetchValue('SELECT body FROM walk_ping_messages WHERE id = :id', ['id' => $mine]), 'the text is wiped');
    check_same('Έρχομαι σε δέκα', Database::fetchValue(
        "SELECT content_snapshot FROM user_reports WHERE target_type = 'ping_message' AND target_id = :m",
        ['m' => $mine]
    ), 'a report made before keeps it');

    [$all, $meta] = PingService::messagesWithMeta($host, $ping, 0);
    check_same([$theirs], array_column($all, 'id'), 'gone for everyone');
    check_same([], $meta['deleted_ids'], 'nothing to remove on a first load');
    [$new, $meta] = PingService::messagesWithMeta($host, $ping, $theirs);
    check_same([], $new);
    check_same([$mine], $meta['deleted_ids'], 'an open screen learns which message to remove');

    // Past the read grace the chat is gone, and so is deleting.
    $last = PingService::postMessage($buddy, $ping, ['body' => 'Καλή βόλτα'])['id'];
    Database::execute('UPDATE walk_pings SET expires_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE id = :p', ['p' => $ping]);
    check_same(404, ow_status(fn () => PingService::deleteMessage($buddy, $ping, $last)));
});
