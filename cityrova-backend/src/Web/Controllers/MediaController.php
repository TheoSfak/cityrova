<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\FileResponse;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Media\MediaUrl;

/** Serves processed photos behind short-lived signed URLs. Originals are never served. */
final class MediaController
{
    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $variant = (string) $request->param('variant');
        $expires = (int) ($request->query['e'] ?? 0);
        $signature = (string) ($request->query['s'] ?? '');
        if (!MediaUrl::verify($id, $variant, $expires, $signature)) {
            throw HttpException::notFound();
        }
        $media = MediaService::find($id);
        if (!$media || $media['status'] !== 'ready') {
            throw HttpException::notFound();
        }
        [$full, $thumb] = MediaService::paths($media['storage_key']);
        $path = $variant === 'thumb' ? $thumb : $full;
        if (!is_file($path)) {
            throw HttpException::notFound();
        }
        $maxAge = max(0, min(86400, $expires - time()));
        return (new FileResponse($path, 'image/jpeg', $maxAge))
            ->withHeader('Content-Security-Policy', "default-src 'none'");
    }
}
