<?php

declare(strict_types=1);

namespace Cityrova\Modules\Admin;

use Cityrova\Core\Database;

/**
 * Live operational counters shown in the admin sidebar and dashboard alerts.
 */
final class AdminNav
{
    /** @param list<string> $roles */
    public static function badges(array $roles): array
    {
        $badges = [
            'reports_open' => 0,
            'jobs_failed' => 0,
            'merchants_attention' => 0,
            'walks_suspicious' => 0,
        ];
        try {
            if (RoleService::can($roles, 'moderation.manage')) {
                $badges['reports_open'] = (int) Database::fetchValue(
                    "SELECT COUNT(DISTINCT target_type, target_id) FROM user_reports WHERE status = 'open'"
                );
            }
            if (RoleService::can($roles, 'jobs.manage')) {
                $badges['jobs_failed'] = (int) Database::fetchValue(
                    'SELECT COUNT(*) FROM jobs WHERE failed_at IS NOT NULL'
                );
            }
            if (RoleService::can($roles, 'merchants.manage')) {
                $leads = (int) Database::fetchValue("SELECT COUNT(*) FROM merchants WHERE status = 'lead'");
                $pendingOffers = (int) Database::fetchValue("SELECT COUNT(*) FROM merchant_offers WHERE status = 'pending'");
                $badges['merchants_attention'] = $leads + $pendingOffers;
            }
            if (RoleService::can($roles, 'users.manage')) {
                $badges['walks_suspicious'] = (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM walking_sessions WHERE validation_status = 'suspicious'"
                );
            }
        } catch (\Throwable) {
            // Keep shell resilient if a migration hasn't run yet.
        }
        return $badges;
    }
}
