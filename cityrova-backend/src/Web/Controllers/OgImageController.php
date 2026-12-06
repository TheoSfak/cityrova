<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Share\OgImageService;

/**
 * /og/{type}/{id}.png — the generated share image. Only while the thing has a public page; the
 * file is drawn by the worker, so until it exists the site-wide image is sent with a short cache.
 */
final class OgImageController
{
    public function show(Request $request): Response
    {
        $type = (string) $request->param('type');
        $id = (int) $request->param('id');
        $spec = OgImageService::specFor($type, $id);
        if ($spec === null) {
            throw HttpException::notFound();
        }
        $hash = OgImageService::hash($spec);
        $file = OgImageService::file($type, $id, $hash);
        if (is_file($file)) {
            $current = ($request->query['v'] ?? '') === $hash;
            return new Response((string) file_get_contents($file), 200, [
                'Content-Type' => 'image/png',
                'Cache-Control' => $current ? 'public, max-age=2592000, immutable' : 'public, max-age=3600',
            ]);
        }
        OgImageService::queue($type, $id);
        return new Response((string) file_get_contents(CITYROVA_ROOT . '/public/assets/img/og-default.png'), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
