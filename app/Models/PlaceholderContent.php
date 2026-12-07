<?php
declare(strict_types=1);

namespace App\Models;

/**
 * Inhoud uit config/placeholder_content.php (categorieen, video's, publicaties) en de lijst met diensten.
 * De diensten komen uit de database (zie App\Models\Services). Alleen als er nog helemaal geen diensten in de
 * database staan, geldt de lijst uit config/placeholder_content.php.
 * De rest wordt later vervangen door databasemodellen met dezelfde uitvoer.
 */
final class PlaceholderContent
{
    /** @return list<array{key: string, slug: string, title: string, slot: string, count: int}> */
    public static function categories(string $lang): array
    {
        $items = [];
        foreach (self::data()['portfolio_categories'] as $c) {
            $items[] = [
                'key' => (string)$c['key'],
                'slug' => (string)($c['slug'][$lang] ?? $c['key']),
                'title' => (string)($c['title'][$lang] ?? $c['key']),
                'slot' => (string)$c['slot'],
                'count' => (int)$c['count'],
            ];
        }
        return $items;
    }

    /**
     * De publiek zichtbare diensten, op volgorde van het CMS. Staan er diensten in de database, dan is dat de enige
     * bron (ook als er geen enkele zichtbaar is). De configuratie geldt alleen voor een database zonder diensten.
     * 'text' is leeg als de tekst uit het taalbestand moet komen (zie PageController::services).
     *
     * @return list<array{key: string, slug: string, title: string, text?: string, featured: bool, aliases: list<string>}>
     */
    public static function services(string $lang): array
    {
        if (Services::seeded()) {
            return Services::published($lang);
        }
        return self::configServices($lang);
    }

    /** De diensten uit config/placeholder_content.php (ook de bron voor het seed-script). */
    public static function configServices(string $lang): array
    {
        $items = [];
        foreach (self::data()['services'] as $s) {
            $items[] = [
                'key' => (string)$s['key'],
                'slug' => (string)($s['slug'][$lang] ?? ''),
                'title' => (string)($s['title'][$lang] ?? ''),
                'featured' => !empty($s['featured']),
                'aliases' => [],
            ];
        }
        return $items;
    }

    /** @return list<array{title: string, url: string}> */
    public static function videos(): array
    {
        $items = [];
        foreach (self::data()['videos'] as $v) {
            $items[] = ['title' => (string)$v['title'], 'url' => (string)($v['url'] ?? '')];
        }
        return $items;
    }

    /**
     * Boeken, publicaties, prijzen en exposities (nog leeg zolang Hans ze niet heeft aangeleverd).
     *
     * @return array<string, list<array{year: string, title: string, detail: string}>>
     */
    public static function publications(): array
    {
        $out = ['books' => [], 'publications' => [], 'awards' => [], 'exhibitions' => []];
        foreach ((array)(self::data()['publications'] ?? []) as $group => $items) {
            if (!isset($out[$group])) {
                continue;
            }
            foreach ((array)$items as $item) {
                $out[$group][] = [
                    'year' => (string)($item['year'] ?? ''),
                    'title' => (string)($item['title'] ?? ''),
                    'detail' => (string)($item['detail'] ?? ''),
                ];
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function data(): array
    {
        static $data = null;
        if ($data === null) {
            $data = (array)require base_path('config/placeholder_content.php');
        }
        return $data;
    }
}
