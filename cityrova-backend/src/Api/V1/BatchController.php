<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\App;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;

/**
 * GET /batch?get[]=/pings&get[]=/squads: several small reads in one request, so with one database connection. The
 * hosting lets in about 20 new connections a second, and the app's Home alone used to ask for 24 things.
 * Each part goes through the router as if it had come by itself, with the same token: the same limits, checks and answer.
 */
final class BatchController
{
    /** Only small reads that a screen asks for together with others. A new one goes in BATCH of the app's app.js too. */
    public const ALLOWED = [
        '/bingo', '/conversations/unread-count', '/explore/brief', '/live-locations', '/live-walks', '/location-shares',
        '/me/buddies', '/me/cowalk-tags', '/me/memories', '/meta/announcement', '/notifications/unread-count', '/pings',
        '/pings/pulse', '/shared-locations', '/squads',
    ];
    public const MAX = 20;

    /** Answers in the order asked: [{status, body}], each body as the address answers it alone, errors included. */
    public function index(Request $request): Response
    {
        $asked = $request->query['get'] ?? null;
        if (!is_array($asked) || !$asked || count($asked) > self::MAX) {
            throw new ValidationException(['get' => __('errors.validation')]);
        }
        $parts = [];
        foreach ($asked as $address) {
            [$path, $query] = explode('?', is_string($address) ? $address : '', 2) + [1 => ''];
            if (!in_array($path, self::ALLOWED, true)) {
                throw new ValidationException(['get' => __('errors.validation')]);
            }
            parse_str($query, $values);
            $parts[] = new Request('GET', '/api/v1' . $path, $values, [], $request->headers, $request->server);
        }
        $app = new App();
        return Response::ok(array_map(static function (Request $part) use ($app): array {
            $response = $app->handle($part);
            return ['status' => $response->status, 'body' => json_decode($response->body)];
        }, $parts));
    }
}
