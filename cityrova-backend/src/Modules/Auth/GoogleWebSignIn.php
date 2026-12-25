<?php

declare(strict_types=1);

namespace Cityrova\Modules\Auth;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Logger;
use Cityrova\Core\Session;
use RuntimeException;

/**
 * "Continue with Google" in the web app (/app): the browser goes to Google's page and comes back with a code, which
 * the server exchanges for the same id token the phone app gets from Google's own sheet. A redirect and not Google's
 * script or popup, so no code of others runs next to the account and it also works in an iPhone's installed app.
 * Off until GOOGLE_CLIENT_SECRET is set and absolute_url('/app/google/callback') is an authorised redirect URI of
 * the web client in Google Cloud.
 */
final class GoogleWebSignIn
{
    private const AUTHORIZE = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const STARTED = 'google_web_started';
    private const ID_TOKEN = 'google_web_id_token';

    /** @var null|callable(array):array Test hook in place of Google's token endpoint: the form fields in, the answer out */
    public static $exchange = null;

    public static function enabled(): bool
    {
        return self::clientId() !== '' && (string) config('auth.google_client_secret', '') !== '';
    }

    /** Google's page to send the browser to. What must come back unchanged stays in this browser's session. */
    public static function start(): string
    {
        $state = random_token(24);
        $nonce = random_token(24);
        $verifier = random_token(48);
        Session::put(self::STARTED, ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'at' => time()]);
        return self::AUTHORIZE . '?' . http_build_query([
            'client_id' => self::clientId(),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
    }

    /** The browser back from Google. Answers 'ok' (the id token now waits in the session), 'cancelled' or 'failed'. */
    public static function finish(Request $request): string
    {
        $started = Session::get(self::STARTED);
        Session::forget(self::STARTED);
        $state = $request->query['state'] ?? null;
        if (!is_array($started) || !is_string($state) || !hash_equals($started['state'], $state) || time() - $started['at'] > 900) {
            return 'failed';
        }
        if (($request->query['error'] ?? null) === 'access_denied') {
            return 'cancelled';
        }
        $code = $request->query['code'] ?? null;
        if (!is_string($code) || $code === '') {
            return 'failed';
        }
        try {
            $answer = self::exchange([
                'grant_type' => 'authorization_code',
                'code' => $code,
                'client_id' => self::clientId(),
                'client_secret' => (string) config('auth.google_client_secret'),
                'redirect_uri' => self::redirectUri(),
                'code_verifier' => $started['verifier'],
            ]);
            $idToken = (string) ($answer['id_token'] ?? '');
            $google = GoogleTokenVerifier::verify($idToken);
            if (!hash_equals($started['nonce'], (string) $google['nonce'])) {
                throw new RuntimeException('Wrong nonce');
            }
        } catch (RuntimeException $e) {
            Logger::warning('Google web sign-in failed', ['reason' => $e->getMessage()]);
            return 'failed';
        }
        // A new session id: whoever may have known the one this browser came with cannot use what is saved now.
        Session::regenerate();
        Session::put(self::ID_TOKEN, ['token' => $idToken, 'at' => time()]);
        return 'ok';
    }

    /** The id token of whoever just came back from Google in this browser, for half an hour; null when none. */
    public static function pending(): ?string
    {
        $saved = Session::get(self::ID_TOKEN);
        return is_array($saved) && time() - (int) $saved['at'] < 1800 ? (string) $saved['token'] : null;
    }

    public static function done(): void
    {
        Session::forget(self::ID_TOKEN);
    }

    public static function redirectUri(): string
    {
        return absolute_url('/app/google/callback');
    }

    /** The web client: the first of GOOGLE_CLIENT_IDS, unless GOOGLE_WEB_CLIENT_ID names another of them. */
    private static function clientId(): string
    {
        $ids = (array) config('auth.google_client_ids', []);
        $web = (string) config('auth.google_web_client_id', '');
        return $web !== '' && in_array($web, $ids, true) ? $web : (string) ($ids[0] ?? '');
    }

    private static function exchange(array $fields): array
    {
        if (self::$exchange !== null) {
            return (self::$exchange)($fields);
        }
        $ch = curl_init(self::TOKEN);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $answer = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($answer)) {
            // Google's error code only (invalid_client, redirect_uri_mismatch …): never the code or the secret.
            $error = is_array($answer) && is_string($answer['error'] ?? null) ? $answer['error'] : 'no answer';
            throw new RuntimeException('Token exchange: HTTP ' . $status . ' ' . mb_substr($error, 0, 60));
        }
        return $answer;
    }
}
