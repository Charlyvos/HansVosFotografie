<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Content;
use PDO;
use Throwable;

/**
 * De diensten: de centrale bron voor de publieke website (dienstenpagina, homepage en menu) en voor het beheer.
 *
 * Een dienst is een rij in page_items (pagina 'services', groep 'services') met een vertaling per taal
 * (page_item_translations: anker, titel en tekst). Publiek zichtbaar is een dienst als hij gepubliceerd is
 * (is_visible = 1), niet gearchiveerd is (archived_at is leeg) en in de gevraagde taal een titel en anker heeft.
 * De volgorde is die van het CMS (sort_order). Op de homepage staan alleen uitgelichte diensten (is_featured).
 *
 * Een anker is per taal en wordt bij het aanmaken afgeleid van de titel in die taal. Daarna verandert het niet
 * meer vanzelf (zie App\Admin\ServiceAdmin). Oude ankers staan in page_item_slug_aliases.
 */
final class Services
{
    public const PAGE = 'services';
    public const GROUP = 'services';

    /**
     * Staan er diensten in de database (in welke status dan ook)? Dan is de database de enige bron en valt de site
     * nooit terug op de standaardlijst, ook niet als alle diensten gearchiveerd of verborgen zijn.
     */
    public static function seeded(): bool
    {
        try {
            $statement = Content::pdo()->prepare(
                'SELECT COUNT(*) FROM page_items i JOIN pages p ON p.id = i.page_id WHERE p.page_key = ? AND i.item_group = ?'
            );
            $statement->execute([self::PAGE, self::GROUP]);
            return (int)$statement->fetchColumn() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * De diensten die publiek zichtbaar zijn in deze taal, op volgorde van het CMS.
     * Een dienst zonder titel of anker in deze taal wordt overgeslagen (de rest blijft staan).
     *
     * 'image' is de foto uit de mediabibliotheek die in het CMS aan de dienst is gekoppeld (page_items.media_id, dus voor
     * alle talen gelijk), in dezelfde vorm als een portfoliofoto. Null als er geen is, de foto gearchiveerd is of geen
     * bruikbare formaten heeft: dan toont de website de standaardafbeelding of placeholder.
     *
     * @return list<array{key: string, slug: string, title: string, text: string, featured: bool, aliases: list<string>, image: array{src: string, srcset: string, width: int|null, height: int|null}|null}>
     */
    public static function published(string $lang): array
    {
        if (preg_match('/^[a-z]{2}$/', $lang) !== 1) {
            return [];
        }

        try {
            $pdo = Content::pdo();
            $statement = $pdo->prepare(
                'SELECT i.id, i.item_key, i.is_featured, i.media_id, t.slug, t.title, t.body '
                . 'FROM page_items i '
                . 'JOIN pages p ON p.id = i.page_id '
                . 'LEFT JOIN page_item_translations t ON t.item_id = i.id AND t.lang = ? '
                . 'WHERE p.page_key = ? AND i.item_group = ? AND i.is_visible = 1 AND i.archived_at IS NULL '
                . 'ORDER BY i.sort_order, i.id'
            );
            $statement->execute([$lang, self::PAGE, self::GROUP]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

            $aliases = [];
            $statement = $pdo->prepare('SELECT item_id, slug FROM page_item_slug_aliases WHERE lang = ? ORDER BY id');
            $statement->execute([$lang]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $aliases[(int)$row['item_id']][] = (string)$row['slug'];
            }
        } catch (Throwable) {
            return [];
        }

        // De foto's van de diensten (een query, via Portfolio: de enige plek die foto's voor de publieke site leest).
        $images = Portfolio::images(array_map(static fn(array $row): int => (int)($row['media_id'] ?? 0), $rows), Content::pdo(), $lang);

        $list = [];
        foreach ($rows as $row) {
            $slug = trim((string)($row['slug'] ?? ''));
            $title = trim((string)($row['title'] ?? ''));
            if ($slug === '' || $title === '') {
                continue;
            }
            $list[] = [
                'key' => (string)$row['item_key'],
                'slug' => $slug,
                'title' => (string)$row['title'],
                'text' => (string)($row['body'] ?? ''),
                'featured' => (int)$row['is_featured'] === 1,
                'image' => $images[(int)($row['media_id'] ?? 0)] ?? null,
                'aliases' => array_values(array_filter(
                    $aliases[(int)$row['id']] ?? [],
                    static fn(string $alias): bool => $alias !== $slug
                )),
            ];
        }
        return $list;
    }

    /**
     * Maakt een anker (slug) van een titel: kleine letters, cijfers en streepjes. Nederlandse en andere
     * Europese letters met accent worden gewone letters (Café wordt cafe). Wat overblijft aan andere tekens
     * wordt een streepje. Leeg resultaat wordt 'dienst'. Maximaal 60 tekens.
     */
    public static function slugify(string $title): string
    {
        $text = mb_strtolower(trim($title), 'UTF-8');
        $text = strtr($text, [
            'ä' => 'a', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a',
            'ç' => 'c', 'ć' => 'c', 'č' => 'c',
            'ë' => 'e', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e',
            'ï' => 'i', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ī' => 'i',
            'ñ' => 'n', 'ń' => 'n',
            'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'ō' => 'o',
            'ś' => 's', 'š' => 's',
            'ü' => 'u', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ū' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
            'ź' => 'z', 'ž' => 'z', 'ż' => 'z',
            'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ĳ' => 'ij', 'þ' => 'th', 'ð' => 'd', 'ł' => 'l',
            '&' => ' en ',
        ]);
        $text = trim((string)preg_replace('/[^a-z0-9]+/', '-', $text), '-');
        if (strlen($text) > 60) {
            $text = rtrim(substr($text, 0, 60), '-');
        }
        return $text === '' ? 'dienst' : $text;
    }
}
