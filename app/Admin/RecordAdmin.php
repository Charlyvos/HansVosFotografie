<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\RecordSeeder;
use App\Models\Records;
use DomainException;
use PDO;
use Throwable;

/**
 * Beheer van boeken, publicaties, prijzen en exposities (pagina Over Hans). Een herbruikbare structuur voor alle vier de soorten.
 *
 * - Opslag: page_items (pagina 'about', groep books, publications, awards of exhibitions; kolom item_year uit migratie 006) en
 *   page_item_translations (titel en toelichting per taal). Zie App\Models\Records voor het lezen op de website.
 * - Velden, afgestemd op de bestaande inhoud: jaar (optioneel), titel (Nederlands verplicht, Engels optioneel) en
 *   plaats, uitgever of toelichting (optioneel, per taal). Een leeg Engels veld betekent: de website toont de Nederlandse tekst.
 * - Platte tekst, geen HTML: de website escapet alles.
 * - Volgorde: de volgorde van het CMS (omhoog en omlaag binnen de soort). Verwijderen verwijdert alleen dit item.
 * - Alle SQL is vaste tekst met prepared statements, standaard-SQL (SQLite en MySQL). Schrijven is alles of niets (transactie).
 */
final class RecordAdmin
{
    public const YEAR_MAX = 20;
    public const TITLE_MAX = 255;
    public const DETAIL_MAX = 255;

    /** Groep => [naam voor de beheerder, naam in het adres]. */
    public const GROUPS = [
        'books' => ['Boeken', 'boeken', 'Boek'],
        'publications' => ['Publicaties', 'publicaties', 'Publicatie'],
        'awards' => ['Prijzen', 'prijzen', 'Prijs'],
        'exhibitions' => ['Exposities', 'exposities', 'Expositie'],
    ];

    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    public static function groupForSlug(string $slug): ?string
    {
        foreach (self::GROUPS as $group => $info) {
            if ($info[1] === $slug) {
                return $group;
            }
        }
        return null;
    }

    /** Kan er beheerd worden? Migratie 006 is uitgevoerd en de pagina Over Hans staat in de database. */
    public function ready(): bool
    {
        try {
            $this->pdo->query('SELECT item_year FROM page_items LIMIT 1')->closeCursor();
        } catch (Throwable) {
            return false;
        }
        return $this->pageId() !== null;
    }

    /**
     * Zorgt dat het CMS de lijsten beheert: neemt eenmalig de bestaande inhoud uit config/placeholder_content.php over
     * (zie App\Core\RecordSeeder) en zet de bron op het CMS. Doet niets als dat al gebeurd is.
     */
    public function ensureSource(): void
    {
        if ($this->ready()) {
            RecordSeeder::run($this->pdo);
        }
    }

    /**
     * Alle items per soort, op volgorde van het CMS.
     *
     * @return array<string, list<array{id: int, group: string, position: int, year: string, titles: array<string, string>, details: array<string, string>}>>
     */
    public function overview(): array
    {
        $out = array_fill_keys(array_keys(self::GROUPS), []);
        $pageId = $this->pageId();
        if ($pageId === null) {
            return $out;
        }
        $statement = $this->pdo->prepare(
            'SELECT id, item_group, item_year FROM page_items WHERE page_id = ? AND item_group IN (?, ?, ?, ?) ORDER BY sort_order, id'
        );
        $statement->execute(array_merge([$pageId], array_keys(self::GROUPS)));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $texts = [];
        $translations = $this->pdo->prepare(
            'SELECT t.item_id, t.lang, t.title, t.body FROM page_item_translations t JOIN page_items i ON i.id = t.item_id WHERE i.page_id = ?'
        );
        $translations->execute([$pageId]);
        foreach ($translations->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $texts[(int)$row['item_id']][(string)$row['lang']] = ['title' => trim((string)($row['title'] ?? '')), 'body' => trim((string)($row['body'] ?? ''))];
        }

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $group = (string)$row['item_group'];
            $titles = [];
            $details = [];
            foreach ($this->languages as $lang) {
                $titles[$lang] = $texts[$id][$lang]['title'] ?? '';
                $details[$lang] = $texts[$id][$lang]['body'] ?? '';
            }
            $out[$group][] = [
                'id' => $id,
                'group' => $group,
                'position' => count($out[$group]) + 1,
                'year' => trim((string)($row['item_year'] ?? '')),
                'titles' => $titles,
                'details' => $details,
            ];
        }
        return $out;
    }

    /** @return array{id: int, group: string, position: int, year: string, titles: array<string, string>, details: array<string, string>}|null */
    public function find(int $id): ?array
    {
        foreach ($this->overview() as $items) {
            foreach ($items as $item) {
                if ($item['id'] === $id) {
                    return $item;
                }
            }
        }
        return null;
    }

    public function isRecord(int $id): bool
    {
        return $this->find($id) !== null;
    }

    /**
     * Controleert het formulier van een item.
     *
     * 'values' heeft year, titles en details (per taal). 'errors' en 'old' hebben platte sleutels: year, title:{taal}, detail:{taal}.
     *
     * @param array<string, mixed> $post
     * @return array{values: array{year: string, titles: array<string, string>, details: array<string, string>}, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(array $post): array
    {
        $values = ['year' => '', 'titles' => [], 'details' => []];
        $errors = [];
        $old = [];

        $year = self::line($post['year'] ?? '');
        $old['year'] = $year ?? '';
        if ($year === null) {
            $errors['year'] = 'Vul een geldig jaar in.';
        } elseif (mb_strlen($year) > self::YEAR_MAX) {
            $errors['year'] = 'Het jaar mag hooguit ' . self::YEAR_MAX . ' tekens bevatten.';
        } else {
            $values['year'] = $year;
        }

        $titles = is_array($post['title'] ?? null) ? $post['title'] : [];
        $details = is_array($post['detail'] ?? null) ? $post['detail'] : [];
        foreach ($this->languages as $lang) {
            $title = self::line($titles[$lang] ?? '');
            $old['title:' . $lang] = $title ?? '';
            if ($title === null) {
                $errors['title:' . $lang] = 'Vul een geldige titel in.';
            } elseif ($title === '' && $lang === 'nl') {
                $errors['title:' . $lang] = 'De Nederlandse titel mag niet leeg zijn.';
            } elseif (mb_strlen($title) > self::TITLE_MAX) {
                $errors['title:' . $lang] = 'De titel mag hooguit ' . self::TITLE_MAX . ' tekens bevatten.';
            } else {
                $values['titles'][$lang] = $title;
            }

            $detail = self::line($details[$lang] ?? '');
            $old['detail:' . $lang] = $detail ?? '';
            if ($detail === null) {
                $errors['detail:' . $lang] = 'Vul een geldige tekst in.';
            } elseif (mb_strlen($detail) > self::DETAIL_MAX) {
                $errors['detail:' . $lang] = 'Dit veld mag hooguit ' . self::DETAIL_MAX . ' tekens bevatten.';
            } else {
                $values['details'][$lang] = $detail;
            }
        }
        return ['values' => $values, 'errors' => $errors, 'old' => $old];
    }

    /**
     * Voegt een item achteraan in een soort toe.
     *
     * @param array{year: string, titles: array<string, string>, details: array<string, string>} $values
     * @return int id van het nieuwe item
     * @throws DomainException bij een onbekende soort of als de pagina Over Hans ontbreekt
     */
    public function create(string $group, array $values): int
    {
        if (!isset(self::GROUPS[$group])) {
            throw new DomainException('Onbekende soort.');
        }
        $pageId = $this->pageId();
        if ($pageId === null) {
            throw new DomainException('De pagina Over Hans staat nog niet in de database.');
        }

        $this->pdo->beginTransaction();
        try {
            $max = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM page_items WHERE page_id = ? AND item_group = ?');
            $max->execute([$pageId, $group]);
            $order = (int)$max->fetchColumn() + 10;
            $now = gmdate('Y-m-d H:i:s');
            $this->pdo->prepare(
                'INSERT INTO page_items (page_id, item_group, item_key, sort_order, is_visible, item_year, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?, ?)'
            )->execute([$pageId, $group, $this->uniqueKey($pageId, $group), $order, $values['year'] === '' ? null : $values['year'], $now, $now]);
            $id = (int)$this->pdo->lastInsertId();
            $this->writeTexts($id, $values);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $id;
    }

    /**
     * Past een item aan.
     *
     * @param array{year: string, titles: array<string, string>, details: array<string, string>} $values
     * @return bool false als er niets is gewijzigd
     * @throws DomainException als het item niet bestaat
     */
    public function update(int $id, array $values): bool
    {
        $current = $this->find($id);
        if ($current === null) {
            throw new DomainException('Dit item bestaat niet.');
        }
        $same = $current['year'] === $values['year'];
        foreach ($this->languages as $lang) {
            $same = $same
                && ($current['titles'][$lang] ?? '') === ($values['titles'][$lang] ?? '')
                && ($current['details'][$lang] ?? '') === ($values['details'][$lang] ?? '');
        }
        if ($same) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE page_items SET item_year = ?, updated_at = ? WHERE id = ?')
                ->execute([$values['year'] === '' ? null : $values['year'], gmdate('Y-m-d H:i:s'), $id]);
            $this->writeTexts($id, $values);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return true;
    }

    /**
     * Verwijdert dit ene item (met zijn vertalingen). Andere items en pagina's blijven onaangeroerd.
     *
     * @throws DomainException als het item niet bestaat
     */
    public function delete(int $id): void
    {
        if (!$this->isRecord($id)) {
            throw new DomainException('Dit item bestaat niet.');
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM page_item_translations WHERE item_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM page_items WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Verplaatst een item een plek omhoog of omlaag binnen zijn soort. @return bool false als het niet kan (al bovenaan of onderaan) */
    public function move(int $id, string $direction): bool
    {
        $item = $this->find($id);
        $pageId = $this->pageId();
        if ($item === null || $pageId === null || !in_array($direction, ['up', 'down'], true)) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT id, sort_order FROM page_items WHERE page_id = ? AND item_group = ? ORDER BY sort_order, id');
            $statement->execute([$pageId, $item['group']]);
            $order = [];
            $current = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $order[] = (int)$row['id'];
                $current[(int)$row['id']] = (int)$row['sort_order'];
            }
            $index = array_search($id, $order, true);
            $target = $index === false ? false : ($direction === 'up' ? $index - 1 : $index + 1);
            if ($index === false || $target < 0 || $target >= count($order)) {
                $this->pdo->rollBack();
                return false;
            }
            [$order[$index], $order[$target]] = [$order[$target], $order[$index]];
            $now = gmdate('Y-m-d H:i:s');
            $update = $this->pdo->prepare('UPDATE page_items SET sort_order = ?, updated_at = ? WHERE id = ?');
            foreach ($order as $position => $itemId) {
                $number = ($position + 1) * 10;
                if ($current[$itemId] !== $number) {
                    $update->execute([$number, $now, $itemId]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return true;
    }

    // ------------------------------------------------------------------ hulpfuncties

    public function pageId(): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM pages WHERE page_key = ?');
        $statement->execute([Records::PAGE]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /** Een regel tekst: stuurtekens worden een spatie. Null als het geen tekst is of geen geldige UTF-8. */
    private static function line(mixed $raw): ?string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
    }

    /**
     * Schrijft de teksten per taal. Een taal zonder titel krijgt geen rij (of de bestaande rij wordt verwijderd): de website
     * toont dan de Nederlandse tekst.
     *
     * @param array{year: string, titles: array<string, string>, details: array<string, string>} $values
     */
    private function writeTexts(int $id, array $values): void
    {
        foreach ($this->languages as $lang) {
            $title = (string)($values['titles'][$lang] ?? '');
            $detail = (string)($values['details'][$lang] ?? '');
            $exists = $this->pdo->prepare('SELECT 1 FROM page_item_translations WHERE item_id = ? AND lang = ?');
            $exists->execute([$id, $lang]);
            $has = $exists->fetchColumn() !== false;
            if ($title === '' && $detail === '') {
                if ($has) {
                    $this->pdo->prepare('DELETE FROM page_item_translations WHERE item_id = ? AND lang = ?')->execute([$id, $lang]);
                }
                continue;
            }
            if ($has) {
                $this->pdo->prepare('UPDATE page_item_translations SET title = ?, body = ? WHERE item_id = ? AND lang = ?')
                    ->execute([$title === '' ? null : $title, $detail === '' ? null : $detail, $id, $lang]);
            } else {
                $this->pdo->prepare('INSERT INTO page_item_translations (item_id, lang, slug, title, body) VALUES (?, ?, NULL, ?, ?)')
                    ->execute([$id, $lang, $title === '' ? null : $title, $detail === '' ? null : $detail]);
            }
        }
    }

    private function uniqueKey(int $pageId, string $group): string
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM page_items WHERE page_id = ? AND item_group = ? AND item_key = ?');
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $key = 'rec-' . bin2hex(random_bytes(5));
            $exists->execute([$pageId, $group, $key]);
            if ($exists->fetchColumn() === false) {
                return $key;
            }
        }
        throw new DomainException('Er kon geen unieke sleutel worden gemaakt.');
    }
}
