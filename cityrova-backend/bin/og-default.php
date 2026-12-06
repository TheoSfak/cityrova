<?php

declare(strict_types=1);

// Writes public/assets/img/og-default.png (Greek) and og-default-en.png, the share image of pages
// without their own (home, legal pages, the explorer index). Run again after a design change:
// php bin/og-default.php
require dirname(__DIR__) . '/src/bootstrap.php';

use Cityrova\Core\Lang;
use Cityrova\Modules\Share\OgImageService;

foreach (Lang::supported() as $locale) {
    Lang::using($locale, static function () use ($locale): void {
        $file = OgImageService::defaultFile($locale);
        file_put_contents($file, OgImageService::draw(OgImageService::defaultSpec()));
        echo 'Wrote ' . $file . ' (' . filesize($file) . " bytes)\n";
    });
}
