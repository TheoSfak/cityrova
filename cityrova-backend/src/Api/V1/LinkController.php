<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Link\DeepLinkService;

final class LinkController
{
    /** GET /links/resolve?target=… — an App Link URL/path or a Play referrer ("route:12"). */
    public function resolve(Request $r): Response
    {
        return Response::ok(DeepLinkService::resolve($r->userId(), (string) ($r->query['target'] ?? '')));
    }
}
