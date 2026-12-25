<?php

declare(strict_types=1);

namespace Cityrova\Modules\Push;

use Cityrova\Core\Database;
use Cityrova\Core\Jwt;
use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use RuntimeException;

/**
 * Push delivery (Firebase Cloud Messaging HTTP v1). Always runs in the worker, never in a request.
 * Lock-screen text is generic: no coordinates, meeting points or message bodies.
 *
 * Drivers: "fcm" (production), "log" (appends JSON lines to storage/push/push.log), "none".
 */
final class PushService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /**
     * Test hook: fn(string $url, array $headers, string $body): array{status:int, body:string}.
     * @var null|\Closure(string,array,string):array{status:int,body:string}
     */
    public static ?\Closure $transport = null;

    /** Queues push for stored notifications (they carry type, actor and payload). */
    public static function queueNotifications(array $notificationIds, int $delaySeconds = 0): void
    {
        $ids = array_values(array_unique(array_map('intval', $notificationIds)));
        if ($ids && config('push.driver', 'log') !== 'none') {
            Queue::push('push.notifications', ['ids' => $ids], 'push', $delaySeconds);
        }
    }

    /**
     * Like send(), but the text is written once per language: $body() runs in each recipient's locale.
     * @param callable():string $body
     */
    public static function sendLocalized(array $userIds, callable $body, array $data = [], ?string $collapseKey = null): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'removed' => 0];
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (!$userIds) {
            return $stats;
        }
        [$in, $params] = Database::in($userIds, 'pl');
        $byLocale = [];
        foreach (Database::fetchAll("SELECT id, locale FROM users WHERE id IN ({$in})", $params) as $u) {
            $byLocale[(string) $u['locale']][] = (int) $u['id'];
        }
        foreach ($byLocale as $locale => $ids) {
            $result = \Cityrova\Core\Lang::using($locale, static fn (): array => self::send($ids, 'CITYROVA', $body(), $data, $collapseKey));
            foreach ($stats as $k => $v) {
                $stats[$k] = $v + $result[$k];
            }
        }
        return $stats;
    }

    /**
     * Sends one message to every registered device of the given users.
     * @return array{sent:int, failed:int, removed:int}
     */
    public static function send(array $userIds, string $title, string $body, array $data = [], ?string $collapseKey = null): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'removed' => 0];
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $driver = (string) config('push.driver', 'log');
        if (!$userIds || $driver === 'none') {
            return $stats;
        }
        [$in, $params] = Database::in($userIds, 'pu');
        $devices = Database::fetchAll("SELECT id, user_id, push_token FROM notification_devices WHERE user_id IN ({$in})", $params);
        $data = array_map('strval', $data);

        foreach ($devices as $device) {
            $message = self::message((string) $device['push_token'], $title, $body, $data, $collapseKey);
            if ($driver === 'log') {
                self::log(['user_id' => (int) $device['user_id']] + $message);
                $stats['sent']++;
                continue;
            }
            $result = self::post(
                'https://fcm.googleapis.com/v1/projects/' . rawurlencode((string) config('push.fcm_project_id')) . '/messages:send',
                ['Authorization: Bearer ' . self::accessToken(), 'Content-Type: application/json'],
                (string) json_encode(['message' => $message], JSON_UNESCAPED_UNICODE)
            );
            if ($result['status'] === 200) {
                $stats['sent']++;
            } elseif (self::isDeadToken($result)) {
                // The app was uninstalled or the token rotated: forget it.
                Database::execute('DELETE FROM notification_devices WHERE id = :id', ['id' => (int) $device['id']]);
                $stats['removed']++;
            } else {
                $stats['failed']++;
                Logger::warning('FCM send failed', ['status' => $result['status'], 'body' => mb_substr($result['body'], 0, 300)]);
            }
        }
        return $stats;
    }

    /** FCM v1 message: notification for the tray, data for the app's router. */
    public static function message(string $token, string $title, string $body, array $data, ?string $collapseKey): array
    {
        $android = ['priority' => 'HIGH', 'notification' => ['channel_id' => 'social', 'sound' => 'default']];
        if ($collapseKey !== null) {
            $android['collapse_key'] = $collapseKey;
            $android['notification']['tag'] = $collapseKey; // replaces the previous tray entry instead of stacking
        }
        $message = [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            'android' => $android,
        ];
        if ($data) {
            $message['data'] = $data;
        }
        return $message;
    }

    /** RS256 JWT assertion for the OAuth 2.0 service-account flow. */
    public static function assertion(array $serviceAccount, int $now): string
    {
        $header = Jwt::b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = Jwt::b64((string) json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $key = openssl_pkey_get_private((string) $serviceAccount['private_key']);
        if ($key === false || !openssl_sign($header . '.' . $claims, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Invalid FCM service-account key');
        }
        return $header . '.' . $claims . '.' . Jwt::b64($signature);
    }

    /** OAuth access token, cached in storage/cache until shortly before it expires. */
    private static function accessToken(): string
    {
        $cache = CITYROVA_ROOT . '/storage/cache/fcm_token.json';
        $cached = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
        if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() + 60) {
            return (string) $cached['access_token'];
        }
        $path = (string) config('push.fcm_credentials');
        $account = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($account) || empty($account['client_email']) || empty($account['private_key'])) {
            throw new RuntimeException('FCM_CREDENTIALS does not point to a service-account JSON');
        }
        $result = self::post(self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => self::assertion($account, time()),
        ]));
        $json = json_decode($result['body'], true);
        if ($result['status'] !== 200 || empty($json['access_token'])) {
            throw new RuntimeException('FCM OAuth token request failed (' . $result['status'] . ')');
        }
        @file_put_contents($cache, json_encode(['access_token' => $json['access_token'], 'expires_at' => time() + (int) ($json['expires_in'] ?? 3600)]));
        return (string) $json['access_token'];
    }

    private static function isDeadToken(array $result): bool
    {
        if ($result['status'] === 404) {
            return true;
        }
        $error = json_decode($result['body'], true)['error'] ?? [];
        foreach ($error['details'] ?? [] as $detail) {
            $code = $detail['errorCode'] ?? '';
            if ($code === 'UNREGISTERED') {
                return true;
            }
            if ($code === 'INVALID_ARGUMENT' && str_contains((string) ($error['message'] ?? ''), 'registration token')) {
                return true;
            }
        }
        return false;
    }

    /** @return array{status:int, body:string} */
    private static function post(string $url, array $headers, string $body): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $response = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $response];
    }

    private static function log(array $entry): void
    {
        $dir = CITYROVA_ROOT . '/storage/push';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $entry['token'] = substr((string) $entry['token'], 0, 12) . '…';
        file_put_contents($dir . '/push.log', json_encode(['at' => gmdate('c')] + $entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }
}
