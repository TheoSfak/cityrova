<?php

declare(strict_types=1);

namespace Cityrova\Modules\Account;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Modules\Settings\SettingsStore;

/**
 * Community creation & leadership eligibility gates.
 * Admins, verified guides and admin-trusted creators bypass walk/social thresholds.
 * Minimums can be tuned live from /admin/settings without an app release.
 */
final class EligibilityService
{
    public const DEFAULTS = [
        'gate_event_private_walks' => 1,
        'gate_event_public_walks' => 3,
        'gate_club_walks' => 5,
        'gate_guide_walks' => 10,
        'gate_guide_routes' => 1,
    ];

    /** @return array<string, int> */
    public static function thresholds(): array
    {
        $ops = SettingsStore::all('ops.');
        $out = [];
        foreach (self::DEFAULTS as $k => $def) {
            $raw = $ops['ops.' . $k] ?? null;
            $out[$k] = $raw !== null && is_numeric($raw) ? max(0, (int) $raw) : $def;
        }
        return $out;
    }

    /** Computes raw progress and eligibility checklists for events, clubs and guide applications. */
    public static function summary(int $userId): array
    {
        $t = self::thresholds();
        $row = Database::fetch(
            "SELECT u.email_verified_at, p.city_id, p.guide_since, p.creator_trusted_at,
                    EXISTS (SELECT 1 FROM user_roles r WHERE r.user_id = u.id) AS is_admin,
                    (SELECT COUNT(*) FROM walking_sessions ws WHERE ws.user_id = u.id AND ws.status = 'completed' AND ws.validation_status = 'valid') AS valid_walks,
                    COALESCE((SELECT SUM(ws.distance_meters) FROM walking_sessions ws WHERE ws.user_id = u.id AND ws.status = 'completed' AND ws.validation_status = 'valid'), 0) AS total_meters,
                    (SELECT COUNT(*) FROM planned_routes pr WHERE pr.user_id = u.id) AS planned_routes,
                    EXISTS (SELECT 1 FROM user_achievements ua WHERE ua.user_id = u.id AND ua.code IN ('first_co_walk','together_first','first_group_walk')) AS has_social,
                    EXISTS (SELECT 1 FROM user_achievements ua WHERE ua.user_id = u.id AND ua.code = 'first_hosted') AS has_hosted
             FROM users u
             JOIN user_profiles p ON p.user_id = u.id
             WHERE u.id = :u",
            ['u' => $userId]
        );
        if (!$row) {
            throw HttpException::unauthorized();
        }
        $app = Database::fetch(
            'SELECT id, status, review_note, created_at, reviewed_at FROM guide_applications WHERE user_id = :u ORDER BY id DESC LIMIT 1',
            ['u' => $userId]
        );

        $emailVerified = $row['email_verified_at'] !== null;
        $hasCity = $row['city_id'] !== null;
        $validWalks = (int) $row['valid_walks'];
        $totalKm = round(((int) $row['total_meters']) / 1000, 1);
        $plannedRoutes = (int) $row['planned_routes'];
        $hasSocial = (bool) $row['has_social'];
        $hasHosted = (bool) $row['has_hosted'];
        $isGuide = $row['guide_since'] !== null;
        $trusted = $isGuide || $row['creator_trusted_at'] !== null || !empty($row['is_admin']);

        $eventPrivateWalkOk = $trusted || $validWalks >= $t['gate_event_private_walks'];
        $eventPublicActivityOk = $trusted || $validWalks >= $t['gate_event_public_walks'] || $totalKm >= 10.0 || $hasSocial;
        $clubWalkOk = $trusted || $validWalks >= $t['gate_club_walks'] || $totalKm >= 10.0;
        $clubSocialOk = $trusted || $hasSocial;
        $guideWalkOk = $trusted || $validWalks >= $t['gate_guide_walks'] || $totalKm >= 50.0;
        $guideSocialOk = $trusted || $hasSocial || $hasHosted;
        $guideRouteOk = $trusted || $plannedRoutes >= $t['gate_guide_routes'];

        $accountOk = $emailVerified && $hasCity;

        return [
            'trusted' => $trusted,
            'progress' => [
                'email_verified' => $emailVerified,
                'has_city' => $hasCity,
                'valid_walks' => $validWalks,
                'total_km' => $totalKm,
                'has_social_walk' => $hasSocial,
                'has_hosted_walk' => $hasHosted,
                'planned_routes' => $plannedRoutes,
            ],
            'event_private' => [
                'eligible' => $trusted || ($emailVerified && $eventPrivateWalkOk),
                'checks' => [
                    ['key' => 'email_verified', 'met' => $emailVerified, 'need' => 1, 'have' => $emailVerified ? 1 : 0],
                    ['key' => 'valid_walks', 'met' => $eventPrivateWalkOk, 'need' => $t['gate_event_private_walks'], 'have' => $validWalks],
                ],
            ],
            'event_public' => [
                'eligible' => $trusted || ($accountOk && $eventPublicActivityOk),
                'checks' => [
                    ['key' => 'email_verified', 'met' => $emailVerified, 'need' => 1, 'have' => $emailVerified ? 1 : 0],
                    ['key' => 'city', 'met' => $hasCity, 'need' => 1, 'have' => $hasCity ? 1 : 0],
                    ['key' => 'walks_or_buddy', 'met' => $eventPublicActivityOk, 'need' => $t['gate_event_public_walks'], 'have' => $validWalks, 'has_social' => $hasSocial],
                ],
            ],
            'club' => [
                'eligible' => $trusted || ($accountOk && $clubWalkOk && $clubSocialOk),
                'checks' => [
                    ['key' => 'email_verified', 'met' => $emailVerified, 'need' => 1, 'have' => $emailVerified ? 1 : 0],
                    ['key' => 'city', 'met' => $hasCity, 'need' => 1, 'have' => $hasCity ? 1 : 0],
                    ['key' => 'valid_walks', 'met' => $clubWalkOk, 'need' => $t['gate_club_walks'], 'have' => $validWalks],
                    ['key' => 'social_walk', 'met' => $clubSocialOk, 'need' => 1, 'have' => $hasSocial ? 1 : 0],
                ],
            ],
            'guide' => [
                'is_guide' => $isGuide,
                'eligible' => !$isGuide && ($trusted || ($accountOk && $guideWalkOk && $guideSocialOk && $guideRouteOk)),
                'application' => $app ? [
                    'id' => (int) $app['id'],
                    'status' => $app['status'],
                    'review_note' => $app['review_note'],
                    'created_at' => iso8601($app['created_at']),
                    'reviewed_at' => $app['reviewed_at'] ? iso8601($app['reviewed_at']) : null,
                ] : null,
                'checks' => [
                    ['key' => 'email_verified', 'met' => $emailVerified, 'need' => 1, 'have' => $emailVerified ? 1 : 0],
                    ['key' => 'city', 'met' => $hasCity, 'need' => 1, 'have' => $hasCity ? 1 : 0],
                    ['key' => 'valid_walks', 'met' => $guideWalkOk, 'need' => $t['gate_guide_walks'], 'have' => $validWalks],
                    ['key' => 'social_or_host', 'met' => $guideSocialOk, 'need' => 1, 'have' => ($hasSocial || $hasHosted) ? 1 : 0],
                    ['key' => 'planned_routes', 'met' => $guideRouteOk, 'need' => $t['gate_guide_routes'], 'have' => $plannedRoutes],
                ],
            ],
        ];
    }

    public static function requireForEvent(int $userId, string $visibility): void
    {
        $sum = self::summary($userId);
        $gate = $visibility === 'private' ? $sum['event_private'] : $sum['event_public'];
        if (!$gate['eligible']) {
            throw new HttpException(403, 'ELIGIBILITY_REQUIRED', __('eligibility.event_locked', [
                'n' => $visibility === 'private' ? self::thresholds()['gate_event_private_walks'] : self::thresholds()['gate_event_public_walks'],
            ]));
        }
    }

    public static function requireForClub(int $userId): void
    {
        $sum = self::summary($userId);
        if (!$sum['club']['eligible']) {
            throw new HttpException(403, 'ELIGIBILITY_REQUIRED', __('eligibility.club_locked', [
                'n' => self::thresholds()['gate_club_walks'],
            ]));
        }
    }

    public static function requireForGuide(int $userId): void
    {
        $sum = self::summary($userId);
        if (!empty($sum['guide']['is_guide'])) {
            throw new HttpException(409, 'ALREADY_GUIDE', __('eligibility.already_guide'));
        }
        if (!$sum['guide']['eligible']) {
            throw new HttpException(403, 'ELIGIBILITY_REQUIRED', __('eligibility.guide_locked', [
                'n' => self::thresholds()['gate_guide_walks'],
            ]));
        }
    }
}
