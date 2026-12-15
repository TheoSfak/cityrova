<?php

declare(strict_types=1);

namespace Cityrova\Modules\Auth;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Logger;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Mail\Mailer;
use Cityrova\Modules\User\UserService;

/**
 * Registration, login, Google Sign-In, password reset and email verification.
 * Enumeration-safe: register / forgot-password / resend-verification answer identically
 * whether or not an account exists; login failures share one generic error.
 */
final class AuthService
{
    /** A precomputed Argon2id hash used to equalise timing when the email does not exist. */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$Y2s0UkhoR0kvTnZkOVRPQw$g99XQCHmrY2e0/f7vU5sQwigEAIL5T3PoYcefMwGeQU';

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function passwordRules(): array
    {
        return ['required', 'string', 'min:' . (int) config('auth.password_min', 10), 'max:128'];
    }

    /**
     * Email/password registration. Always returns normally (202 semantics) unless input is invalid,
     * so the response does not reveal whether the email is already registered.
     */
    public static function register(array $input, string $ip, string $source = 'app'): void
    {
        if ((\Cityrova\Modules\Settings\SettingsStore::all('ops.')['ops.registration_enabled'] ?? '1') === '0') {
            throw new HttpException(503, 'REGISTRATION_DISABLED', 'Οι νέες εγγραφές είναι προσωρινά απενεργοποιημένες.');
        }
        RateLimiter::enforce('register:ip:' . $ip, 10, 3600);

        $data = Validator::validate($input, [
            'email' => 'required|email',
            'password' => self::passwordRules(),
            'display_name' => 'required|string|min:2|max:60',
            'username' => ['required', 'string', 'regex:' . UserService::USERNAME_REGEX],
            'date_of_birth' => 'required|date',
            'city_id' => 'nullable|int',
            'accept_terms' => 'accepted',
            'accept_privacy' => 'accepted',
            'confirm_age_18' => 'accepted',
        ]);
        $data['username'] = strtolower($data['username']);

        $errors = [];
        if (!UserService::isAdult($data['date_of_birth'])) {
            $errors['date_of_birth'] = __('validation.adult');
        }
        if (UserService::usernameTaken($data['username'])) {
            $errors['username'] = __('validation.username_taken');
        }
        if (!empty($data['city_id']) && !CityService::isActive($data['city_id'])) {
            $errors['city_id'] = __('validation.city');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        $existing = UserService::findByEmail($data['email']);
        if ($existing) {
            // Tell the real owner, not the requester.
            if ($existing['status'] === 'active') {
                Mailer::queue($data['email'], 'mail.existing_account_subject', 'existing_account', [
                    'resetUrl' => absolute_url('/forgot-password'),
                ]);
            }
            Logger::info('Registration attempted for existing email');
            return;
        }

        $userId = UserService::create([
            'email' => $data['email'],
            'password_hash' => self::hashPassword($data['password']),
            'username' => $data['username'],
            'display_name' => $data['display_name'],
            'date_of_birth' => $data['date_of_birth'],
            'city_id' => $data['city_id'] ?? null,
            'email_verified' => false,
        ]);
        UserService::recordConsents($userId, $source, $ip);
        AuditLog::record($userId, 'auth.registered', 'user', $userId, ['method' => 'email'], $ip);
        self::sendVerificationEmail($userId, $data['email'], $data['display_name']);
    }

    public static function sendVerificationEmail(int $userId, string $email, string $name): void
    {
        $token = UserTokenService::issue($userId, UserTokenService::EMAIL_VERIFICATION, (int) config('auth.email_verification_ttl'));
        Mailer::queue($email, 'mail.verify_subject', 'verify_email', [
            'name' => $name,
            'url' => absolute_url('/verify-email', ['token' => $token]),
        ]);
    }

    public static function resendVerification(string $email, string $ip): void
    {
        RateLimiter::enforce('resend:ip:' . $ip, 10, 3600);
        RateLimiter::enforce('resend:email:' . mb_strtolower($email), 3, 3600);
        $user = UserService::findByEmail($email);
        if ($user && $user['status'] === 'active' && $user['email_verified_at'] === null) {
            $name = (string) Database::fetchValue('SELECT display_name FROM user_profiles WHERE user_id = :u', ['u' => (int) $user['id']]);
            self::sendVerificationEmail((int) $user['id'], (string) $user['email'], $name);
        }
    }

    public static function verifyEmail(string $token): bool
    {
        $userId = UserTokenService::consume($token, UserTokenService::EMAIL_VERIFICATION);
        if ($userId === null) {
            return false;
        }
        Database::execute(
            'UPDATE users SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => $userId]
        );
        AuditLog::record($userId, 'auth.email_verified', 'user', $userId);
        return true;
    }

    /** @return array{user_id:int, tokens:array} */
    public static function login(array $input, string $ip): array
    {
        $data = Validator::validate($input, [
            'email' => 'required|email',
            'password' => 'required|string|max:128',
            'device_name' => 'nullable|string|max:100',
        ]);
        RateLimiter::enforce('login:ip:' . $ip, 30, 600);
        RateLimiter::enforce('login:email:' . $data['email'], 8, 900);

        $userId = self::checkCredentials($data['email'], $data['password']);
        if ($userId === null) {
            throw new HttpException(401, 'INVALID_CREDENTIALS', __('auth.invalid_credentials'));
        }
        $user = UserService::findById($userId);
        self::assertCanLogin($user);
        if ($user['email_verified_at'] === null) {
            throw new HttpException(403, 'EMAIL_NOT_VERIFIED', __('auth.email_not_verified'));
        }
        RateLimiter::clear('login:email:' . $data['email']);
        return ['user_id' => $userId, 'tokens' => self::completeLogin($userId, $data['device_name'] ?? null, $ip, 'email')];
    }

    /**
     * Verifies email + password (timing-safe). Returns the user id or null.
     * Shared by API login, admin login and web account deletion.
     */
    public static function checkCredentials(string $email, string $password): ?int
    {
        $user = UserService::findByEmail($email);
        $hash = $user['password_hash'] ?? null;
        if (!$user || $hash === null) {
            password_verify($password, self::DUMMY_HASH);
            return null;
        }
        if (!password_verify($password, $hash)) {
            return null;
        }
        if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) {
            Database::execute('UPDATE users SET password_hash = :h WHERE id = :id', ['h' => self::hashPassword($password), 'id' => (int) $user['id']]);
        }
        return (int) $user['id'];
    }

    private static function assertCanLogin(?array $user): void
    {
        if (!$user || !in_array($user['status'], ['active', 'pending_deletion'], true)) {
            throw new HttpException(403, 'ACCOUNT_INACTIVE', __('auth.account_inactive'));
        }
    }

    private static function completeLogin(int $userId, ?string $deviceName, string $ip, string $method): array
    {
        Database::execute('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $userId]);
        AuditLog::record($userId, 'auth.login', 'user', $userId, ['method' => $method], $ip);
        return TokenService::issue($userId, $deviceName, $ip);
    }

    /**
     * 1-tap Google Sign-In. Existing users (by google_sub, or by verified email which gets linked)
     * are signed in. New users must send date_of_birth + consents; otherwise REGISTRATION_INCOMPLETE.
     * @return array{user_id:int, tokens:array, created:bool}
     */
    public static function google(array $input, string $ip): array
    {
        RateLimiter::enforce('google:ip:' . $ip, 30, 600);
        $data = Validator::validate($input, [
            'id_token' => 'required|string|max:4096',
            'device_name' => 'nullable|string|max:100',
        ]);
        try {
            $google = GoogleTokenVerifier::verify($data['id_token']);
        } catch (\RuntimeException $e) {
            Logger::warning('Google id_token rejected', ['reason' => $e->getMessage()]);
            throw new HttpException(401, 'INVALID_GOOGLE_TOKEN', __('auth.invalid_google'));
        }

        $user = UserService::findByGoogleSub($google['sub']);
        if (!$user) {
            $user = UserService::findByEmail($google['email']);
            if ($user) {
                if ($user['google_sub'] !== null) {
                    // Email belongs to an account linked to a different Google identity.
                    throw new HttpException(409, 'ACCOUNT_CONFLICT', __('auth.google_conflict'));
                }
                Database::execute(
                    'UPDATE users SET google_sub = :s, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()),
                     updated_at = UTC_TIMESTAMP() WHERE id = :id',
                    ['s' => $google['sub'], 'id' => (int) $user['id']]
                );
                AuditLog::record((int) $user['id'], 'auth.google_linked', 'user', (int) $user['id'], [], $ip);
            }
        }

        if ($user) {
            self::assertCanLogin($user);
            return [
                'user_id' => (int) $user['id'],
                'tokens' => self::completeLogin((int) $user['id'], $data['device_name'] ?? null, $ip, 'google'),
                'created' => false,
            ];
        }

        // New account: needs the 18+ declaration and consents.
        $extra = array_intersect_key($input, array_flip([
            'date_of_birth', 'accept_terms', 'accept_privacy', 'confirm_age_18', 'display_name', 'username', 'city_id',
        ]));
        if (empty($extra['date_of_birth']) || empty($extra['accept_terms']) || empty($extra['accept_privacy']) || empty($extra['confirm_age_18'])) {
            throw new HttpException(422, 'REGISTRATION_INCOMPLETE', __('auth.registration_incomplete'), [
                'date_of_birth' => __('validation.required'),
                'accept_terms' => __('validation.required'),
                'accept_privacy' => __('validation.required'),
                'confirm_age_18' => __('validation.required'),
            ]);
        }
        $fields = Validator::validate($extra, [
            'date_of_birth' => 'required|date',
            'accept_terms' => 'accepted',
            'accept_privacy' => 'accepted',
            'confirm_age_18' => 'accepted',
            'display_name' => 'nullable|string|min:2|max:60',
            'username' => ['nullable', 'string', 'regex:' . UserService::USERNAME_REGEX],
            'city_id' => 'nullable|int',
        ]);
        if (!UserService::isAdult($fields['date_of_birth'])) {
            throw new ValidationException(['date_of_birth' => __('validation.adult')]);
        }
        if (!empty($fields['username']) && UserService::usernameTaken(strtolower($fields['username']))) {
            throw new ValidationException(['username' => __('validation.username_taken')]);
        }
        if (!empty($fields['city_id']) && !CityService::isActive($fields['city_id'])) {
            throw new ValidationException(['city_id' => __('validation.city')]);
        }
        $displayName = $fields['display_name'] ?? $google['name'] ?? strstr($google['email'], '@', true);
        $displayName = mb_substr(trim((string) $displayName), 0, 60);
        if (mb_strlen($displayName) < 2) {
            $displayName = 'Walker';
        }
        $userId = UserService::create([
            'email' => $google['email'],
            'google_sub' => $google['sub'],
            'username' => !empty($fields['username']) ? strtolower($fields['username']) : UserService::generateUsername($displayName),
            'display_name' => $displayName,
            'date_of_birth' => $fields['date_of_birth'],
            'city_id' => $fields['city_id'] ?? null,
            'email_verified' => true,
        ]);
        UserService::recordConsents($userId, 'google', $ip);
        AuditLog::record($userId, 'auth.registered', 'user', $userId, ['method' => 'google'], $ip);
        return [
            'user_id' => $userId,
            'tokens' => self::completeLogin($userId, $data['device_name'] ?? null, $ip, 'google'),
            'created' => true,
        ];
    }

    public static function forgotPassword(string $email, string $ip): void
    {
        RateLimiter::enforce('forgot:ip:' . $ip, 10, 3600);
        RateLimiter::enforce('forgot:email:' . mb_strtolower($email), 3, 900);
        $user = UserService::findByEmail($email);
        if (!$user || !in_array($user['status'], ['active', 'pending_deletion'], true)) {
            return;
        }
        $token = UserTokenService::issue((int) $user['id'], UserTokenService::PASSWORD_RESET, (int) config('auth.password_reset_ttl'));
        Mailer::queue((string) $user['email'], 'mail.reset_subject', 'reset_password', [
            'url' => absolute_url('/reset-password', ['token' => $token]),
        ]);
        AuditLog::record((int) $user['id'], 'auth.password_reset_requested', 'user', (int) $user['id'], [], $ip);
    }

    /** Sets a new password from a reset token and signs the user out everywhere. */
    public static function resetPassword(array $input, string $ip): void
    {
        RateLimiter::enforce('reset:ip:' . $ip, 20, 3600);
        $data = Validator::validate($input, [
            'token' => 'required|string|max:200',
            'password' => self::passwordRules(),
        ]);
        $userId = UserTokenService::consume($data['token'], UserTokenService::PASSWORD_RESET);
        if ($userId === null) {
            throw new HttpException(400, 'INVALID_TOKEN', __('auth.invalid_reset_token'));
        }
        Database::execute(
            'UPDATE users SET password_hash = :h, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()),
             updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['h' => self::hashPassword($data['password']), 'id' => $userId]
        );
        TokenService::revokeAll($userId, 'password_reset');
        AuditLog::record($userId, 'auth.password_reset', 'user', $userId, [], $ip);
    }
}
