<?php

declare(strict_types=1);

/* Phase 3 pure functions: the event visibility fragment, FCM message shape, Greek walk dates. */

use Cityrova\Modules\Event\EventVisibility;
use Cityrova\Modules\Push\PushService;
use Cityrova\Support\Dates;

T::test('event visibility: every placeholder has exactly one parameter', function () {
    [$sql, $params] = EventVisibility::where(42, 'w', 'zz');
    preg_match_all('/:zz\d+/', $sql, $m);
    $placeholders = $m[0];
    check_same(count($placeholders), count(array_unique($placeholders)), 'placeholders are unique (native prepares)');
    sort($placeholders);
    $keys = array_map(static fn ($k) => ':' . $k, array_keys($params));
    sort($keys);
    check_same($keys, $placeholders);
    check(array_unique(array_values($params)) === [42], 'all bound to the viewer');
    check(str_contains($sql, "w.status <> 'removed'"), 'alias applied');
});

T::test('push: FCM v1 message shape, with and without a collapse key', function () {
    $m = PushService::message('tok', 'CITYROVA', 'Γεια', ['a' => '1'], null);
    check_same(['token', 'notification', 'android', 'data'], array_keys($m));
    check_same('HIGH', $m['android']['priority']);
    check(!isset($m['android']['collapse_key']) && !isset($m['android']['notification']['tag']), 'no collapse without a key');
    $c = PushService::message('tok', 'CITYROVA', 'Γεια', [], 'event-9-chat');
    check_same('event-9-chat', $c['android']['collapse_key']);
    check_same('event-9-chat', $c['android']['notification']['tag']);
    check(!isset($c['data']), 'no empty data object');
});

T::test('dates: walk times in Athens time with Greek day and month', function () {
    // 10 May 2026 05:00 UTC is Sunday 08:00 in Athens (summer time, UTC+3).
    $full = Dates::full('2026-05-10T05:00:00+00:00');
    check(str_starts_with($full, 'Κυριακή 10 Μαΐ'), $full);
    check(str_ends_with($full, ', 08:00'), $full);
    check_same('Πέμπτη', Dates::dayName('2026-01-01T12:00:00+00:00'));
    check_same('Ιαν', Dates::monthName('2026-01-01T12:00:00+00:00'));
});
