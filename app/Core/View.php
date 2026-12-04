<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Plain PHP view renderer with an optional layout. All output is escaped by
 * the caller through e(); the renderer only handles composition.
 */
final class View
{
    /**
     * @param array<string, mixed> $data
     */
    public static function render(string $view, array $data = [], ?string $layout = null): string
    {
        $file = self::file($view);

        $content = self::capture($file, $data);

        if ($layout !== null) {
            $data['content'] = $content;

            return self::capture(self::file($layout), $data);
        }

        return $content;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function capture(string $file, array $data): string
    {
        extract($data, EXTR_SKIP);

        ob_start();
        try {
            include $file;
        } catch (\Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }

        return (string) ob_get_clean();
    }

    private static function file(string $view): string
    {
        $relative = str_replace(['.', '\\'], '/', $view);
        $file     = NV_BASE_PATH . '/app/Views/' . $relative . '.php';

        if (!is_file($file)) {
            throw new RuntimeException('View not found: ' . $view);
        }

        return $file;
    }
}
