<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\City\CityRankingService;
use Cityrova\Modules\City\CityService;

final class MetaController
{
    public function health(Request $request): Response
    {
        $db = 'ok';
        try {
            Database::fetchValue('SELECT 1');
        } catch (\Throwable) {
            $db = 'unavailable';
        }
        return Response::ok([
            'status' => $db === 'ok' ? 'ok' : 'degraded',
            'database' => $db,
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'api_version' => 'v1',
        ], $db === 'ok' ? 200 : 503);
    }

    /** GET /countries: the countries the app is open in, each with how many cities it has. */
    public function countries(Request $request): Response
    {
        return Response::ok(array_map([CityService::class, 'countryToApi'], CityService::countries()))
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** GET /cities/{id}: one active city, so a picker can open on the right country. */
    public function city(Request $request): Response
    {
        $city = CityService::find((int) $request->param('id'));
        if (!$city || (int) $city['is_active'] !== 1) {
            throw HttpException::notFound();
        }
        return Response::ok(CityService::toApi($city))->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** GET /cities?country=DE: one country's cities, largest first. Without a country: every city (about 1,150). */
    public function cities(Request $request): Response
    {
        $country = strtoupper(trim((string) $request->input('country', '')));
        if ($country !== '' && !preg_match('/^[A-Z]{2}$/', $country)) {
            throw new ValidationException(['country' => __('validation.country')]);
        }
        $cities = $country !== '' ? CityService::inCountry($country) : CityService::active();
        return Response::ok(array_map([CityService::class, 'toApi'], $cities))
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /**
     * GET /cities/ranking?sort=km|avg&country=GR: city vs city this month, plus last month's winner.
     * Public, like the page at /explore/ranking: only city totals, from cities with at least 5 walkers.
     */
    public function ranking(Request $request): Response
    {
        $country = strtoupper(trim((string) $request->input('country', '')));
        if ($country !== '' && !preg_match('/^[A-Z]{2}$/', $country)) {
            throw new ValidationException(['country' => __('validation.country')]);
        }
        $sort = (string) $request->input('sort', 'km');
        $ranking = CityRankingService::toApi(CityRankingService::ranking(null, $sort, $country !== '' ? $country : null));
        $winner = CityRankingService::lastWinner();
        if ($winner) {
            $winner['city'] = CityService::toApi($winner['city']);
        }
        $query = array_filter(['sort' => $ranking['sort'] === 'km' ? null : $ranking['sort'], 'country' => $ranking['country'] ? strtolower($ranking['country']) : null]);
        return Response::ok($ranking + [
            'last_winner' => $winner,
            'web_url' => absolute_url('/explore/ranking') . ($query ? '?' . http_build_query($query) : ''),
        ])->withHeader('Cache-Control', 'public, max-age=600');
    }
}
