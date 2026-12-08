<?php
/**
 * The "about CITYROVA" pages (how it works, organisers, help, about) and the Safety Center:
 * the page's own panels, then the other pages, then the download panel.
 * @var string $page @var string $body @var string $playUrl @var string $qrSvg
 */
use Cityrova\Core\View;

echo $body;
echo View::partial('site/_more_pages', ['page' => $page]);
echo View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg, 'credit' => $credit ?? true]);
