<?php

declare(strict_types=1);

namespace Cityrova\Modules\Admin;

use Cityrova\Core\Database;

/**
 * RBAC for the admin panel.
 *   super_admin: everything, including role management
 *   admin:       users, content, jobs
 *   moderator:   reports and moderation queue (Phase 2+), read-only users
 */
final class RoleService
{
    public const ROLES = ['super_admin', 'admin', 'moderator'];

    private const PERMISSIONS = [
        'admin.access' => ['super_admin', 'admin', 'moderator'],
        'users.view' => ['super_admin', 'admin', 'moderator'],
        'users.manage' => ['super_admin', 'admin'],
        'roles.manage' => ['super_admin'],
        'audit.view' => ['super_admin', 'admin'],
        'jobs.manage' => ['super_admin', 'admin'],
        'moderation.manage' => ['super_admin', 'admin', 'moderator'],
        'routes.curate' => ['super_admin', 'admin'],
        'challenges.manage' => ['super_admin', 'admin'],
        'merchants.manage' => ['super_admin', 'admin'],
        'clubs.manage' => ['super_admin', 'admin'], // deleting a club for good, with a reason
        'settings.manage' => ['super_admin'], // holds the SMTP password
    ];

    /** @return list<string> */
    public static function rolesFor(int $userId): array
    {
        return array_column(
            Database::fetchAll('SELECT role FROM user_roles WHERE user_id = :u ORDER BY role', ['u' => $userId]),
            'role'
        );
    }

    /** @param list<string> $roles */
    public static function can(array $roles, string $permission): bool
    {
        return (bool) array_intersect($roles, self::PERMISSIONS[$permission] ?? []);
    }

    public static function grant(int $userId, string $role, ?int $grantedBy): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('Unknown role');
        }
        Database::execute(
            'INSERT IGNORE INTO user_roles (user_id, role, granted_by, created_at) VALUES (:u, :r, :g, UTC_TIMESTAMP())',
            ['u' => $userId, 'r' => $role, 'g' => $grantedBy]
        );
    }

    public static function revoke(int $userId, string $role): void
    {
        Database::execute('DELETE FROM user_roles WHERE user_id = :u AND role = :r', ['u' => $userId, 'r' => $role]);
    }

    public static function countWithRole(string $role): int
    {
        return (int) Database::fetchValue('SELECT COUNT(*) FROM user_roles r JOIN users u ON u.id = r.user_id
            WHERE r.role = :r AND u.status = \'active\'', ['r' => $role]);
    }
}
