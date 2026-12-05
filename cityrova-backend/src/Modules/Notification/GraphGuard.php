<?php

declare(strict_types=1);

namespace Cityrova\Modules\Notification;

use Cityrova\Core\Database;

/** Tiny block check shared by notifications (avoids a dependency cycle with GraphService). */
final class GraphGuard
{
    public static function blockedEither(int $a, int $b): bool
    {
        return (bool) Database::fetchValue(
            'SELECT 1 FROM user_blocks
             WHERE (blocker_user_id = :a AND blocked_user_id = :b) OR (blocker_user_id = :b2 AND blocked_user_id = :a2) LIMIT 1',
            ['a' => $a, 'b' => $b, 'b2' => $b, 'a2' => $a]
        );
    }
}
