<?php

declare(strict_types=1);

namespace Cityrova\Core;

use RuntimeException;

/** Plain PHP templates under src/Web/Views. Always escape output with e(). */
final class View
{
    public static function render(string $template, array $data = [], ?string $layout = 'layouts/site'): string
    {
        $content = self::renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }
        return self::renderFile($layout, $data + ['content' => $content]);
    }

    public static function partial(string $template, array $data = []): string
    {
        return self::renderFile($template, $data);
    }

    private static function renderFile(string $__template, array $__data): string
    {
        $__file = CITYROVA_ROOT . '/src/Web/Views/' . $__template . '.php';
        if (!is_file($__file)) {
            throw new RuntimeException('View not found: ' . $__template);
        }
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            include $__file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }
}
