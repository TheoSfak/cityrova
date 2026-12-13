<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Rewards\PartnerAccount;
use Cityrova\Modules\Rewards\RewardService;

/**
 * A partner shop's own page (/m): scanning a customer's coupon and the clear answer (valid, already used,
 * expired, another shop's), its redemptions, its numbers by day, its offers (they wait for the team's
 * approval) and its sign-in.
 *
 * The shop is known on a phone by a cookie holding its secret: set by opening the emailed link once
 * (/m/{token}, which then moves on to /m so the secret leaves the address bar) or by signing in with its
 * email and password. So a customer's coupon QR, scanned with the phone's own camera or the page's
 * scanner, opens straight on its check (/m/c/{code}). Nothing is used until the shop taps "Redeem".
 */
final class ShopController
{
    private const COOKIE = 'crv_shop';
    private const YEAR = 31536000;

    /** GET /m: the shop's page, or the sign-in. */
    public function home(Request $request): Response
    {
        $shop = $this->current($request);
        if (!$shop) {
            return $this->login(null, '', null);
        }
        return $this->page($shop, Session::pullFlash('shop_result'), Session::pullFlash('shop_errors') ?? [], Session::pullFlash('shop_old') ?? []);
    }

    /** GET /m/{token}: the emailed link. Remembers this phone as the shop's, then the page. */
    public function enter(Request $request): Response
    {
        $shop = RewardService::merchantByToken((string) $request->param('token')) ?? throw HttpException::notFound();
        return $this->remember(Response::redirect(url('/m'), 303), $shop, true);
    }

    /** GET /m/c/{code}: a customer's QR, or a code typed in: what it is, before anything is used. */
    public function code(Request $request): Response
    {
        $code = strtoupper((string) $request->param('code'));
        $shop = $this->current($request);
        if (!$shop) {
            return $this->login(null, '', $code);
        }
        RateLimiter::enforce('shop_check:' . $shop['id'], 300, 3600);
        return $this->view('shop/check', $shop, ['check' => RewardService::check((int) $shop['id'], $code)]);
    }

    /** GET /m/check?code=: the typed code, on the same check as a scanned one. */
    public function typed(Request $request): Response
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($request->query['code'] ?? '')) ?? '');
        if (strlen($code) !== 8) {
            Session::flash('shop_result', ['result' => 'unknown', 'code' => $code, 'title' => null]);
            return Response::redirect(url('/m') . '#scan', 303);
        }
        return Response::redirect(url('/m/c/' . $code), 303);
    }

    public function redeem(Request $request): Response
    {
        $shop = $this->shop($request);
        RateLimiter::enforce('shop_redeem:' . $shop['id'], 120, 3600);
        Session::flash('shop_result', RewardService::redeem((int) $shop['id'], (string) $request->input('code', '')));
        return Response::redirect(url('/m'), 303);
    }

    public function offer(Request $request): Response
    {
        $shop = $this->shop($request);
        if ($shop['status'] !== 'active') {
            throw HttpException::forbidden();
        }
        RateLimiter::enforce('shop_offer:' . $shop['id'], 10, 86400);
        try {
            RewardService::createOffer((int) $shop['id'], $request->body, 'merchant');
            Session::flash('shop_result', ['result' => 'offer_sent']);
        } catch (ValidationException $e) {
            Session::flash('shop_errors', $e->fields);
            Session::flash('shop_old', $request->body);
            return Response::redirect(url('/m') . '#new-offer', 303);
        }
        return Response::redirect(url('/m') . '#offers', 303);
    }

    public function status(Request $request): Response
    {
        $shop = $this->shop($request);
        RewardService::setOfferStatus((int) $shop['id'], (int) $request->param('id'), (string) $request->input('status', ''), 'merchant');
        return Response::redirect(url('/m') . '#offers', 303);
    }

    /** POST /m/password: the shop sets or changes its password (signed in on this phone). */
    public function password(Request $request): Response
    {
        $shop = $this->shop($request);
        RateLimiter::enforce('shop_password:' . $shop['id'], 10, 3600);
        $error = PartnerAccount::setPassword((int) $shop['id'], (string) $request->input('password', ''), (string) $request->input('password_repeat', ''));
        Session::flash('shop_result', $error === null ? ['result' => 'password_set'] : ['result' => 'password_error', 'error' => $error]);
        return Response::redirect(url('/m') . '#account', 303);
    }

    /** POST /m/login: email and password. $next: the coupon code scanned before signing in. */
    public function signIn(Request $request): Response
    {
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $next = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->input('next', '')) ?? '');
        $next = strlen($next) === 8 ? $next : null;
        $retry = max(
            RateLimiter::hit('shop-login:ip:' . $request->ip(), 20, 900),
            RateLimiter::hit('shop-login:email:' . $email, 6, 900)
        );
        if ($retry > 0) {
            return $this->login(__('errors.rate_limited'), $email, $next, 429);
        }
        $shop = PartnerAccount::check($email, (string) $request->input('password', ''));
        if (!$shop) {
            return $this->login(__('shop.login_failed'), $email, $next, 401);
        }
        RateLimiter::clear('shop-login:email:' . $email);
        Session::regenerate();
        Session::forget('_csrf');
        $to = $next !== null ? url('/m/c/' . $next) : url('/m');
        return $this->remember(Response::redirect($to, 303), $shop, !empty($request->input('remember')));
    }

    /** POST /m/forgot: the shop's link is emailed again; the same answer whether the email is known or not. */
    public function forgot(Request $request): Response
    {
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        if (RateLimiter::hit('shop-forgot:ip:' . $request->ip(), 10, 3600) === 0 && RateLimiter::hit('shop-forgot:email:' . $email, 3, 3600) === 0) {
            PartnerAccount::forgot($email);
        }
        return $this->login(null, $email, null, 200, __('shop.forgot_sent'));
    }

    /** POST /m/logout: this phone forgets the shop. */
    public function logout(Request $request): Response
    {
        return Response::redirect(url('/m'), 303)->withHeader('Set-Cookie', $this->cookie('', 0));
    }

    // ------------------------------------------------------------------ helpers

    private function current(Request $request): ?array
    {
        return RewardService::merchantByToken((string) ($request->cookies[self::COOKIE] ?? ''));
    }

    private function shop(Request $request): array
    {
        return $this->current($request) ?? throw HttpException::forbidden();
    }

    private function login(?string $error, string $email, ?string $next, int $status = 200, ?string $notice = null): Response
    {
        return Response::html(View::render('shop/login', [
            'title' => __('shop.login_title'),
            'error' => $error,
            'notice' => $notice,
            'email' => $email,
            'next' => $next,
        ], 'layouts/shop'), $status)->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function page(array $shop, ?array $result, array $errors, array $old): Response
    {
        $achievements = [];
        foreach (array_keys(AchievementService::CATALOG) as $c) {
            $achievements[$c] = __('achievement.' . $c);
        }
        $today = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Athens')))->format('Y-m-d');
        return $this->view('shop/page', $shop, [
            'offers' => RewardService::merchantStats((int) $shop['id']),
            'stats' => RewardService::shopStats((int) $shop['id']),
            'history' => RewardService::redemptions((int) $shop['id']),
            'result' => $result,
            'errors' => $errors,
            'old' => $old,
            'achievements' => $achievements,
            'live' => ($shop['free_until'] !== null && $shop['free_until'] >= $today) || ($shop['paid_until'] !== null && $shop['paid_until'] >= $today),
        ]);
    }

    private function view(string $template, array $shop, array $data): Response
    {
        return Response::html(View::render($template, ['title' => $shop['name'], 'shop' => $shop, 'signedIn' => true] + $data, 'layouts/shop'))
            ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function remember(Response $response, array $shop, bool $long): Response
    {
        return $response->withHeader('Set-Cookie', $this->cookie((string) $shop['redeem_token'], $long ? self::YEAR : null));
    }

    /** The shop cookie: $maxAge null for this browser session only, 0 to forget it. */
    private function cookie(string $value, ?int $maxAge): string
    {
        $secure = str_starts_with((string) config('app.url'), 'https://') ? '; Secure' : '';
        $path = (string) (parse_url(url('/m'), PHP_URL_PATH) ?: '/m'); // the site may live under a folder
        $age = $maxAge === null ? '' : '; Max-Age=' . $maxAge;
        return self::COOKIE . '=' . $value . $age . '; Path=' . $path . '; HttpOnly; SameSite=Lax' . $secure;
    }
}
