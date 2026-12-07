<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Zet de bestaande inhoud (lang/nl.php, lang/en.php, config/routes.php en de diensten uit
 * config/placeholder_content.php) in de database als beginwaarden.
 *
 * - Voegt alleen toe wat er nog niet is. Een bestaande rij wordt nooit gewijzigd, ook niet als de waarde
 *   afwijkt van lang/*.php (die is dan door de beheerder aangepast).
 * - Opnieuw draaien is veilig en doet dan niets.
 * - Alles gebeurt in een transactie. Met $dryRun wordt die teruggedraaid.
 * - De taalbestanden worden rechtstreeks gelezen, niet via Lang, zodat de database zichzelf niet kan teruglezen.
 */
final class ContentSeeder
{
    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    /**
     * @return array{created: array<string, int>, existing: array<string, int>, missing: list<string>}
     */
    public function run(bool $dryRun = false): array
    {
        $schema = Content::schema();
        $routes = (array)require base_path('config/routes.php');
        $placeholder = (array)require base_path('config/placeholder_content.php');

        $messages = [];
        foreach ($this->languages as $lang) {
            $file = base_path('lang/' . $lang . '.php');
            if (!is_file($file)) {
                throw new RuntimeException("Taalbestand ontbreekt: lang/{$lang}.php");
            }
            $messages[$lang] = (array)require $file;
        }

        $created = ['pages' => 0, 'translations' => 0, 'fields' => 0, 'items' => 0, 'item_translations' => 0];
        $existing = $created;
        $missing = [];
        $pageIds = [];

        $this->pdo->beginTransaction();
        try {
            foreach ($schema as $pageKey => $page) {
                $found = $this->scalar('SELECT id FROM pages WHERE page_key = ?', [$pageKey]);
                if ($found === false) {
                    $this->execute(
                        'INSERT INTO pages (page_key, page_type, is_system, sort_order) VALUES (?, ?, ?, ?)',
                        [$pageKey, $page['type'], $page['locked'] ? 1 : 0, $page['sort']]
                    );
                    $pageId = (int)$this->pdo->lastInsertId();
                    $created['pages']++;
                } else {
                    $pageId = (int)$found;
                    $existing['pages']++;
                }
                $pageIds[$pageKey] = $pageId;

                foreach ($this->languages as $lang) {
                    $hasTranslation = $this->scalar(
                        'SELECT 1 FROM page_translations WHERE page_id = ? AND lang = ?',
                        [$pageId, $lang]
                    );
                    if ($hasTranslation === false) {
                        $title = self::dig($messages[$lang], 'nav.' . $pageKey);
                        $description = self::dig($messages[$lang], 'meta.' . $pageKey);
                        $slug = $routes[$pageKey][$lang] ?? null;
                        $this->execute(
                            'INSERT INTO page_translations (page_id, lang, title, seo_description, slug) VALUES (?, ?, ?, ?, ?)',
                            [
                                $pageId,
                                $lang,
                                is_string($title) && $title !== '' ? $title : $page['label'],
                                is_string($description) && $description !== '' ? $description : null,
                                $slug === null ? null : (string)$slug,
                            ]
                        );
                        $created['translations']++;
                    } else {
                        $existing['translations']++;
                    }

                    foreach ($page['fields'] as $fieldKey => $definition) {
                        $value = self::dig($messages[$lang], $fieldKey);
                        if (!is_string($value) || trim($value) === '') {
                            $missing[] = $lang . ':' . $fieldKey;
                            continue;
                        }
                        $hasField = $this->scalar(
                            'SELECT 1 FROM page_content WHERE page_id = ? AND lang = ? AND field_key = ?',
                            [$pageId, $lang, $fieldKey]
                        );
                        if ($hasField === false) {
                            $this->execute(
                                'INSERT INTO page_content (page_id, lang, field_key, field_type, field_value) VALUES (?, ?, ?, ?, ?)',
                                [$pageId, $lang, $fieldKey, $definition['type'], $value]
                            );
                            $created['fields']++;
                        } else {
                            $existing['fields']++;
                        }
                    }
                }
            }

            $this->seedServices($pageIds['services'] ?? null, (array)($placeholder['services'] ?? []), $messages, $created, $existing, $missing);

            if ($dryRun) {
                $this->pdo->rollBack();
            } else {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['created' => $created, 'existing' => $existing, 'missing' => $missing];
    }

    /**
     * @param array<int, mixed> $services
     * @param array<string, array<string, mixed>> $messages
     * @param array<string, int> $created
     * @param array<string, int> $existing
     * @param list<string> $missing
     */
    private function seedServices(?int $pageId, array $services, array $messages, array &$created, array &$existing, array &$missing): void
    {
        if ($pageId === null) {
            return;
        }

        foreach (array_values($services) as $position => $service) {
            $service = (array)$service;
            $key = (string)($service['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $found = $this->scalar(
                'SELECT id FROM page_items WHERE page_id = ? AND item_group = ? AND item_key = ?',
                [$pageId, 'services', $key]
            );
            if ($found === false) {
                $this->execute(
                    'INSERT INTO page_items (page_id, item_group, item_key, sort_order, is_featured) VALUES (?, ?, ?, ?, ?)',
                    [$pageId, 'services', $key, ($position + 1) * 10, !empty($service['featured']) ? 1 : 0]
                );
                $itemId = (int)$this->pdo->lastInsertId();
                $created['items']++;
            } else {
                $itemId = (int)$found;
                $existing['items']++;
            }

            foreach ($this->languages as $lang) {
                $slug = ((array)($service['slug'] ?? []))[$lang] ?? null;
                $title = ((array)($service['title'] ?? []))[$lang] ?? null;
                if (!is_string($slug) || $slug === '' || !is_string($title) || $title === '') {
                    $missing[] = $lang . ':service:' . $key;
                    continue;
                }
                $has = $this->scalar(
                    'SELECT 1 FROM page_item_translations WHERE item_id = ? AND lang = ?',
                    [$itemId, $lang]
                );
                if ($has !== false) {
                    $existing['item_translations']++;
                    continue;
                }
                $text = self::dig($messages[$lang], 'services.items.' . $key . '.text');
                $this->execute(
                    'INSERT INTO page_item_translations (item_id, lang, slug, title, body) VALUES (?, ?, ?, ?, ?)',
                    [$itemId, $lang, $slug, $title, is_string($text) ? $text : '']
                );
                $created['item_translations']++;
            }
        }
    }

    /** @param array<int, mixed> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetchColumn();
    }

    /** @param array<int, mixed> $params */
    private function execute(string $sql, array $params): void
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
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
