<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Config;
use App\Core\Database;
use App\Core\HomePhotos;
use App\Core\Slots;
use PDO;
use Throwable;

/**
 * Categorieen en foto's van het portfolio.
 * Staan er categorieen in de database, dan komt alles daaruit (zie scripts/import-photos.php).
 * Anders worden tijdelijke placeholders getoond (config/placeholder_content.php).
 */
final class Portfolio
{
    /** URL-pad van de geimporteerde bestanden. Hoort bij PhotoImporter::defaultMediaDir(). */
    public const MEDIA_URL = '/media/photos/';

    private const PHOTO_SELECT = 'SELECT p.id, p.file_key, p.width, p.height, p.variants, p.photo_year, '
        . 'tl.title AS title_l, tl.location AS location_l, tl.alt_text AS alt_l, '
        . 'tf.title AS title_f, tf.location AS location_f, tf.alt_text AS alt_f ';

    private const PHOTO_JOINS = ' LEFT JOIN photo_translations tl ON tl.photo_id = p.id AND tl.lang = :lang'
        . ' LEFT JOIN photo_translations tf ON tf.photo_id = p.id AND tf.lang = :fallback';

    /**
     * Bestaat de kolom voor gearchiveerde portfolio-items (migratie 007)? Zo niet, dan blijft de site gewoon werken
     * en is er nog niets gearchiveerd.
     */
    public static function hasItemArchive(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT portfolio_archived_at FROM photos WHERE 1 = 0');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Categorieen voor menu, tegels en tabs.
     *
     * @return list<array{key: string, id: int|null, slug: string, slugs: array<string, string>, title: string, slot: string, cover: array<string, mixed>|null, count: int}>
     */
    public static function categories(string $lang, bool $withCover = false, ?PDO $pdo = null): array
    {
        $rows = self::dbCategories($pdo);
        if ($rows === [] && !self::hasCategories($pdo)) {
            return self::placeholderCategories($lang);
        }

        $out = [];
        foreach ($rows as $row) {
            $titles = $row['titles'];
            $slugs = $row['slugs'];
            $slug = $slugs[$lang] ?? $slugs['nl'] ?? (string)reset($slugs);
            $title = $titles[$lang] ?? $titles['nl'] ?? (string)reset($titles);
            $key = $slugs['nl'] ?? $slug;

            $allSlugs = [];
            foreach (self::languages() as $code) {
                $allSlugs[$code] = $slugs[$code] ?? $slugs['nl'] ?? $slug;
            }

            $cover = null;
            if ($withCover) {
                $first = self::dbPhotos($pdo, $row['id'], $lang, 1);
                $cover = $first[0]['image'] ?? null;
            }

            $out[] = [
                'key' => $key,
                'id' => $row['id'],
                'slug' => $slug,
                'slugs' => $allSlugs,
                'title' => $title,
                'slot' => 'tile-' . $key,
                'cover' => $cover,
                'count' => 0,
            ];
        }
        return $out;
    }

    /**
     * Categorieen met al hun foto's, voor de tabs op /portfolio/.
     *
     * @return list<array<string, mixed>>
     */
    public static function tabs(string $lang, ?PDO $pdo = null): array
    {
        $tabs = self::categories($lang, false, $pdo);
        foreach ($tabs as $i => $tab) {
            $photos = $tab['id'] !== null
                ? self::dbPhotos($pdo, (int)$tab['id'], $lang)
                : self::placeholderPhotos($tab);
            $tabs[$i]['photos'] = $photos;
            $tabs[$i]['count'] = count($photos);
            $tabs[$i]['cover'] = $photos[0]['image'] ?? null;
        }
        return $tabs;
    }

    /**
     * De vier handmatig gekozen foto's voor de homepage, op de volgorde van het CMS (positie 1 tot en met 4, zie
     * App\\Core\\HomePhotos). Onafhankelijk van de portfoliocategorieen. Een lege positie, een gearchiveerde foto, een
     * verdwenen foto of een foto zonder bruikbare formaten wordt overgeslagen: er verschijnt nooit een kapotte afbeelding
     * en er is geen automatische aanvulling. Dezelfde foto komt hooguit een keer voor.
     *
     * @return list<array<string, mixed>> tussen 0 en $limit foto's
     */
    public static function selection(string $lang, int $limit = HomePhotos::COUNT, ?PDO $pdo = null): array
    {
        try {
            $pdo ??= Database::connection();
            $positions = array_slice(HomePhotos::ids($pdo), 0, max(0, $limit), true);
            if ($positions === []) {
                return [];
            }

            $ids = array_values(array_unique($positions));
            $params = ['lang' => $lang, 'fallback' => 'nl'];
            $names = [];
            foreach ($ids as $n => $id) {
                $params['id' . $n] = $id;
                $names[] = ':id' . $n;
            }
            $statement = $pdo->prepare(
                self::PHOTO_SELECT . 'FROM photos p' . self::PHOTO_JOINS
                . ' WHERE p.archived_at IS NULL AND p.id IN (' . implode(', ', $names) . ')'
            );
            $statement->execute($params);
            $byId = [];
            foreach ($statement->fetchAll() as $row) {
                $byId[(int)$row['id']] = self::photoFromRow($row);
            }
        } catch (Throwable) {
            // Geen database of tabel: dan geen foto's (en dus geen kapotte afbeeldingen).
            return [];
        }

        $photos = [];
        $seen = [];
        foreach ($positions as $id) {
            if (isset($seen[$id]) || !isset($byId[$id]) || $byId[$id]['image'] === null) {
                continue;
            }
            $seen[$id] = true;
            $photos[] = $byId[$id];
        }
        return $photos;
    }

    /**
     * Oude categorie-URL's (/portfolio/architectuur-industrie/) sturen door naar het tabblad
     * op de portfoliopagina (/portfolio/#architectuur-industrie).
     */
    public static function legacyRedirect(string $path, ?PDO $pdo = null): ?string
    {
        if (!preg_match('#^/(?:(en)/)?portfolio/([a-z0-9-]+)/?$#i', $path, $m)) {
            return null;
        }
        $lang = ($m[1] ?? '') !== '' ? strtolower($m[1]) : (string)Config::get('default_language', 'nl');
        $slug = strtolower($m[2]);

        foreach (self::categories($lang, false, $pdo) as $category) {
            if (in_array($slug, $category['slugs'], true)) {
                $prefix = $lang === Config::get('default_language', 'nl') ? '' : '/' . $lang;
                return $prefix . '/portfolio/#' . $category['slugs'][$lang];
            }
        }
        return null;
    }

    /** Beeldverhouding als CSS-waarde ("1280 / 853"), zodat een foto zonder bijsnijden en zonder verspringen past. */
    public static function ratio(?int $width, ?int $height): ?string
    {
        return $width && $height && $width > 0 && $height > 0 ? $width . ' / ' . $height : null;
    }

    public static function orientation(?int $width, ?int $height): string
    {
        if (!$width || !$height) {
            return '';
        }
        $ratio = $width / $height;
        return $ratio > 1.15 ? 'landscape' : ($ratio < 0.87 ? 'portrait' : 'square');
    }

    // ------------------------------------------------------------------ database

    /** Zijn er eigen categorieen (ook verborgen; websitebeelden telt niet)? Dan nooit terugvallen op de voorbeeldlijst. */
    private static function hasCategories(?PDO $pdo): bool
    {
        try {
            $pdo ??= Database::connection();
            return (int)$pdo->query(
                "SELECT COUNT(*) FROM categories c WHERE NOT EXISTS (SELECT 1 FROM category_translations t "
                . "WHERE t.category_id = c.id AND t.slug IN ('websitebeelden', 'website-images'))"
            )->fetchColumn() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<array{id: int, titles: array<string, string>, slugs: array<string, string>}> */
    private static function dbCategories(?PDO $pdo): array
    {
        try {
            $pdo ??= Database::connection();
            $categories = $pdo->query('SELECT id FROM categories WHERE is_visible = 1 ORDER BY sort_order, id')->fetchAll();
            if ($categories === []) {
                return [];
            }
            $translations = $pdo->query('SELECT category_id, lang, title, slug FROM category_translations')->fetchAll();
        } catch (Throwable) {
            return [];
        }

        $byId = [];
        foreach ($translations as $t) {
            $byId[(int)$t['category_id']][(string)$t['lang']] = $t;
        }

        $out = [];
        foreach ($categories as $category) {
            $id = (int)$category['id'];
            $rows = $byId[$id] ?? [];
            if ($rows === []) {
                continue;
            }
            $titles = [];
            $slugs = [];
            foreach ($rows as $code => $row) {
                $titles[$code] = (string)$row['title'];
                $slugs[$code] = (string)$row['slug'];
            }
            $out[] = ['id' => $id, 'titles' => $titles, 'slugs' => $slugs];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function dbPhotos(?PDO $pdo, int $categoryId, string $lang, ?int $limit = null): array
    {
        try {
            $pdo ??= Database::connection();
            $sql = self::PHOTO_SELECT . 'FROM photo_category pc JOIN photos p ON p.id = pc.photo_id'
                . self::PHOTO_JOINS . ' WHERE pc.category_id = :cat AND p.archived_at IS NULL'
                . (self::hasItemArchive($pdo) ? ' AND p.portfolio_archived_at IS NULL' : '')
                . ' ORDER BY pc.sort_order, p.id';
            if ($limit !== null) {
                $sql .= ' LIMIT ' . (int)$limit;
            }
            $statement = $pdo->prepare($sql);
            $statement->execute(['lang' => $lang, 'fallback' => 'nl', 'cat' => $categoryId]);
            $rows = $statement->fetchAll();
        } catch (Throwable) {
            return [];
        }
        return array_map(static fn(array $row): array => self::photoFromRow($row), $rows);
    }

    /** @param array<string, mixed> $row */
    private static function photoFromRow(array $row): array
    {
        $title = self::first($row['title_l'] ?? null, $row['title_f'] ?? null);
        $location = self::first($row['location_l'] ?? null, $row['location_f'] ?? null);
        $alt = self::first($row['alt_l'] ?? null, $row['alt_f'] ?? null);
        $width = isset($row['width']) ? (int)$row['width'] : null;
        $height = isset($row['height']) ? (int)$row['height'] : null;

        return [
            'id' => (int)$row['id'],
            'title' => $title,
            'alt' => $alt !== '' ? $alt : $title,
            'location' => $location,
            'year' => isset($row['photo_year']) ? (int)$row['photo_year'] : null,
            'label' => $title,
            'slot' => '',
            'image' => self::image((string)($row['variants'] ?? ''), $width, $height),
            'orientation' => self::orientation($width, $height),
            'width' => $width,
            'height' => $height,
            'ratio' => self::ratio($width, $height),
        ];
    }

    /**
     * Afbeeldingen van losse foto's uit de mediabibliotheek op id (bijvoorbeeld de foto van een dienst), in dezelfde vorm
     * als image(). Gearchiveerde foto's, onbekende id's en foto's zonder bruikbare formaten ontbreken in het resultaat.
     *
     * @param list<int> $ids
     * @return array<int, array{src: string, srcset: string, width: int|null, height: int|null}> foto-id => afbeelding
     */
    public static function images(array $ids, ?PDO $pdo = null, string $lang = 'nl'): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        try {
            $pdo ??= Database::connection();
            $statement = $pdo->prepare(
                'SELECT id, width, height, variants FROM photos WHERE archived_at IS NULL AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
            );
            $statement->execute($ids);
            $rows = $statement->fetchAll();
            $alts = self::altTexts($pdo, $ids, $lang);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $image = self::image(
                (string)($row['variants'] ?? ''),
                isset($row['width']) ? (int)$row['width'] : null,
                isset($row['height']) ? (int)$row['height'] : null
            );
            if ($image !== null) {
                $out[(int)$row['id']] = $image + (isset($alts[(int)$row['id']]) ? ['alt' => $alts[(int)$row['id']]] : []);
            }
        }
        return $out;
    }

    /**
     * Ingevulde alt-teksten in deze taal, anders Nederlands. Foto's zonder alt-tekst ontbreken.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public static function altTexts(PDO $pdo, array $ids, string $lang): array
    {
        if ($ids === []) {
            return [];
        }
        $statement = $pdo->prepare(
            'SELECT photo_id, lang, alt_text FROM photo_translations WHERE photo_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        $statement->execute(array_values($ids));
        $byLang = [];
        foreach ($statement->fetchAll() as $row) {
            if (trim((string)$row['alt_text']) !== '') {
                $byLang[(string)$row['lang']][(int)$row['photo_id']] = (string)$row['alt_text'];
            }
        }
        return ($byLang[$lang] ?? []) + ($byLang['nl'] ?? []);
    }

    /** @return array{src: string, srcset: string, width: int|null, height: int|null}|null */
    public static function image(string $json, ?int $width, ?int $height): ?array
    {
        $variants = json_decode($json, true);
        if (!is_array($variants)) {
            return null;
        }

        $valid = [];
        foreach ($variants as $variant) {
            $file = (string)($variant['f'] ?? '');
            $w = (int)($variant['w'] ?? 0);
            if ($w > 0 && preg_match('/^[A-Za-z0-9._-]+$/', $file)) {
                $valid[] = ['url' => self::MEDIA_URL . $file, 'w' => $w];
            }
        }
        if ($valid === []) {
            return null;
        }
        usort($valid, static fn(array $a, array $b): int => $a['w'] <=> $b['w']);

        $srcset = implode(', ', array_map(static fn(array $v): string => $v['url'] . ' ' . $v['w'] . 'w', $valid));
        $middle = $valid[intdiv(count($valid) - 1, 2)];

        return [
            'src' => $middle['url'],
            'srcset' => $srcset,
            'width' => $width ?: null,
            'height' => $height ?: null,
        ];
    }

    // ------------------------------------------------------------------ placeholders

    /** @return list<array{key: string, id: null, slug: string, slugs: array<string, string>, title: string, slot: string, cover: null, count: int}> */
    private static function placeholderCategories(string $lang): array
    {
        $perLang = [];
        foreach (self::languages() as $code) {
            foreach (PlaceholderContent::categories($code) as $category) {
                $perLang[$category['key']][$code] = $category;
            }
        }

        $out = [];
        foreach (PlaceholderContent::categories($lang) as $category) {
            $slugs = [];
            foreach (self::languages() as $code) {
                $slugs[$code] = $perLang[$category['key']][$code]['slug'] ?? $category['slug'];
            }
            $out[] = [
                'key' => $category['key'],
                'id' => null,
                'slug' => $category['slug'],
                'slugs' => $slugs,
                'title' => $category['title'],
                'slot' => $category['slot'],
                'cover' => null,
                'count' => $category['count'],
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $category @return list<array<string, mixed>> */
    private static function placeholderPhotos(array $category): array
    {
        $photos = [];
        for ($n = 1; $n <= (int)$category['count']; $n++) {
            $photos[] = self::placeholder('cat-' . $category['key'] . '-' . $n, $category['title'] . ' ' . $n);
        }
        return $photos;
    }

    /** @return array<string, mixed> */
    private static function placeholder(string $slot, string $label): array
    {
        // Staat er een testfoto in public/assets/img/slots/, dan telt de afmeting daarvan mee voor de indeling.
        $found = Slots::find($slot);
        $width = $found['width'] ?? null;
        $height = $found['height'] ?? null;
        // Zonder echte afmetingen krijgt een placeholder een wisselende, maar vaste beeldverhouding,
        // zodat het masonry-raster ook met placeholders een realistisch beeld geeft.
        $patterns = ['4 / 5', '3 / 2', '1 / 1', '2 / 3', '16 / 10', '5 / 4', '3 / 4', '2 / 1'];
        $ratio = self::ratio($width, $height) ?? $patterns[abs(crc32($slot)) % count($patterns)];
        return [
            'id' => null,
            'title' => '',
            'alt' => '',
            'location' => '',
            'year' => null,
            'label' => $label,
            'slot' => $slot,
            'image' => null,
            'orientation' => $found !== null ? self::orientation($found['width'], $found['height']) : '',
            'width' => $width,
            'height' => $height,
            'ratio' => $ratio,
        ];
    }

    // ------------------------------------------------------------------ hulpfuncties

    /** @return list<string> */
    private static function languages(): array
    {
        return array_values((array)Config::get('languages', ['nl', 'en']));
    }

    private static function first(mixed $a, mixed $b): string
    {
        if ($a !== null && $a !== '') {
            return (string)$a;
        }
        return (string)($b ?? '');
    }
}
