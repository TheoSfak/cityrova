<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;

/** Android App Links verification (Digital Asset Links). Fingerprints come from .env. */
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
}
