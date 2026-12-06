<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Link\DeepLinkService;

/**
 * App link verification: Android App Links (Digital Asset Links) and iOS Universal Links
 * (apple-app-site-association). Signing fingerprints and app ids come from .env.
 */
final class WellKnownController
{
    public function assetLinks(Request $request): Response
    {
        $fingerprints = (array) config('app.android_cert_fingerprints', []);
        $statements = [];
        if ($fingerprints) {
            $statements[] = [
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => (string) config('app.android_package'),
                    'sha256_cert_fingerprints' => array_values($fingerprints),
                ],
            ];
        }
        return Response::json($statements)->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** Served as application/json without a redirect, as Apple's CDN requires. */
    public function appleAppSiteAssociation(Request $request): Response
    {
        return Response::json(DeepLinkService::appleAssociation((array) config('app.ios_app_ids', [])))
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
