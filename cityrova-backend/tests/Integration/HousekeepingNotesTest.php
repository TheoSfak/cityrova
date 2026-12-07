<?php

declare(strict_types=1);

/*
 * Phase 10 step 3 against the development database: old notifications are deleted by housekeeping (read ones after
 * 90 days, unread ones after 180, in batches), and the account states the deletion date before anyone confirms.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\User\UserService;
use Cityrova\Workers\Worker;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A notification for $user, $days old, read or not; returns its id. */
function hk_note(int $user, int $days, bool $read): int
{
    return Database::insert(
        "INSERT INTO notifications (user_id, event_type, payload_json, created_at, read_at)
         VALUES (:u, 'new_follower', '{}', UTC_TIMESTAMP() - INTERVAL :d DAY, :r)",
        ['u' => $user, 'd' => $days, 'r' => $read ? gmdate('Y-m-d H:i:s', time() - $days * 86400 + 60) : null]
    );
}

T::test('notifications: read ones go after 90 days, unread after 180, the rest stay', function () {
    $u = make_user('hka');
    $keep = [hk_note($u, 1, true), hk_note($u, 89, true), hk_note($u, 100, false), hk_note($u, 179, false)];
    $gone = [hk_note($u, 91, true), hk_note($u, 181, false), hk_note($u, 400, true)];
    Worker::housekeeping();
    $left = array_map('intval', array_column(Database::fetchAll('SELECT id FROM notifications WHERE user_id = :u ORDER BY id', ['u' => $u]), 'id'));
    check_same($keep, $left);
    check_same(2, NotificationService::unreadCount($u), 'the unread count follows');
    check(!array_intersect($gone, $left));
});

T::test('notifications: a large backlog is deleted in batches within one sweep', function () {
    $u = make_user('hkb');
    for ($i = 0; $i < 7; $i++) {
        hk_note($u, 200, false);
    }
    $kept = hk_note($u, 2, false);
    check(NotificationService::housekeeping(3) >= 7, 'every old one counted');
    check_same([$kept], array_map('intval', array_column(Database::fetchAll('SELECT id FROM notifications WHERE user_id = :u', ['u' => $u]), 'id')));
});

T::test('account: the deletion date is known before the person confirms', function () {
    $u = make_user('hkc');
    $me = UserService::me($u);
    $days = (int) config('auth.deletion_grace_days', 14);
    check_same($days, $me['deletion_grace_days']);
    check_same(gmdate('Y-m-d', time() + $days * 86400), $me['deletion_date_if_requested']);
    check_same(null, $me['deletion_scheduled_for']);
    $when = AccountDeletionService::schedule($u, 'app', $u, '127.0.0.1');
    check_same($me['deletion_date_if_requested'], substr($when, 0, 10), 'the date said is the date set');
});
