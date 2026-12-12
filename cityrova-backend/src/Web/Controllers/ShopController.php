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
use Cityrova\Modules\Rewards\RewardService;

/**
 * A partner shop's own page, opened from the link in its email (/m/{token}): it makes its offers (they wait
 * for the team's approval), redeems coupons at the counter and sees how many were given and used.
 * The page remembers the shop on this phone (a cookie), so a customer's coupon QR, scanned with the phone's
 * camera, opens straight on its redemption (/m/c/{code}).
 */
final class ShopController
{
    private const COOKIE = 'crv_shop';

    public function show(Request $request): Response
    {
        $shop = $this->shop((string) $request->param('token'));
        return $this->remember($this->page($shop, Session::pullFlash('shop_result'), Session::pullFlash('shop_errors') ?? [], Session::pullFlash('shop_old') ?? []), $shop);
    }

    /** A customer's QR: opens on this shop's page, with the code ready to confirm. */
    public function code(Request $request): Response
    {
        $code = strtoupper((string) $request->param('code'));
        $shop = RewardService::merchantByToken((string) ($request->cookies[self::COOKIE] ?? ''));
        if (!$shop) {
            return Response::html(View::render('shop/unknown', ['title' => 'CITYROVA', 'code' => $code], 'layouts/shop'));
        }
        return $this->page($shop, null, [], [], $code);
    }

    public function redeem(Request $request): Response
    {
        $shop = $this->shop((string) $request->param('token'));
        RateLimiter::enforce('shop_redeem:' . $shop['id'], 120, 3600);
        Session::flash('shop_result', RewardService::redeem((int) $shop['id'], (string) $request->input('code', '')));
        return Response::redirect(url('/m/' . $shop['redeem_token']) . '#redeem', 303);
    }

    public function offer(Request $request): Response
    {
        $shop = $this->shop((string) $request->param('token'));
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
            return Response::redirect(url('/m/' . $shop['redeem_token']) . '#new-offer', 303);
        }
        return Response::redirect(url('/m/' . $shop['redeem_token']) . '#offers', 303);
    }

    public function status(Request $request): Response
    {
        $shop = $this->shop((string) $request->param('token'));
        RewardService::setOfferStatus((int) $shop['id'], (int) $request->param('id'), (string) $request->input('status', ''), 'merchant');
        return Response::redirect(url('/m/' . $shop['redeem_token']) . '#offers', 303);
    }

    private function shop(string $token): array
    {
        return RewardService::merchantByToken($token) ?? throw HttpException::notFound();
    }

    private function page(array $shop, ?array $result, array $errors, array $old, ?string $code = null): Response
    {
        $achievements = [];
        foreach (array_keys(AchievementService::CATALOG) as $c) {
            $achievements[$c] = __('achievement.' . $c);
        }
        $today = date('Y-m-d');
        return Response::html(View::render('shop/page', [
            'title' => $shop['name'],
            'shop' => $shop,
            'offers' => RewardService::merchantStats((int) $shop['id']),
            'result' => $result,
            'errors' => $errors,
            'old' => $old,
            'code' => $code,
            'achievements' => $achievements,
            'live' => ($shop['free_until'] !== null && $shop['free_until'] >= $today) || ($shop['paid_until'] !== null && $shop['paid_until'] >= $today),
        ], 'layouts/shop'))->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function remember(Response $response, array $shop): Response
    {
        $secure = str_starts_with((string) config('app.url'), 'https://') ? '; Secure' : '';
        $path = (string) (parse_url(url('/m'), PHP_URL_PATH) ?: '/m'); // the site may live under a folder
        return $response->withHeader('Set-Cookie', self::COOKIE . '=' . $shop['redeem_token'] . '; Max-Age=31536000; Path=' . $path . '; HttpOnly; SameSite=Lax' . $secure);
    }
}
