<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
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

    public function cities(Request $request): Response
    {
        return Response::ok(array_map([CityService::class, 'toApi'], CityService::active()));
    }
}
