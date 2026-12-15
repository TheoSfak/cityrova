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

    public static function latest(
        int $limit = 50,
        int $offset = 0,
        ?string $action = null,
        ?string $targetType = null,
        ?string $actor = null,
        ?int $targetId = null,
    ): array {
        $clauses = [];
        $params = ['lim' => $limit, 'off' => $offset];
        if ($action !== null && $action !== '') {
            $clauses[] = 'l.action LIKE :action';
            $params['action'] = '%' . addcslashes($action, '%_\\') . '%';
        }
        if ($targetType !== null && $targetType !== '') {
            $clauses[] = 'l.target_type = :tt';
            $params['tt'] = $targetType;
        }
        if ($targetId !== null && $targetId > 0) {
            $clauses[] = 'l.target_id = :tid';
            $params['tid'] = $targetId;
        }
        if ($actor !== null && $actor !== '') {
            $clean = ltrim($actor, '@#');
            if (ctype_digit($clean)) {
                $clauses[] = 'l.actor_user_id = :aid';
                $params['aid'] = (int) $clean;
            } else {
                $clauses[] = 'p.username LIKE :au';
                $params['au'] = '%' . addcslashes($clean, '%_\\') . '%';
            }
        }
        $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
        return Database::fetchAll(
            "SELECT l.*, p.username AS actor_username
             FROM audit_logs l LEFT JOIN user_profiles p ON p.user_id = l.actor_user_id
             {$where} ORDER BY l.id DESC LIMIT :lim OFFSET :off",
            $params
        );
    }
}
