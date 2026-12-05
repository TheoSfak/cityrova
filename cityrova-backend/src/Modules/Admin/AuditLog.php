<?php

declare(strict_types=1);

namespace Cityrova\Modules\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Logger;

/** Append-only audit trail for security-relevant and moderation actions. */
final class AuditLog
{
    public static function record(
        ?int $actorUserId,
        string $action,
        ?string $targetType = null,
        ?int $targetId = null,
        array $metadata = [],
        ?string $ip = null,
    ): void {
        Database::insert(
            'INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
             VALUES (:a, :ac, :tt, :ti, :m, :ip, UTC_TIMESTAMP())',
            [
                'a' => $actorUserId,
                'ac' => $action,
                'tt' => $targetType,
                'ti' => $targetId,
                'm' => $metadata ? json_encode(Logger::scrub($metadata), JSON_UNESCAPED_UNICODE) : null,
                'ip' => $ip,
            ]
        );
    }

    public static function latest(int $limit = 50, int $offset = 0, ?string $action = null): array
    {
        $where = $action !== null && $action !== '' ? 'WHERE l.action = :action' : '';
        $params = ['lim' => $limit, 'off' => $offset];
        if ($where) {
            $params['action'] = $action;
        }
        return Database::fetchAll(
            "SELECT l.*, p.username AS actor_username
             FROM audit_logs l LEFT JOIN user_profiles p ON p.user_id = l.actor_user_id
             {$where} ORDER BY l.id DESC LIMIT :lim OFFSET :off",
            $params
        );
    }
}
