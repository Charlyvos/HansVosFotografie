<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Records;
use PDO;
use Throwable;

/**
 * Neemt de boeken, publicaties, prijzen en exposities uit config/placeholder_content.php (sleutel 'publications') over in de
 * database, zodat ze via het CMS te beheren zijn, en zet daarna settings 'records.source' op 'cms'.
 *
 * - Veilig om vaker te draaien: is de bron al 'cms', dan gebeurt er niets. Een bestaand item wordt nooit gewijzigd.
 * - Alle gegevens (jaar, titel, toelichting) worden letterlijk overgenomen, in de volgorde van het bestand, als Nederlandse tekst
 *   (de bestaande lijsten waren niet vertaald). De Engelse velden blijven leeg: de website toont dan de Nederlandse tekst.
 * - Alles of niets (transactie). Zonder migratie 006 (kolom item_year) of zonder de pagina Over Hans in de database gebeurt er niets.
 */
final class RecordSeeder
{
    /**
     * @param array<string, mixed>|null $placeholder alleen voor tests: de inhoud in plaats van config/placeholder_content.php
     * @return array{status: string, created: int} status: seeded, already, not_ready
     */
    public static function run(PDO $pdo, ?array $placeholder = null): array
    {
        $source = Settings::read($pdo, [Records::SOURCE_KEY])[Records::SOURCE_KEY] ?? '';
        if ($source === Records::SOURCE_CMS) {
            return ['status' => 'already', 'created' => 0];
        }

        try {
            $pdo->query('SELECT item_year FROM page_items LIMIT 1')->closeCursor();
        } catch (Throwable) {
            return ['status' => 'not_ready', 'created' => 0];
        }
        $statement = $pdo->prepare('SELECT id FROM pages WHERE page_key = ?');
        $statement->execute([Records::PAGE]);
        $pageId = $statement->fetchColumn();
        if ($pageId === false) {
            return ['status' => 'not_ready', 'created' => 0];
        }
        $pageId = (int)$pageId;

        $placeholder ??= (array)require base_path('config/placeholder_content.php');
        $groups = (array)($placeholder['publications'] ?? []);
        $created = 0;

        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            foreach (Records::GROUPS as $group) {
                $position = 0;
                foreach ((array)($groups[$group] ?? []) as $item) {
                    $item = (array)$item;
                    $title = trim((string)($item['title'] ?? ''));
                    if ($title === '') {
                        continue;
                    }
                    $position++;
                    $year = trim((string)($item['year'] ?? ''));
                    $detail = trim((string)($item['detail'] ?? ''));
                    $key = 'seed-' . $group . '-' . $position;
                    $exists = $pdo->prepare('SELECT id FROM page_items WHERE page_id = ? AND item_group = ? AND item_key = ?');
                    $exists->execute([$pageId, $group, $key]);
                    if ($exists->fetchColumn() !== false) {
                        continue;
                    }
                    $pdo->prepare(
                        'INSERT INTO page_items (page_id, item_group, item_key, sort_order, is_visible, item_year) VALUES (?, ?, ?, ?, 1, ?)'
                    )->execute([$pageId, $group, $key, $position * 10, $year === '' ? null : $year]);
                    $itemId = (int)$pdo->lastInsertId();
                    $pdo->prepare('INSERT INTO page_item_translations (item_id, lang, slug, title, body) VALUES (?, ?, NULL, ?, ?)')
                        ->execute([$itemId, 'nl', $title, $detail === '' ? null : $detail]);
                    $created++;
                }
            }
            Settings::put($pdo, Records::SOURCE_KEY, Records::SOURCE_CMS);
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['status' => 'seeded', 'created' => $created];
    }
}
