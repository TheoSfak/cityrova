<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Rewards\RewardService;

/** Treasure chests and coupons: GET or POST /chests/today, POST /chests/{id}/open, GET /coupons, GET /coupons/{id}. */
final class RewardController
{
    /**
     * The app sends the walk's position in a POST body: an address, with whatever is in it, can stay in server
     * logs. Up to 0.20.0 it sent it in the address of the GET, which still works.
     */
    public function chests(Request $r): Response
    {
        [$lat, $lng] = self::position($r->input('lat'), $r->input('lng'), false);
        return Response::ok(RewardService::chests($r->userId(), $lat, $lng));
    }

    public function open(Request $r): Response
    {
        RateLimiter::enforce('chest_open:' . $r->userId(), 30, 3600);
        [$lat, $lng] = self::position($r->input('lat'), $r->input('lng'), true);
        return Response::ok(RewardService::open($r->userId(), (int) $r->param('id'), $lat, $lng));
    }

    public function coupons(Request $r): Response
    {
        return Response::ok(RewardService::coupons($r->userId()));
    }

    public function coupon(Request $r): Response
    {
        return Response::ok(RewardService::coupon($r->userId(), (int) $r->param('id')));
    }

    /** @return array{0: ?float, 1: ?float} */
    private static function position(mixed $lat, mixed $lng, bool $required): array
    {
        if (($lat === null || $lat === '') && ($lng === null || $lng === '') && !$required) {
            return [null, null];
        }
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            throw new HttpException(422, 'VALIDATION_FAILED', __('errors.validation'), ['lat' => __('errors.validation')]);
        }
        return [(float) $lat, (float) $lng];
    }
}
