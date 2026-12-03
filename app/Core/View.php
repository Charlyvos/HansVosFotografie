<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Rendert PHP-templates uit app/Views, optioneel binnen een layout. */
final class View
{
    /** @param array<string, mixed> $data */
    public static function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $content = self::capture($template, $data);
        if ($layout === null) {
            return $content;
        }
        return self::capture($layout, $data + ['content' => $content]);
    }

    /** @param array<string, mixed> $data */
    private static function capture(string $template, array $data): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#i', $template)) {
            throw new InvalidArgumentException("Ongeldige templatenaam: {$template}");
        }
        $file = base_path('app/Views/' . $template . '.php');
        if (!is_file($file)) {
            throw new RuntimeException("Template niet gevonden: {$template}");
        }

        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string)ob_get_clean();
    }
}
