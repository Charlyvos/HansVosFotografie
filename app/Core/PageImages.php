<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Portfolio;
use PDO;
use Throwable;

/**
 * Afbeeldingen die in het CMS aan een afbeeldingsplek (slot) van een pagina zijn gekoppeld, per taal.
 *
 * - Een koppeling is een rij in page_content: field_key 'image:{slot}', field_type 'image', media_id = photos.id.
 *   Alleen slots uit config/page_types.php ('images') tellen, en alleen bij de pagina waar het slot bij hoort.
 * - De publieke site vraagt per plek find($slot, $lang). Geeft dat null (geen koppeling, foto gearchiveerd of verwijderd,
 *   geen bruikbare formaten, geen database), dan gebruikt de partial 'photo' de standaardafbeelding (App\Core\Slots).
 * - Het resultaat heeft dezelfde vorm als een foto uit het portfolio (src, srcset, width, height) en gebruikt
 *   Portfolio::image(): dezelfde varianten en dezelfde URL's als de rest van de site.
 * - Alleen lezen. Schrijven gebeurt in App\Admin\PageImageAdmin.
 */
final class PageImages
{
    public const PREFIX = 'image:';

    /** @var array<string, array<string, array<string, mixed>>> taal => slot => afbeelding */
    private static array $cache = [];

    /** @var array<string, string>|null slot => paginasleutel */
    private static ?array $owners = null;

    public static function reset(): void
    {
        self::$cache = [];
    }

    /** Welke pagina hoort bij dit slot? Null als het slot niet beheerbaar is. */
    public static function pageOf(string $slot): ?string
    {
        if (self::$owners === null) {
            self::$owners = [];
            foreach (Content::schema() as $pageKey => $page) {
                foreach (array_keys($page['images']) as $name) {
                    self::$owners[(string)$name] = (string)$pageKey;
                }
            }
        }
        return self::$owners[$slot] ?? null;
    }

    /**
     * @return array{src: string, srcset: string, width: int|null, height: int|null}|null
     */
    public static function find(string $slot, string $lang): ?array
    {
        if (self::pageOf($slot) === null || preg_match('/^[a-z]{2}$/', $lang) !== 1) {
            return null;
        }
        if (!isset(self::$cache[$lang])) {
            self::$cache[$lang] = self::load($lang);
        }
        return self::$cache[$lang][$slot] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    private static function load(string $lang): array
    {
        $out = [];
        try {
            $statement = Content::pdo()->prepare(
                'SELECT g.page_key, c.field_key, c.media_id, p.variants, p.width, p.height '
                . 'FROM page_content c '
                . 'JOIN pages g ON g.id = c.page_id '
                . 'JOIN photos p ON p.id = c.media_id '
                . "WHERE c.lang = ? AND c.field_type = 'image' AND p.archived_at IS NULL"
            );
            $statement->execute([$lang]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $ids = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['media_id'], $rows)));
            $alts = Portfolio::altTexts(Content::pdo(), $ids, $lang);
            foreach ($rows as $row) {
                $key = (string)$row['field_key'];
                if (!str_starts_with($key, self::PREFIX)) {
                    continue;
                }
                $slot = substr($key, strlen(self::PREFIX));
                if (self::pageOf($slot) !== (string)$row['page_key']) {
                    continue;
                }
                $width = isset($row['width']) ? (int)$row['width'] : null;
                $height = isset($row['height']) ? (int)$row['height'] : null;
                $image = Portfolio::image((string)($row['variants'] ?? ''), $width, $height);
                if ($image !== null) {
                    $out[$slot] = $image + (isset($alts[(int)$row['media_id']]) ? ['alt' => $alts[(int)$row['media_id']]] : []);
                }
            }
        } catch (Throwable) {
            // Geen database of tabellen: dan de standaardafbeeldingen.
            return [];
        }
        return $out;
    }
}
