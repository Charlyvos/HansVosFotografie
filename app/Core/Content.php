<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

/**
 * Bewerkbare paginainhoud uit de database, met een veilige terugval.
 *
 * - De database is de bron voor de teksten die in config/page_types.php staan, voor de paginatitel (nav.*),
 *   de beschrijving (meta.*), de SEO-titel. De diensten staan in App\Models\Services.
 * - Is er niets in de database, ontbreken de tabellen, of is een waarde leeg, dan geeft deze klasse niets terug
 *   en gebruikt de site de tekst uit lang/*.php. De site toont dus nooit een lege pagina.
 * - Alleen sleutels uit config/page_types.php worden overgenomen. Een rij in de database voor een andere
 *   sleutel (bijvoorbeeld een menutekst of een veld van een andere pagina) wordt genegeerd.
 * - De waarden worden per verzoek een keer opgehaald en onthouden.
 */
final class Content
{
    private static ?PDO $pdo = null;

    /** @var array<string, array<string, string>> */
    private static array $values = [];

    /** @var array<string, array<string, true>> taal => sleutels waarvan de opgeslagen waarde expliciet rich text is */
    private static array $rich = [];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $schema = null;

    /** @var array<string, string>|null */
    private static ?array $index = null;

    /** Voor tests en scripts: een andere verbinding gebruiken dan de standaard. */
    public static function useConnection(?PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::reset();
    }

    /** Onthouden waarden wissen (na een wijziging in de database). */
    public static function reset(): void
    {
        self::$values = [];
        self::$rich = [];
        PageImages::reset();
        Social::reset();
    }

    /**
     * De pagina's, secties en velden uit config/page_types.php.
     *
     * 'images' bevat de beheerbare afbeeldingsposities van de pagina: plaatsnaam (slot) => label.
     *
     * @return array<string, array{type: string, label: string, sort: int, locked: bool, sections: array<string, mixed>, fields: array<string, array{type: string, label: string, section: string}>, items: array<string, mixed>, images: array<string, string>}>
     */
    public static function schema(): array
    {
        if (self::$schema === null) {
            $raw = (array)require base_path('config/page_types.php');
            $schema = [];
            foreach ($raw as $pageKey => $page) {
                $page = (array)$page;
                $fields = [];
                foreach ((array)($page['sections'] ?? []) as $sectionKey => $section) {
                    foreach ((array)(((array)$section)['fields'] ?? []) as $fieldKey => $definition) {
                        $definition = (array)$definition;
                        $fields[(string)$fieldKey] = [
                            'type' => (string)($definition[0] ?? 'text'),
                            'label' => (string)($definition[1] ?? $fieldKey),
                            'section' => (string)$sectionKey,
                        ];
                    }
                }
                $schema[(string)$pageKey] = [
                    'type' => (string)($page['type'] ?? 'standard'),
                    'label' => (string)($page['label'] ?? $pageKey),
                    'sort' => (int)($page['sort'] ?? 0),
                    'locked' => (bool)($page['locked'] ?? false),
                    'sections' => (array)($page['sections'] ?? []),
                    'fields' => $fields,
                    'items' => (array)($page['items'] ?? []),
                    'images' => array_map('strval', (array)($page['images'] ?? [])),
                ];
            }
            self::$schema = $schema;
        }
        return self::$schema;
    }

    /** @return list<string> */
    public static function pageKeys(): array
    {
        return array_keys(self::schema());
    }

    /** @return array<string, array{type: string, label: string, section: string}> */
    public static function fields(string $pageKey): array
    {
        return self::schema()[$pageKey]['fields'] ?? [];
    }

    /** Veldsleutel => paginasleutel. */
    public static function fieldIndex(): array
    {
        if (self::$index === null) {
            $index = [];
            foreach (self::schema() as $pageKey => $page) {
                foreach (array_keys($page['fields']) as $fieldKey) {
                    $index[$fieldKey] = $pageKey;
                }
            }
            self::$index = $index;
        }
        return self::$index;
    }

    /** Waarde uit de database voor een vertaalsleutel, of null als de terugval op lang/*.php moet. */
    public static function override(string $key, string $lang): ?string
    {
        return self::values($lang)[$key] ?? null;
    }

    /**
     * Is de opgeslagen waarde van deze sleutel expliciet als rich text opgeslagen (page_content.field_type = 'richtext')?
     * Alleen een marker uit de database; of het veld rich text MAG zijn en de weergave regelt App\Core\Rich.
     */
    public static function isRich(string $key, string $lang): bool
    {
        self::values($lang);
        return isset(self::$rich[$lang][$key]);
    }

    /** Eigen SEO-titel van een pagina, of null voor de standaardtitel. */
    public static function seoTitle(string $pageKey, string $lang): ?string
    {
        return self::values($lang)['seo_title.' . $pageKey] ?? null;
    }

    /** De verbinding die deze klasse gebruikt (ook voor App\Models\Services, zodat alles dezelfde database gebruikt). */
    public static function pdo(): PDO
    {
        return self::$pdo ?? Database::connection();
    }

    /** @return array<string, string> */
    private static function values(string $lang): array
    {
        if (isset(self::$values[$lang])) {
            return self::$values[$lang];
        }

        $out = [];
        $rich = [];
        if (preg_match('/^[a-z]{2}$/', $lang) === 1) {
            try {
                $pdo = self::$pdo ?? Database::connection();
                $index = self::fieldIndex();

                $statement = $pdo->prepare(
                    'SELECT p.page_key, c.field_key, c.field_value, c.field_type '
                    . 'FROM page_content c JOIN pages p ON p.id = c.page_id WHERE c.lang = ?'
                );
                $statement->execute([$lang]);
                foreach ($statement->fetchAll() as $row) {
                    $key = (string)$row['field_key'];
                    $value = (string)($row['field_value'] ?? '');
                    // Alleen velden van de juiste pagina, en nooit een lege waarde.
                    if (($index[$key] ?? null) === (string)$row['page_key'] && trim($value) !== '') {
                        $out[$key] = $value;
                        if ((string)($row['field_type'] ?? '') === 'richtext') {
                            $rich[$key] = true;
                        }
                    }
                }

                $known = array_flip(self::pageKeys());
                $statement = $pdo->prepare(
                    'SELECT p.page_key, t.title, t.seo_title, t.seo_description '
                    . 'FROM page_translations t JOIN pages p ON p.id = t.page_id WHERE t.lang = ?'
                );
                $statement->execute([$lang]);
                foreach ($statement->fetchAll() as $row) {
                    $pageKey = (string)$row['page_key'];
                    if (!isset($known[$pageKey])) {
                        continue;
                    }
                    if (trim((string)($row['title'] ?? '')) !== '') {
                        $out['nav.' . $pageKey] = (string)$row['title'];
                    }
                    if (trim((string)($row['seo_description'] ?? '')) !== '') {
                        $out['meta.' . $pageKey] = (string)$row['seo_description'];
                    }
                    if (trim((string)($row['seo_title'] ?? '')) !== '') {
                        $out['seo_title.' . $pageKey] = (string)$row['seo_title'];
                    }
                }
            } catch (Throwable) {
                // Geen database of tabellen: dan de teksten uit lang/*.php.
                $out = [];
                $rich = [];
            }
        }
        self::$rich[$lang] = $rich;
        return self::$values[$lang] = $out;
    }
}
