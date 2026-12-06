<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Share\OgImageService;

/** Draws (or removes) the Open Graph share image of a public route, walk, club, profile or city. */
final class OgRenderJob implements Job
{
    public function handle(array $payload): void
    {
        OgImageService::render((string) ($payload['type'] ?? ''), (int) ($payload['id'] ?? 0), isset($payload['locale']) ? (string) $payload['locale'] : null);
    }
}
