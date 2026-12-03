<?php
declare(strict_types=1);

namespace App\Core;

/** robots.txt en sitemap.xml. */
final class Seo
{
    public static function robots(): string
    {
        if (Config::get('noindex', true)) {
            return "User-agent: *\nDisallow: /\n";
        }
        return "User-agent: *\nAllow: /\n\nSitemap: " . site_origin() . "/sitemap.xml\n";
    }

    public static function sitemap(Router $router, string $routesFile): string
    {
        /** @var array<string, array<string, string>> $routes */
        $routes = require $routesFile;
        $origin = site_origin();
        $languages = $router->languages();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";

        foreach (array_keys($routes) as $key) {
            foreach ($languages as $lang) {
                $xml .= "  <url>\n    <loc>" . self::e($origin . $router->url($key, $lang)) . "</loc>\n";
                foreach ($languages as $alt) {
                    $xml .= '    <xhtml:link rel="alternate" hreflang="' . self::e($alt) . '" href="'
                        . self::e($origin . $router->url($key, $alt)) . '"/>' . "\n";
                }
                $xml .= '    <xhtml:link rel="alternate" hreflang="x-default" href="'
                    . self::e($origin . $router->url($key, $router->defaultLanguage())) . '"/>' . "\n";
                $xml .= "  </url>\n";
            }
        }
        return $xml . "</urlset>\n";
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
