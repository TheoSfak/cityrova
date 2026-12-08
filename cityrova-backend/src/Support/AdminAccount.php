<?php

declare(strict_types=1);

namespace Cityrova\Support;

use Cityrova\Core\Database;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\User\UserService;

/** Creates (or resets) an admin account from the command line: bin/console.php admin:create and bin/install.php. */
final class AdminAccount
{
    /**
     * @return int the user id
     * @throws \InvalidArgumentException with a message for the person at the terminal
     */
    public static function create(string $email, string $password, string $role, string $name): int
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid email');
        }
        if (strlen($password) < (int) config('auth.password_min', 10)) {
            throw new \InvalidArgumentException('Password too short: at least ' . (int) config('auth.password_min', 10) . ' characters');
        }
        $user = UserService::findByEmail($email);
        if ($user) {
            $userId = (int) $user['id'];
            Database::execute(
                'UPDATE users SET password_hash = :h, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()), status = \'active\' WHERE id = :id',
                ['h' => AuthService::hashPassword($password), 'id' => $userId]
            );
        } else {
            $userId = UserService::create([
                'email' => $email,
                'password_hash' => AuthService::hashPassword($password),
                'username' => UserService::generateUsername($name),
                'display_name' => $name,
                'date_of_birth' => null,
                'email_verified' => true,
            ]);
        }
        RoleService::grant($userId, $role, null);
        AuditLog::record(null, 'admin.role_granted_cli', 'user', $userId, ['role' => $role]);
        return $userId;
    }
}
