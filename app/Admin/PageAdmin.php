<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Content;
use App\Models\PlaceholderContent;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Centraal paginabeheer (mijlpaal 2b): overzicht, formulier, validatie en opslaan van de inhoud van de vaste pagina's.
 *
 * - Gebruikt alleen de bestaande tabellen uit migratie 001 en 003 (pages, page_translations, page_content,
 *   page_items, page_item_translations) en het schema uit config/page_types.php (via App\Core\Content).
 * - Er is geen databasewijziging nodig.
 * - Alle SQL gebruikt prepared statements met alleen vaste tekst in de query. Standaard-SQL, dus SQLite en MySQL.
 * - Opslaan is alles of niets: bij een validatiefout wordt niets geschreven. Per keer wordt een pagina in een taal
 *   opgeslagen; de andere taal en andere pagina's blijven onaangeraakt.
 * - Alleen velden uit het schema worden opgeslagen. Onbekende velden in het formulier worden genegeerd.
 * - Waarden zijn platte tekst. De publieke templates escapen alles met e(), dus HTML wordt nooit uitgevoerd.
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
        'services' => 'Diensten (zes onderdelen)',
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

        $statement = $this->pdo->query(
            'SELECT i.page_id, i.item_group, t.lang, t.slug, t.title, t.body '
            . 'FROM page_items i JOIN page_item_translations t ON t.item_id = i.id'
        );
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pageKey = $idToKey[(int)$row['page_id']] ?? null;
            if ($pageKey === null || !isset($schema[$pageKey]['items'][(string)$row['item_group']])) {
                continue;
            }
            if (trim((string)($row['slug'] ?? '')) !== '' && trim((string)($row['title'] ?? '')) !== '' && trim((string)($row['body'] ?? '')) !== '') {
                $lang = (string)$row['lang'];
                $filled[$pageKey][$lang] = ($filled[$pageKey][$lang] ?? 0) + 1;
            }
        }

        $rows = [];
        $sorted = $schema;
        uasort($sorted, static fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);

        foreach ($sorted as $pageKey => $page) {
            $total = count($page['fields']);
            foreach (array_keys($page['items']) as $group) {
                $total += $this->expectedItems((string)$group);
            }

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
     * @return array{key: string, label: string, type: string, typeLabel: string, locked: bool, lang: string, meta: array{title: string, seo_title: string, seo_description: string}, sections: list<array{key: string, label: string, fields: list<array{key: string, type: string, label: string, value: string}>}>, items: array<string, list<array{key: string, slug: string, title: string, body: string}>>}|null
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

        $items = [];
        foreach (array_keys($schema['items']) as $group) {
            $items[(string)$group] = $this->items($pageId, (string)$group, $lang, $messages);
        }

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
            'items' => $items,
        ];
    }

    // ------------------------------------------------------------------ validatie

    /**
     * Controleert en normaliseert het formulier van een pagina in een taal.
     *
     * 'values' bevat de schone waarden voor save(). 'errors' heeft platte sleutels: title, seo_title, seo_description,
     * field:{veldsleutel} en item:{groep}:{onderdeel}:{title|body}. 'old' bevat dezelfde sleutels met de
     * ingevoerde (schoongemaakte) tekst, om het formulier opnieuw te tonen.
     *
     * @param array<string, mixed> $post
     * @return array{values: array{title: string, seo_title: string, seo_description: string, fields: array<string, string>, items: array<string, array<string, array{title: string, body: string}>>}, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(string $pageKey, string $lang, array $post): array
    {
        $values = ['title' => '', 'seo_title' => '', 'seo_description' => '', 'fields' => [], 'items' => []];
        $errors = [];
        $old = [];

        if (!$this->isPage($pageKey) || !$this->isLanguage($lang)) {
            $errors['form'] = 'Onbekende pagina of taal.';
            return ['values' => $values, 'errors' => $errors, 'old' => $old];
        }
        $schema = Content::schema()[$pageKey];
        $page = $this->pageRow($pageKey);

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

        // Herhaalde onderdelen (de zes diensten). Alleen onderdelen die al in de database staan.
        $postedItems = is_array($post['i'] ?? null) ? $post['i'] : [];
        foreach (array_keys($schema['items']) as $group) {
            $group = (string)$group;
            $groupPost = is_array($postedItems[$group] ?? null) ? $postedItems[$group] : [];
            $itemKeys = $page !== null ? $this->itemKeys((int)$page['id'], $group) : [];
            foreach ($itemKeys as $itemKey) {
                $itemPost = is_array($groupPost[$itemKey] ?? null) ? $groupPost[$itemKey] : [];

                $itemTitle = self::normalize(array_key_exists('title', $itemPost) ? $itemPost['title'] : '', false);
                $titleKey = 'item:' . $group . ':' . $itemKey . ':title';
                $old[$titleKey] = $itemTitle ?? '';
                if ($itemTitle === null) {
                    $errors[$titleKey] = 'Vul een geldige tekst in.';
                } elseif ($itemTitle === '') {
                    $errors[$titleKey] = 'De titel mag niet leeg zijn.';
                } elseif (mb_strlen($itemTitle) > self::TEXT_MAX) {
                    $errors[$titleKey] = 'De titel mag hooguit ' . self::TEXT_MAX . ' tekens bevatten.';
                }

                $itemBody = self::normalize(array_key_exists('body', $itemPost) ? $itemPost['body'] : '', true);
                $bodyKey = 'item:' . $group . ':' . $itemKey . ':body';
                $old[$bodyKey] = $itemBody ?? '';
                if ($itemBody === null) {
                    $errors[$bodyKey] = 'Vul een geldige tekst in.';
                } elseif ($itemBody === '') {
                    $errors[$bodyKey] = 'De tekst mag niet leeg zijn.';
                } elseif (mb_strlen($itemBody) > self::LONGTEXT_MAX) {
                    $errors[$bodyKey] = 'De tekst mag hooguit ' . self::LONGTEXT_MAX . ' tekens bevatten.';
                }

                if (!isset($errors[$titleKey]) && !isset($errors[$bodyKey])) {
                    $values['items'][$group][$itemKey] = ['title' => (string)$itemTitle, 'body' => (string)$itemBody];
                }
            }
        }

        return ['values' => $values, 'errors' => $errors, 'old' => $old];
    }

    // ------------------------------------------------------------------ opslaan

    /**
     * Slaat gevalideerde waarden op (resultaat van validate() zonder fouten). Alles of niets.
     *
     * @param array{title: string, seo_title: string, seo_description: string, fields: array<string, string>, items: array<string, array<string, array{title: string, body: string}>>} $values
     * @return int aantal rijen dat is gewijzigd of aangemaakt (paginagegevens, velden en onderdelen)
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
        $messages = self::messages($lang);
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
            $rows = $this->fieldRowExists($pageId, $lang);
            foreach ($values['fields'] as $fieldKey => $value) {
                if (!isset($schema['fields'][$fieldKey])) {
                    continue;
                }
                $type = $schema['fields'][$fieldKey]['type'];
                if (isset($rows[$fieldKey])) {
                    if (($stored[$fieldKey] ?? '') === $value) {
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

            // Onderdelen
            foreach ($values['items'] as $group => $items) {
                if (!isset($schema['items'][$group])) {
                    continue;
                }
                $defaults = $this->itemDefaults($group, $lang, $messages);
                foreach ($items as $itemKey => $item) {
                    $find = $this->pdo->prepare('SELECT id FROM page_items WHERE page_id = ? AND item_group = ? AND item_key = ?');
                    $find->execute([$pageId, $group, $itemKey]);
                    $itemId = $find->fetchColumn();
                    if ($itemId === false) {
                        continue;
                    }
                    $itemId = (int)$itemId;

                    $current = $this->pdo->prepare('SELECT slug, title, body FROM page_item_translations WHERE item_id = ? AND lang = ?');
                    $current->execute([$itemId, $lang]);
                    $row = $current->fetch(PDO::FETCH_ASSOC);

                    if (!is_array($row)) {
                        $slug = $defaults[$itemKey]['slug'] ?? '';
                        if ($slug === '') {
                            throw new RuntimeException('Het anker van een onderdeel ontbreekt en kan niet worden aangevuld.');
                        }
                        $insert = $this->pdo->prepare(
                            'INSERT INTO page_item_translations (item_id, lang, slug, title, body, origin) VALUES (?, ?, ?, ?, ?, ?)'
                        );
                        $insert->execute([$itemId, $lang, $slug, $item['title'], $item['body'], 'edited']);
                    } else {
                        $slug = trim((string)($row['slug'] ?? ''));
                        $slugMissing = $slug === '';
                        if (!$slugMissing && (string)($row['title'] ?? '') === $item['title'] && (string)($row['body'] ?? '') === $item['body']) {
                            continue;
                        }
                        if ($slugMissing) {
                            $slug = $defaults[$itemKey]['slug'] ?? '';
                            if ($slug === '') {
                                throw new RuntimeException('Het anker van een onderdeel ontbreekt en kan niet worden aangevuld.');
                            }
                        }
                        $update = $this->pdo->prepare(
                            "UPDATE page_item_translations SET slug = ?, title = ?, body = ?, origin = 'edited' WHERE item_id = ? AND lang = ?"
                        );
                        $update->execute([$slug, $item['title'], $item['body'], $itemId, $lang]);
                    }
                    $touch = $this->pdo->prepare('UPDATE page_items SET updated_at = ? WHERE id = ?');
                    $touch->execute([$now, $itemId]);
                    $changed++;
                }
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

    /** @return list<string> */
    private function itemKeys(int $pageId, string $group): array
    {
        $statement = $this->pdo->prepare('SELECT item_key FROM page_items WHERE page_id = ? AND item_group = ? ORDER BY sort_order, id');
        $statement->execute([$pageId, $group]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param array<string, mixed> $messages
     * @return list<array{key: string, slug: string, title: string, body: string}>
     */
    private function items(int $pageId, string $group, string $lang, array $messages): array
    {
        $statement = $this->pdo->prepare(
            'SELECT i.item_key, t.slug, t.title, t.body FROM page_items i '
            . 'LEFT JOIN page_item_translations t ON t.item_id = i.id AND t.lang = ? '
            . 'WHERE i.page_id = ? AND i.item_group = ? ORDER BY i.sort_order, i.id'
        );
        $statement->execute([$lang, $pageId, $group]);
        $defaults = $this->itemDefaults($group, $lang, $messages);

        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)$row['item_key'];
            $slug = trim((string)($row['slug'] ?? ''));
            $title = trim((string)($row['title'] ?? ''));
            $body = trim((string)($row['body'] ?? ''));
            $out[] = [
                'key' => $key,
                'slug' => $slug !== '' ? $slug : ($defaults[$key]['slug'] ?? ''),
                'title' => $title !== '' ? $title : ($defaults[$key]['title'] ?? ''),
                'body' => $body !== '' ? $body : ($defaults[$key]['body'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Standaardwaarden van de onderdelen (de diensten uit config/placeholder_content.php en lang/*.php).
     *
     * @param array<string, mixed> $messages
     * @return array<string, array{slug: string, title: string, body: string}>
     */
    private function itemDefaults(string $group, string $lang, array $messages): array
    {
        if ($group !== 'services') {
            return [];
        }
        $out = [];
        foreach (PlaceholderContent::configServices($lang) as $service) {
            $text = self::dig($messages, 'services.items.' . $service['key'] . '.text');
            $out[$service['key']] = [
                'slug' => $service['slug'],
                'title' => $service['title'],
                'body' => is_string($text) ? $text : '',
            ];
        }
        return $out;
    }

    private function expectedItems(string $group): int
    {
        return $group === 'services' ? count(PlaceholderContent::configServices('nl')) : 0;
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
