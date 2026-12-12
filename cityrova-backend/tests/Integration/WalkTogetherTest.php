<?php

declare(strict_types=1);

/*
 * Walk together, earn more: detected automatically from the two tracks' own GPS points, nobody tags
 * anyone. A buddy's walk that overlapped in time and stayed within 50 m for 10+ minutes earns both a
 * bonus, once; too far apart, too briefly close, or not Walking Buddies earns nothing. The shared card
 * is visible only to the two of them. A block removes it (points already earned are kept).
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\TogetherService as WT;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

const WT_LAT = 35.3300;
const WT_LNG = 25.1000;
/** Steps 4 s apart, 5 m apart: a steady, unremarkable walking pace (1.25 m/s). */
const WT_STEP_SECONDS = 4.0;
const WT_STEP_METRES = 5.0;

function wt_lng(float $metres): float
{
    return WT_LNG + $metres / (111195.08 * cos(deg2rad(WT_LAT)));
}

function wt_iso(float $ts): string
{
    return gmdate('Y-m-d\TH:i:s', (int) floor($ts)) . '.000Z';
}

/** A validated walk moving steadily east, shifted $sidewaysMetres away from the "main" track. */
function wt_walk(int $userId, float $t0, int $steps, float $sidewaysMetres = 0.0): int
{
    [$s] = WalkSessionService::start($userId, [
        'client_session_id' => 'e2e-wt-' . bin2hex(random_bytes(6)), 'started_at' => wt_iso($t0 - 2),
    ]);
    $sessionId = (int) $s['id'];
    $points = [];
    foreach (range(0, $steps) as $i) {
        $points[] = [
            'client_point_id' => 'wt' . $sessionId . '-' . $i,
            'lat' => WT_LAT, 'lng' => wt_lng($i * WT_STEP_METRES + $sidewaysMetres),
            'recorded_at' => wt_iso($t0 + $i * WT_STEP_SECONDS), 'accuracy' => 5, 'sequence_number' => $i,
        ];
    }
    WalkSessionService::addPoints($userId, $sessionId, ['points' => $points, 'live_distance_meters' => (int) ($steps * WT_STEP_METRES)]);
    WalkSessionService::finish($userId, $sessionId, [
        'point_count' => count($points), 'finished_at' => wt_iso($t0 + $steps * WT_STEP_SECONDS + 1),
    ]);
    WalkProcessor::process($sessionId);
    return $sessionId;
}

function wt_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

try {
    T::test('walk together: buddies whose tracks stayed within 50 m for 10+ minutes both get the bonus, once', function () {
        $a = make_user('wta');
        $b = make_user('wtb');
        wt_buddies($a, $b);
        $t0 = (float) (time() - 4000);
        $steps = 170; // 170 * 4s = 680s, comfortably over the 10-minute floor
        $sa = wt_walk($a, $t0, $steps, 0.0);
        $sb = wt_walk($b, $t0, $steps, 20.0); // a steady 20 m to the side: within the 50 m band throughout

        check_same('valid', Database::fetchValue('SELECT validation_status FROM walking_sessions WHERE id = :s', ['s' => $sa]));
        $mine = WT::forSession($a, $sa);
        check_same(1, count($mine));
        check_same($b, $mine[0]['buddy']['id']);
        check($mine[0]['together_seconds'] >= WT::MIN_TOGETHER_S, 'at least ten minutes together');
        check($mine[0]['together_meters'] > 0, 'some distance recorded for the shared card');

        $theirs = WT::forSession($b, $sb);
        check_same(1, count($theirs));
        check_same($a, $theirs[0]['buddy']['id']);
        check_same($mine[0]['id'], $theirs[0]['id'], 'the same shared card, from the other side');

        // Both got the points, once, however many times detection might run again.
        check_same(15, (int) Database::fetchValue(
            "SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = 'walk_together'", ['u' => $a]
        ));
        WT::detect($sa);
        check_same(1, count(WT::forSession($a, $sa)), 'detection again finds nothing new');
        check_same(15, (int) Database::fetchValue(
            "SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = 'walk_together'", ['u' => $b]
        ));

        // A third person, who does not own this walk, cannot read its shared card.
        $c = make_user('wtc');
        check_throws(fn () => WT::forSession($c, $sa), \Cityrova\Core\Http\HttpException::class, 'not the owner');

        // A block between them takes the shared card away; the points already earned are kept.
        GraphService::block($a, $b);
        check_same(0, count(WT::forSession($a, $sa)));
        check_same(15, (int) Database::fetchValue(
            "SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = 'walk_together'", ['u' => $a]
        ));
    });

    T::test('walk together: not close enough, not long enough, or not buddies earns nothing', function () {
        $a = make_user('wtd');
        $b = make_user('wte');
        $c = make_user('wtf');
        wt_buddies($a, $b);
        // Not a buddy with $c: even the same path, same time, earns nothing.
        $t0 = (float) (time() - 60000);
        $sa = wt_walk($a, $t0, 170, 0.0);
        wt_walk($c, $t0, 170, 0.0);
        check_same(0, count(WT::forSession($a, $sa)));

        // A buddy, but 200 m away throughout: too far.
        $sd = wt_walk($a, $t0 + 10000, 170, 0.0);
        wt_walk($b, $t0 + 10000, 170, 200.0);
        check_same(0, count(WT::forSession($a, $sd)));

        // A buddy, close, but for under 10 minutes.
        $se = wt_walk($a, $t0 + 20000, 80, 0.0); // 80 * 4s = 320s, under the floor
        wt_walk($b, $t0 + 20000, 80, 20.0);
        check_same(0, count(WT::forSession($a, $se)));
    });
} finally {
    cleanup_test_users();
}
