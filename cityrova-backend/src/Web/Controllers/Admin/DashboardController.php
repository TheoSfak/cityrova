<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Admin\RoleService;

final class DashboardController
{
    public function index(Request $request): Response
    {
        $admin = $request->attributes['admin'];
        $roles = $admin['roles'] ?? [];

        $users = Database::fetch(
            "SELECT
                SUM(status <> 'deleted') AS total,
                SUM(status = 'active') AS active,
                SUM(status = 'suspended') AS suspended,
                SUM(status = 'pending_deletion') AS pending_deletion,
                SUM(status <> 'deleted' AND created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) AS new_7d,
                SUM(status <> 'deleted' AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY) AS new_24h,
                SUM(status <> 'deleted' AND email_verified_at IS NULL) AS unverified
             FROM users"
        ) ?? [];

        $walks = Database::fetch(
            "SELECT
                SUM(status = 'completed' AND validation_status = 'valid') AS valid_total,
                SUM(status = 'completed' AND validation_status = 'valid' AND started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) AS valid_7d,
                COALESCE(SUM(CASE WHEN status = 'completed' AND validation_status = 'valid' THEN distance_meters ELSE 0 END), 0) AS meters_total,
                COALESCE(SUM(CASE WHEN status = 'completed' AND validation_status = 'valid' AND started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY THEN distance_meters ELSE 0 END), 0) AS meters_7d,
                SUM(status IN ('recording', 'paused')) AS live_now,
                SUM(validation_status = 'suspicious') AS suspicious
             FROM walking_sessions"
        ) ?? [];

        $community = Database::fetch(
            "SELECT
                (SELECT COUNT(*) FROM posts WHERE deleted_at IS NULL AND moderation_status <> 'removed' AND created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) AS posts_7d,
                (SELECT COUNT(*) FROM walking_clubs WHERE status = 'active') AS clubs_active,
                (SELECT COUNT(*) FROM walk_events WHERE status = 'scheduled' AND starts_at >= UTC_TIMESTAMP()) AS events_upcoming,
                (SELECT COUNT(*) FROM tours WHERE status = 'published' AND moderation_status = 'visible') AS tours_published,
                (SELECT COUNT(*) FROM challenges WHERE status = 'active' AND ends_at >= UTC_TIMESTAMP()) AS challenges_active"
        ) ?? [];

        $ops = Database::fetch(
            "SELECT
                (SELECT COUNT(*) FROM jobs WHERE failed_at IS NULL) AS jobs_queued,
                (SELECT COUNT(*) FROM jobs WHERE failed_at IS NOT NULL) AS jobs_failed,
                (SELECT COUNT(DISTINCT target_type, target_id) FROM user_reports WHERE status = 'open') AS reports_open,
                (SELECT COUNT(*) FROM merchants WHERE status = 'active') AS merchants_active,
                (SELECT COUNT(*) FROM merchants WHERE status = 'lead') AS merchant_leads,
                (SELECT COUNT(*) FROM merchant_offers WHERE status = 'pending') AS offers_pending,
                (SELECT COUNT(*) FROM user_coupons) AS coupons_issued,
                (SELECT COUNT(*) FROM user_coupons WHERE redeemed_at IS NOT NULL) AS coupons_redeemed,
                (SELECT COUNT(*) FROM guide_applications WHERE status = 'pending') AS guide_apps_pending"
        ) ?? [];

        $byCity = Database::fetchAll(
            "SELECT c.id, c.name,
                    COUNT(DISTINCT p.user_id) AS members,
                    (SELECT COUNT(*) FROM walking_clubs k WHERE k.city_id = c.id AND k.status = 'active') AS clubs,
                    (SELECT COUNT(*) FROM curated_routes cr JOIN walking_routes r ON r.id = cr.route_id WHERE r.city_id = c.id AND cr.status = 'published') AS curated
             FROM cities c
             LEFT JOIN user_profiles p ON p.city_id = c.id
             WHERE c.is_active = 1
             GROUP BY c.id, c.name
             ORDER BY members DESC, c.name
             LIMIT 10"
        );

        $walkTrend = self::dailySeries(
            "SELECT DATE(started_at) AS d, COUNT(*) AS n
             FROM walking_sessions
             WHERE status = 'completed' AND validation_status = 'valid' AND started_at >= UTC_DATE() - INTERVAL 6 DAY
             GROUP BY DATE(started_at)"
        );
        $userTrend = self::dailySeries(
            "SELECT DATE(created_at) AS d, COUNT(*) AS n
             FROM users
             WHERE status <> 'deleted' AND created_at >= UTC_DATE() - INTERVAL 6 DAY
             GROUP BY DATE(created_at)"
        );

        $funnelRaw = Database::fetch(
            "SELECT
                SUM(u.status <> 'deleted') AS registered,
                SUM(u.status <> 'deleted' AND u.email_verified_at IS NOT NULL) AS verified,
                SUM(u.status <> 'deleted' AND EXISTS (SELECT 1 FROM walking_sessions ws WHERE ws.user_id = u.id AND ws.status = 'completed' AND ws.validation_status = 'valid')) AS walked_1,
                SUM(u.status <> 'deleted' AND (SELECT COUNT(*) FROM walking_sessions ws WHERE ws.user_id = u.id AND ws.status = 'completed' AND ws.validation_status = 'valid') >= 2) AS walked_2,
                SUM(u.status <> 'deleted' AND EXISTS (SELECT 1 FROM walking_club_members m WHERE m.user_id = u.id AND m.status = 'active')) AS joined_club
             FROM users u"
        ) ?? [];
        $reg = max(1, (int) ($funnelRaw['registered'] ?? 0));
        $funnel = [
            ['label' => 'Εγγεγραμμένοι', 'count' => (int) ($funnelRaw['registered'] ?? 0)],
            ['label' => 'Επιβεβαιωμένο email', 'count' => (int) ($funnelRaw['verified'] ?? 0)],
            ['label' => '1+ έγκυρη βόλτα', 'count' => (int) ($funnelRaw['walked_1'] ?? 0)],
            ['label' => '2+ έγκυρες βόλτες', 'count' => (int) ($funnelRaw['walked_2'] ?? 0)],
            ['label' => 'Μέλος σε club', 'count' => (int) ($funnelRaw['joined_club'] ?? 0)],
        ];
        foreach ($funnel as &$step) {
            $step['pct'] = ($funnelRaw['registered'] ?? 0) > 0 ? (int) round(($step['count'] / $reg) * 100) : 0;
        }
        unset($step);

        return Response::html(View::render('admin/dashboard', [
            'title' => __('admin.dashboard'),
            'admin' => $admin,
            'can' => static fn (string $perm): bool => RoleService::can($roles, $perm),
            'users' => array_map('intval', $users),
            'walks' => array_map('intval', $walks),
            'community' => array_map('intval', $community),
            'ops' => array_map('intval', $ops),
            'byCity' => $byCity,
            'walkTrend' => $walkTrend,
            'userTrend' => $userTrend,
            'funnel' => $funnel,
            'recent' => AuditLog::latest(10),
            'nav' => 'dashboard',
        ], 'layouts/admin'));
    }

    /** @return list<array{day:string, label:string, count:int, pct:int}> */
    private static function dailySeries(string $sql): array
    {
        $rows = Database::fetchAll($sql);
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['d']] = (int) $r['n'];
        }
        $days = [];
        $max = 1;
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        for ($i = 6; $i >= 0; $i--) {
            $d = $today->modify("-{$i} days");
            $key = $d->format('Y-m-d');
            $count = $map[$key] ?? 0;
            if ($count > $max) {
                $max = $count;
            }
            $days[] = ['day' => $key, 'label' => $d->format('d/m'), 'count' => $count];
        }
        foreach ($days as &$item) {
            $item['pct'] = (int) round(($item['count'] / $max) * 100);
        }
        return $days;
    }
}
