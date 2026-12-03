<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Frame-Options: SAMEORIGIN');
        if (Config::get('noindex', true)) {
            header('X-Robots-Tag: noindex, nofollow');
        }
    }

    public static function html(string $body, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        self::output($body);
    }

    public static function text(string $body, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        self::output($body);
    }

    public static function raw(string $body, string $contentType, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: ' . $contentType);
        self::output($body);
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        self::output((string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    public static function redirect(string $location, int $status = 301): void
    {
        $location = str_replace(["\r", "\n"], '', $location);
        http_response_code($status);
        header('Location: ' . $location);
    }

    private static function output(string $body): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $body;
        }
    }
}
