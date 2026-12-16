<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Content;
use App\Core\Settings;
use PDO;
use Throwable;

/**
 * Boeken, publicaties, prijzen en exposities op de pagina Over Hans.
 *
 * Een item is een rij in page_items (pagina 'about', groep books, publications, awards of exhibitions) met jaar
 * (page_items.item_year) en per taal een titel en toelichting (page_item_translations.title en .body). Eenzelfde structuur voor
 * alle vier de soorten. Is een taalveld leeg, dan geldt de Nederlandse tekst.
 *
 * Bron: zodra het CMS de lijsten heeft overgenomen (settings 'records.source' = 'cms', gezet door App\Core\RecordSeeder) is de
 * database de enige bron, ook als alle lijsten leeg zijn. Daarvoor, of als de migratie ontbreekt, geldt config/placeholder_content.php,
 * precies zoals voorheen.
 */
final class Records
{
    public const PAGE = 'about';
    public const GROUPS = ['books', 'publications', 'awards', 'exhibitions'];
    public const SOURCE_KEY = 'records.source';
    public const SOURCE_CMS = 'cms';

    /** Neemt het CMS de lijsten over? */
    public static function usesCms(?PDO $pdo = null): bool
    {
        try {
            $pdo ??= Content::pdo();
            if (Settings::read($pdo, [self::SOURCE_KEY])[self::SOURCE_KEY] !== self::SOURCE_CMS) {
                return false;
            }
            $pdo->query('SELECT item_year FROM page_items LIMIT 1')->closeCursor();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, list<array{year: string, title: string, detail: string}>> groep => items, op volgorde van het CMS
     */
    public static function grouped(string $lang, ?PDO $pdo = null): array
    {
        if (!self::usesCms($pdo)) {
            return PlaceholderContent::publications();
        }

        $out = array_fill_keys(self::GROUPS, []);
        if (preg_match('/^[a-z]{2}$/', $lang) !== 1) {
            return $out;
        }
        try {
            $pdo ??= Content::pdo();
            $statement = $pdo->prepare(
                'SELECT i.item_group, i.item_year, tl.title AS title_l, tl.body AS body_l, tf.title AS title_f, tf.body AS body_f '
                . 'FROM page_items i JOIN pages p ON p.id = i.page_id '
                . 'LEFT JOIN page_item_translations tl ON tl.item_id = i.id AND tl.lang = :lang '
                . "LEFT JOIN page_item_translations tf ON tf.item_id = i.id AND tf.lang = 'nl' "
                . 'WHERE p.page_key = :page AND i.is_visible = 1 AND i.archived_at IS NULL '
                . 'ORDER BY i.sort_order, i.id'
            );
            $statement->execute(['lang' => $lang, 'page' => self::PAGE]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $group = (string)$row['item_group'];
                if (!isset($out[$group])) {
                    continue;
                }
                $title = self::first($row['title_l'] ?? null, $row['title_f'] ?? null);
                if ($title === '') {
                    continue;
                }
                $out[$group][] = [
                    'year' => trim((string)($row['item_year'] ?? '')),
                    'title' => $title,
                    'detail' => self::first($row['body_l'] ?? null, $row['body_f'] ?? null),
                ];
            }
        } catch (Throwable) {
            return PlaceholderContent::publications();
        }
        return $out;
    }

    private static function first(mixed $a, mixed $b): string
    {
        $a = trim((string)($a ?? ''));
        return $a !== '' ? $a : trim((string)($b ?? ''));
    }
}
