<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\FileResponse;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Export\ExportService;

/** The emailed link to a personal data export. */
final class ExportDownloadController
{
    public function download(Request $request): Response
    {
        $path = ExportService::pathForToken((string) $request->param('token'));
        if ($path === null) {
            throw HttpException::notFound(__('export.link_invalid'));
        }
        return (new FileResponse($path, 'application/json; charset=utf-8', 0))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Disposition', 'attachment; filename="cityrova-data-' . gmdate('Y-m-d') . '.json"')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }
}
