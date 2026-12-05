<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Media\MediaService;

final class MediaController
{
    /** multipart/form-data: file, purpose. Returns 202 with status "processing". */
    public function upload(Request $request): Response
    {
        $media = MediaService::upload($request->userId(), $request->files['file'] ?? null, (string) $request->input('purpose', 'post'));
        return Response::ok($media, 202);
    }

    /** Poll until status is "ready" (the worker strips metadata and builds variants). */
    public function show(Request $request): Response
    {
        $media = MediaService::find((int) $request->param('id'));
        if (!$media || (int) $media['owner_user_id'] !== $request->userId()) {
            throw HttpException::notFound();
        }
        return Response::ok(MediaService::toApi($media));
    }
}
