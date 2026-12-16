<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Content;
use App\Core\Rich;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Centraal paginabeheer (mijlpaal 2b): overzicht, formulier, validatie en opslaan van de inhoud van de vaste pagina's.
 *
 * - Gebruikt alleen de tabellen pages, page_translations en page_content en het schema uit config/page_types.php
 *   (via App\Core\Content). Er is geen databasewijziging nodig.
 * - De diensten (herhaalde onderdelen) worden niet hier beheerd maar in App\Admin\ServiceAdmin (mijlpaal 2c).
 * - Alle SQL gebruikt prepared statements met alleen vaste tekst in de query. Standaard-SQL, dus SQLite en MySQL.
 * - Opslaan is alles of niets: bij een validatiefout wordt niets geschreven. Per keer wordt een pagina in een taal
 *   opgeslagen; de andere taal en andere pagina's blijven onaangeraakt.
 * - Alleen velden uit het schema worden opgeslagen. Onbekende velden in het formulier worden genegeerd.
 * - Waarden zijn platte tekst. De publieke templates escapen alles met e(), dus HTML wordt nooit uitgevoerd.
 *   Uitzondering: velden in config/rich_text.php (nu twee contactteksten) worden als opgeschoonde HTML opgeslagen (field_type 'richtext').
 */
final class PageAdmin
{
    public const TEXT_MAX = 255;
    public const LONGTEXT_MAX = 4000;
    public const TITLE_MAX = 255;
    public const SEO_TITLE_MAX = 255;
    public const SEO_DESCRIPTION_MAX = 300;

    /** Leesbare namen voor de paginatypen (waarde in pages.page_type). */
    private const TYPE_LABELS = [
        'home' => 'Homepage',
        'portfolio' => 'Portfolio (tabs per categorie)',
        'about' => 'Over Hans',
        'services' => 'Diensten (eigen beheer onder Diensten)',
        'prints' => 'Fotoprints',
        'workshops' => 'Workshops',
        'contact' => 'Contact (formulier)',
    ];

    /** @var array<string, array<string, mixed>> */
    private static array $messages = [];

    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    public function isLanguage(string $lang): bool
    {
        return in_array($lang, $this->languages, true);
    }

    /** Is dit een pagina uit config/page_types.php? (De 404-pagina en onbekende sleutels niet.) */
    public function isPage(string $pageKey): bool
    {
        return preg_match('/^[a-z0-9_-]{1,60}$/', $pageKey) === 1 && in_array($pageKey, Content::pageKeys(), true);
    }

    // ------------------------------------------------------------------ overzicht

    /**
     * Alle pagina's: eerst die uit het schema (op volgorde), daarna pagina's in de database zonder paginatype.
     *
     * @return list<array{key: string, name: string, type: string, typeLabel: string, locked: bool, inDatabase: bool, editable: bool, published: bool|null, langs: array<string, array{filled: int, total: int, complete: bool}>}>
     */
    public function overview(): array
    {
        $schema = Content::schema();

        $pages = [];
        $statement = $this->pdo->query('SELECT id, page_key, page_type, is_system, sort_order FROM pages ORDER BY sort_order, id');
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pages[(string)$row['page_key']] = $row;
        }

        $titles = [];
        $published = [];
        $statement = $this->pdo->query('SELECT page_id, lang, title, is_published FROM page_translations');
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pageId = (int)$row['page_id'];
            $lang = (string)$row['lang'];
            $titles[$pageId][$lang] = trim((string)($row['title'] ?? ''));
            $published[$pageId][$lang] = (int)$row['is_published'] === 1;
        }

        $idToKey = [];
        foreach ($pages as $key => $row) {
            $idToKey[(int)$row['id']] = $key;
        }

        $filled = [];
        $statement = $this->pdo->query('SELECT page_id, lang, field_key, field_value FROM page_content');
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pageKey = $idToKey[(int)$row['page_id']] ?? null;
            if ($pageKey === null || !isset($schema[$pageKey]['fields'][(string)$row['field_key']])) {
                continue;
            }
            if (trim((string)($row['field_value'] ?? '')) !== '') {
                $lang = (string)$row['lang'];
                $filled[$pageKey][$lang] = ($filled[$pageKey][$lang] ?? 0) + 1;
            }
        }

        $rows = [];
        $sorted = $schema;
        uasort($sorted, static fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);

        foreach ($sorted as $pageKey => $page) {
            $total = count($page['fields']);

            $db = $pages[$pageKey] ?? null;
            $pageId = $db !== null ? (int)$db['id'] : 0;

            $langs = [];
            foreach ($this->languages as $lang) {
                $count = $db !== null ? (int)($filled[$pageKey][$lang] ?? 0) : 0;
                $langs[$lang] = ['filled' => $count, 'total' => $total, 'complete' => $db !== null && $count >= $total];
            }

            $status = null;
            if ($db !== null) {
                $status = true;
                foreach ($this->languages as $lang) {
                    if (($published[$pageId][$lang] ?? false) !== true) {
                        $status = false;
                    }
                }
            }

            $name = $db !== null ? (string)($titles[$pageId]['nl'] ?? '') : '';
            $type = $db !== null ? (string)$db['page_type'] : (string)$page['type'];
            $rows[] = [
                'key' => (string)$pageKey,
                'name' => $name !== '' ? $name : (string)$page['label'],
                'type' => $type,
                'typeLabel' => self::TYPE_LABELS[$type] ?? $type,
                'locked' => (bool)$page['locked'],
                'inDatabase' => $db !== null,
                'editable' => $db !== null,
                'published' => $status,
                'langs' => $langs,
            ];
        }

        // Pagina's in de database waar geen paginatype bij hoort: tonen, niet bewerkbaar.
        foreach ($pages as $pageKey => $db) {
            if (isset($schema[$pageKey])) {
                continue;
            }
            $pageId = (int)$db['id'];
            $name = (string)($titles[$pageId]['nl'] ?? '');
            $rows[] = [
                'key' => (string)$pageKey,
                'name' => $name !== '' ? $name : (string)$pageKey,
                'type' => (string)$db['page_type'],
                'typeLabel' => (string)$db['page_type'],
                'locked' => (int)$db['is_system'] === 1,
                'inDatabase' => true,
                'editable' => false,
                'published' => null,
                'langs' => [],
            ];
        }

        return $rows;
    }

    // ------------------------------------------------------------------ formulier

    /**
     * Wat het formulier nodig heeft voor een pagina in een taal. Null als de pagina of taal onbekend is
     * of de pagina nog niet in de database staat.
     *
     * Een veld zonder waarde in de database toont de tekst uit lang/*.php: dat is ook wat de site dan toont.
     *
     * @return array{key: string, label: string, type: string, typeLabel: string, locked: bool, lang: string, meta: array{title: string, seo_title: string, seo_description: string}, sections: list<array{key: string, label: string, fields: list<array{key: string, type: string, label: string, value: string}>}>, manage: array{url: string, label: string}|null}|null
     */
    public function editor(string $pageKey, string $lang): ?array
    {
        if (!$this->isPage($pageKey) || !$this->isLanguage($lang)) {
            return null;
        }
        $schema = Content::schema()[$pageKey];
        $page = $this->pageRow($pageKey);
        if ($page === null) {
            return null;
        }
        $pageId = (int)$page['id'];
        $messages = self::messages($lang);
        $stored = $this->storedFields($pageId, $lang);
        $storedTypes = $this->storedTypes($pageId, $lang);

        $sections = [];
        foreach ($schema['sections'] as $sectionKey => $section) {
            $section = (array)$section;
            $fields = [];
            foreach ((array)($section['fields'] ?? []) as $fieldKey => $definition) {
                $definition = (array)$definition;
                $value = $stored[(string)$fieldKey] ?? '';
                if (trim($value) === '') {
                    $default = self::dig($messages, (string)$fieldKey);
                    $value = is_string($default) ? $default : '';
                }
                // Een rich-textveld dat nog als gewone tekst is opgeslagen (of uit lang/*.php komt) gaat als alinea's de editor in.
                if ((string)($definition[0] ?? 'text') === 'longtext' && Rich::isRichField((string)$fieldKey) && ($storedTypes[(string)$fieldKey] ?? '') !== 'richtext') {
                    $value = self::plainToHtml($value);
                }
                $fields[] = [
                    'key' => (string)$fieldKey,
                    'type' => (string)($definition[0] ?? 'text'),
                    'label' => (string)($definition[1] ?? $fieldKey),
                    'value' => $value,
                ];
            }
            $sections[] = ['key' => (string)$sectionKey, 'label' => (string)($section['label'] ?? $sectionKey), 'fields' => $fields];
        }

        $statement = $this->pdo->prepare('SELECT title, seo_title, seo_description FROM page_translations WHERE page_id = ? AND lang = ?');
        $statement->execute([$pageId, $lang]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $row = is_array($row) ? $row : [];
        $defaultTitle = self::dig($messages, 'nav.' . $pageKey);
        $defaultDescription = self::dig($messages, 'meta.' . $pageKey);
        $title = trim((string)($row['title'] ?? ''));
        $description = trim((string)($row['seo_description'] ?? ''));

        $type = (string)$page['page_type'];
        return [
            'key' => $pageKey,
            'label' => (string)$schema['label'],
            'type' => $type,
            'typeLabel' => self::TYPE_LABELS[$type] ?? $type,
            'locked' => (bool)$schema['locked'],
            'lang' => $lang,
            'meta' => [
                'title' => $title !== '' ? $title : (is_string($defaultTitle) ? $defaultTitle : (string)$schema['label']),
                'seo_title' => trim((string)($row['seo_title'] ?? '')),
                'seo_description' => $description !== '' ? $description : (is_string($defaultDescription) ? $defaultDescription : ''),
            ],
            'sections' => $sections,
            'manage' => $schema['items'] !== [] ? ['url' => '/beheer/diensten/', 'label' => 'Diensten beheren'] : null,
        ];
    }

    // ------------------------------------------------------------------ validatie

    /**
     * Controleert en normaliseert het formulier van een pagina in een taal.
     *
     * 'values' bevat de schone waarden voor save(). 'errors' heeft platte sleutels: title, seo_title, seo_description,
     * field:{veldsleutel}. 'old' bevat dezelfde sleutels met de
     * ingevoerde (schoongemaakte) tekst, om het formulier opnieuw te tonen.
     *
     * @param array<string, mixed> $post
     * @return array{values: array{title: string, seo_title: string, seo_description: string, fields: array<string, string>}, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(string $pageKey, string $lang, array $post): array
    {
        $values = ['title' => '', 'seo_title' => '', 'seo_description' => '', 'fields' => []];
        $errors = [];
        $old = [];

        if (!$this->isPage($pageKey) || !$this->isLanguage($lang)) {
            $errors['form'] = 'Onbekende pagina of taal.';
            return ['values' => $values, 'errors' => $errors, 'old' => $old];
        }
        $schema = Content::schema()[$pageKey];

        // Paginagegevens
        $title = self::normalize($post['title'] ?? null, false);
        $old['title'] = $title ?? '';
        if ($title === null) {
            $errors['title'] = 'Vul een geldige tekst in.';
        } elseif ($title === '') {
            $errors['title'] = 'De paginatitel mag niet leeg zijn.';
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $errors['title'] = 'De paginatitel mag hooguit ' . self::TITLE_MAX . ' tekens bevatten.';
        } else {
            $values['title'] = $title;
        }

        $seoTitle = self::normalize($post['seo_title'] ?? '', false);
        $old['seo_title'] = $seoTitle ?? '';
        if ($seoTitle === null) {
            $errors['seo_title'] = 'Vul een geldige tekst in.';
        } elseif (mb_strlen($seoTitle) > self::SEO_TITLE_MAX) {
            $errors['seo_title'] = 'De SEO-titel mag hooguit ' . self::SEO_TITLE_MAX . ' tekens bevatten.';
        } else {
            $values['seo_title'] = $seoTitle;
        }

        $description = self::normalize($post['seo_description'] ?? '', false);
        $old['seo_description'] = $description ?? '';
        if ($description === null) {
            $errors['seo_description'] = 'Vul een geldige tekst in.';
        } elseif (mb_strlen($description) > self::SEO_DESCRIPTION_MAX) {
            $errors['seo_description'] = 'De beschrijving mag hooguit ' . self::SEO_DESCRIPTION_MAX . ' tekens bevatten.';
        } else {
            $values['seo_description'] = $description;
        }

        // Velden uit het schema. Alles wat niet in het schema staat wordt genegeerd.
        $posted = is_array($post['f'] ?? null) ? $post['f'] : [];
        foreach ($schema['fields'] as $fieldKey => $definition) {
            $multiline = $definition['type'] === 'longtext';
            $max = $multiline ? self::LONGTEXT_MAX : self::TEXT_MAX;
            if ($multiline && Rich::isRichField((string)$fieldKey)) {
                // Opgemaakte tekst: server-side opgeschoond (alleen toegestane elementen en veilige links).
                $raw = $posted[$fieldKey] ?? null;
                $old['field:' . $fieldKey] = is_string($raw) ? trim($raw) : '';
                $prepared = Rich::prepare($raw, $max);
                if ($prepared['error'] !== null) {
                    $errors['field:' . $fieldKey] = $prepared['error'];
                } elseif ($prepared['html'] === '') {
                    $errors['field:' . $fieldKey] = 'Dit veld mag niet leeg zijn.';
                } else {
                    $values['fields'][(string)$fieldKey] = $prepared['html'];
                }
                continue;
            }
            $value = self::normalize($posted[$fieldKey] ?? null, $multiline);
            $old['field:' . $fieldKey] = $value ?? '';
            if ($value === null) {
                $errors['field:' . $fieldKey] = 'Vul een geldige tekst in.';
            } elseif ($value === '') {
                $errors['field:' . $fieldKey] = 'Dit veld mag niet leeg zijn.';
            } elseif (mb_strlen($value) > $max) {
                $errors['field:' . $fieldKey] = 'Dit veld mag hooguit ' . $max . ' tekens bevatten.';
            } else {
                $values['fields'][(string)$fieldKey] = $value;
            }
        }

        return ['values' => $values, 'errors' => $errors, 'old' => $old];
    }

    // ------------------------------------------------------------------ opslaan

    /**
     * Slaat gevalideerde waarden op (resultaat van validate() zonder fouten). Alles of niets.
     *
     * @param array{title: string, seo_title: string, seo_description: string, fields: array<string, string>} $values
     * @return int aantal rijen dat is gewijzigd of aangemaakt (paginagegevens en velden)
     */
    public function save(string $pageKey, string $lang, array $values): int
    {
        if (!$this->isPage($pageKey) || !$this->isLanguage($lang)) {
            throw new RuntimeException('Onbekende pagina of taal.');
        }
        $page = $this->pageRow($pageKey);
        if ($page === null) {
            throw new RuntimeException('De pagina staat nog niet in de database. Draai eerst: php scripts/seed-content.php');
        }
        $schema = Content::schema()[$pageKey];
        $pageId = (int)$page['id'];
        $now = gmdate('Y-m-d H:i:s');
        $changed = 0;

        $this->pdo->beginTransaction();
        try {
            // Paginagegevens
            $seoTitle = $values['seo_title'] === '' ? null : $values['seo_title'];
            $description = $values['seo_description'] === '' ? null : $values['seo_description'];
            $statement = $this->pdo->prepare('SELECT title, seo_title, seo_description FROM page_translations WHERE page_id = ? AND lang = ?');
            $statement->execute([$pageId, $lang]);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                $routes = (array)require base_path('config/routes.php');
                $slug = $routes[$pageKey][$lang] ?? null;
                $insert = $this->pdo->prepare(
                    'INSERT INTO page_translations (page_id, lang, title, seo_title, seo_description, slug) VALUES (?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([$pageId, $lang, $values['title'], $seoTitle, $description, $slug === null ? null : (string)$slug]);
                $changed++;
            } elseif (
                (string)($existing['title'] ?? '') !== $values['title']
                || $existing['seo_title'] !== $seoTitle
                || $existing['seo_description'] !== $description
            ) {
                $update = $this->pdo->prepare('UPDATE page_translations SET title = ?, seo_title = ?, seo_description = ? WHERE page_id = ? AND lang = ?');
                $update->execute([$values['title'], $seoTitle, $description, $pageId, $lang]);
                $changed++;
            }

            // Velden: alleen schrijven wat echt anders is, zodat onaangeroerde velden hun oorsprong ('seed') houden.
            $stored = $this->storedFields($pageId, $lang);
            $storedTypes = $this->storedTypes($pageId, $lang);
            $rows = $this->fieldRowExists($pageId, $lang);
            foreach ($values['fields'] as $fieldKey => $value) {
                if (!isset($schema['fields'][$fieldKey])) {
                    continue;
                }
                $type = $schema['fields'][$fieldKey]['type'];
                if ($type === 'longtext' && Rich::isRichField((string)$fieldKey)) {
                    $type = 'richtext';
                }
                if (isset($rows[$fieldKey])) {
                    if (($stored[$fieldKey] ?? '') === $value && ($storedTypes[$fieldKey] ?? '') === $type) {
                        continue;
                    }
                    // Een tekst die als gewone tekst is opgeslagen en in de editor niet is gewijzigd blijft gewone tekst.
                    if ($type === 'richtext' && ($storedTypes[$fieldKey] ?? '') !== 'richtext' && $value === self::plainToHtml($stored[$fieldKey] ?? '')) {
                        continue;
                    }
                    $update = $this->pdo->prepare(
                        "UPDATE page_content SET field_value = ?, field_type = ?, origin = 'edited', updated_at = ? "
                        . 'WHERE page_id = ? AND lang = ? AND field_key = ?'
                    );
                    $update->execute([$value, $type, $now, $pageId, $lang, $fieldKey]);
                } else {
                    $insert = $this->pdo->prepare(
                        'INSERT INTO page_content (page_id, lang, field_key, field_type, field_value, origin, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $insert->execute([$pageId, $lang, $fieldKey, $type, $value, 'edited', $now]);
                }
                $changed++;
            }

            if ($changed > 0) {
                $touch = $this->pdo->prepare('UPDATE pages SET updated_at = ? WHERE id = ?');
                $touch->execute([$now, $pageId]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        Content::reset();
        return $changed;
    }

    // ------------------------------------------------------------------ hulpfuncties

    /**
     * Maakt van ingevoerde tekst een schone waarde. Null als het geen tekst is of geen geldige UTF-8.
     * Een regel: regeleinden en stuurtekens worden een spatie. Meerdere regels: alinea's blijven, maximaal een lege regel.
     */
    public static function normalize(mixed $raw, bool $multiline): ?string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        if ($multiline) {
            $value = str_replace(["\r\n", "\r"], "\n", $raw);
            $value = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/', '', $value);
            $value = (string)preg_replace('/[ \t]+\n/', "\n", $value);
            $value = (string)preg_replace('/\n{3,}/', "\n\n", $value);
            return trim($value);
        }
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
    }

    /** @return array{id: int|string, page_type: string, is_system: int|string}|null */
    private function pageRow(string $pageKey): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, page_type, is_system FROM pages WHERE page_key = ?');
        $statement->execute([$pageKey]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string, string> veldsleutel => waarde (alleen velden uit het schema van deze pagina) */
    private function storedFields(int $pageId, string $lang): array
    {
        $statement = $this->pdo->prepare('SELECT field_key, field_value FROM page_content WHERE page_id = ? AND lang = ?');
        $statement->execute([$pageId, $lang]);
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string)$row['field_key']] = (string)($row['field_value'] ?? '');
        }
        return $out;
    }

    /** @return array<string, string> veldsleutel => opgeslagen veldtype */
    private function storedTypes(int $pageId, string $lang): array
    {
        $statement = $this->pdo->prepare('SELECT field_key, field_type FROM page_content WHERE page_id = ? AND lang = ?');
        $statement->execute([$pageId, $lang]);
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string)$row['field_key']] = (string)$row['field_type'];
        }
        return $out;
    }

    /** Gewone tekst (alinea's gescheiden door een lege regel) als HTML voor de editor: geescaped, een alinea per blok. */
    public static function plainToHtml(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        $html = '';
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $html .= '<p>' . str_replace("\n", '<br>', htmlspecialchars(trim($paragraph), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        }
        return $html;
    }

    /** @return array<string, true> */
    private function fieldRowExists(int $pageId, string $lang): array
    {
        $statement = $this->pdo->prepare('SELECT field_key FROM page_content WHERE page_id = ? AND lang = ?');
        $statement->execute([$pageId, $lang]);
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string)$row['field_key']] = true;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function messages(string $lang): array
    {
        if (preg_match('/^[a-z]{2}$/', $lang) !== 1) {
            return [];
        }
        if (!isset(self::$messages[$lang])) {
            $file = base_path('lang/' . $lang . '.php');
            self::$messages[$lang] = is_file($file) ? (array)require $file : [];
        }
        return self::$messages[$lang];
    }

    /** @param array<string, mixed> $messages */
    private static function dig(array $messages, string $key): mixed
    {
        $value = $messages;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
