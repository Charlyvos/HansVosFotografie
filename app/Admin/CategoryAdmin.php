<?php
declare(strict_types=1);

namespace App\Admin;

use App\Models\Services;
use DomainException;
use PDO;
use Throwable;

/**
 * Beheer van de mediacategorieen (de tabs en het menu van het portfolio).
 *
 * Opslag: de bestaande tabellen categories (volgorde, zichtbaar) en category_translations (titel en slug per taal) en
 * photo_category (koppeling foto-categorie). Geen migratie.
 *
 * - Toevoegen: een nieuwe zichtbare categorie achteraan, met een Nederlandse en een Engelse naam. De slug (het adres van het
 *   tabblad, #slug) wordt per taal afgeleid van de naam en is uniek per taal.
 * - Aanpassen: alleen de namen. De slug blijft gelijk, zodat bestaande links (/portfolio/#slug) en oude URL's blijven werken.
 * - Verwijderen: alleen als er geen enkele foto aan gekoppeld is (ook geen gearchiveerde). Foto's en koppelingen gaan nooit verloren.
 * - Verborgen categorieen (categories.is_visible = 0, nu alleen websitebeelden van de import) zijn vergrendeld: ze blijven verborgen,
 *   worden niet gewijzigd en niet verwijderd, want de import herkent ze op hun slug.
 * - Foto's koppelen aan zichtbare categorieen kan per foto (setPhotoCategories). Koppelingen met verborgen categorieen blijven daarbij onaangeroerd.
 * - Alle SQL is vaste tekst met prepared statements, standaard-SQL (SQLite en MySQL). Schrijven is alles of niets (transactie).
 */
final class CategoryAdmin
{
    public const TITLE_MAX = 120;

    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    /**
     * Alle categorieen op volgorde, met namen, slugs en aantallen foto's.
     *
     * @return list<array{id: int, visible: bool, locked: bool, deletable: bool, titles: array<string, string>, slugs: array<string, string>, photos: int, active: int}>
     */
    public function overview(): array
    {
        $rows = $this->pdo->query('SELECT id, is_visible FROM categories ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC);

        $titles = [];
        $slugs = [];
        foreach ($this->pdo->query('SELECT category_id, lang, title, slug FROM category_translations')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $titles[(int)$row['category_id']][(string)$row['lang']] = (string)$row['title'];
            $slugs[(int)$row['category_id']][(string)$row['lang']] = (string)$row['slug'];
        }

        $counts = [];
        $statement = $this->pdo->query(
            'SELECT pc.category_id, COUNT(*) AS total, SUM(CASE WHEN p.archived_at IS NULL THEN 1 ELSE 0 END) AS active '
            . 'FROM photo_category pc JOIN photos p ON p.id = pc.photo_id GROUP BY pc.category_id'
        );
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int)$row['category_id']] = ['total' => (int)$row['total'], 'active' => (int)$row['active']];
        }
        // Ook koppelingen naar foto's die (onverwacht) niet meer bestaan tellen mee voor de beveiliging bij verwijderen.
        $links = [];
        foreach ($this->pdo->query('SELECT category_id, COUNT(*) AS total FROM photo_category GROUP BY category_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $links[(int)$row['category_id']] = (int)$row['total'];
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $visible = (int)$row['is_visible'] === 1;
            $total = max($counts[$id]['total'] ?? 0, $links[$id] ?? 0);
            $out[] = [
                'id' => $id,
                'visible' => $visible,
                'locked' => !$visible,
                'deletable' => $visible && $total === 0,
                'titles' => $titles[$id] ?? [],
                'slugs' => $slugs[$id] ?? [],
                'photos' => $total,
                'active' => $counts[$id]['active'] ?? 0,
            ];
        }
        return $out;
    }

    /** @return array{id: int, visible: bool, locked: bool, deletable: bool, titles: array<string, string>, slugs: array<string, string>, photos: int, active: int}|null */
    public function find(int $id): ?array
    {
        foreach ($this->overview() as $category) {
            if ($category['id'] === $id) {
                return $category;
            }
        }
        return null;
    }

    public function isCategory(int $id): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE id = ?');
        $statement->execute([$id]);
        return (int)$statement->fetchColumn() > 0;
    }

    /**
     * Controleert de namen. Beide talen zijn verplicht; een naam is hooguit 120 tekens en komt niet al bij een andere
     * categorie in dezelfde taal voor.
     *
     * @param array<string, mixed> $post
     * @return array{values: array<string, string>, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(array $post, ?int $id = null): array
    {
        $posted = is_array($post['title'] ?? null) ? $post['title'] : [];
        $values = [];
        $errors = [];
        $old = [];
        $existing = [];
        foreach ($this->overview() as $category) {
            if ($category['id'] === $id) {
                continue;
            }
            foreach ($category['titles'] as $lang => $title) {
                $existing[$lang][mb_strtolower($title, 'UTF-8')] = true;
            }
        }

        foreach ($this->languages as $lang) {
            $name = 'title:' . $lang;
            $raw = $posted[$lang] ?? '';
            if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
                $old[$name] = '';
                $errors[$name] = 'Vul een geldige naam in.';
                continue;
            }
            $title = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
            $old[$name] = $title;
            if ($title === '') {
                $errors[$name] = 'De naam mag niet leeg zijn.';
            } elseif (mb_strlen($title) > self::TITLE_MAX) {
                $errors[$name] = 'De naam mag hooguit ' . self::TITLE_MAX . ' tekens bevatten.';
            } elseif (isset($existing[$lang][mb_strtolower($title, 'UTF-8')])) {
                $errors[$name] = 'Er is al een categorie met deze naam.';
            } else {
                $values[$lang] = $title;
            }
        }
        return ['values' => $values, 'errors' => $errors, 'old' => $old];
    }

    /**
     * Voegt een categorie toe (zichtbaar, achteraan).
     *
     * @param array<string, string> $titles taal => naam, voor elke taal
     * @return int id van de nieuwe categorie
     */
    public function create(array $titles): int
    {
        $this->pdo->beginTransaction();
        try {
            $max = $this->pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM categories')->fetchColumn();
            $this->pdo->prepare('INSERT INTO categories (sort_order, is_visible) VALUES (?, 1)')->execute([(int)$max + 1]);
            $id = (int)$this->pdo->lastInsertId();
            $insert = $this->pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)');
            foreach ($this->languages as $lang) {
                $title = (string)($titles[$lang] ?? '');
                $insert->execute([$id, $lang, $title, $this->uniqueSlug($lang, $title, $id)]);
            }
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
     * Past de namen aan. De slugs blijven gelijk. Ontbreekt er een vertaling (een taal zonder rij), dan wordt die aangemaakt.
     *
     * @param array<string, string> $titles taal => naam
     * @return int aantal gewijzigde of toegevoegde namen
     * @throws DomainException als de categorie niet bestaat of vergrendeld is
     */
    public function update(int $id, array $titles): int
    {
        $category = $this->find($id);
        if ($category === null) {
            throw new DomainException('Deze categorie bestaat niet.');
        }
        if ($category['locked']) {
            throw new DomainException('Deze verborgen categorie wordt door de import gebruikt en kan niet worden gewijzigd.');
        }

        $changed = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($this->languages as $lang) {
                $title = (string)($titles[$lang] ?? '');
                if ($title === '') {
                    continue;
                }
                if (!array_key_exists($lang, $category['titles'])) {
                    $this->pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)')
                        ->execute([$id, $lang, $title, $this->uniqueSlug($lang, $title, $id)]);
                    $changed++;
                } elseif ($category['titles'][$lang] !== $title) {
                    $this->pdo->prepare('UPDATE category_translations SET title = ? WHERE category_id = ? AND lang = ?')->execute([$title, $id, $lang]);
                    $changed++;
                }
            }
            if ($changed > 0) {
                $this->pdo->prepare('UPDATE categories SET updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $id]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $changed;
    }

    /**
     * Verwijdert een categorie die niet meer gebruikt wordt. Alles of niets.
     *
     * @throws DomainException als de categorie niet bestaat, vergrendeld is of nog foto's heeft
     */
    public function delete(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $category = $this->find($id);
            if ($category === null) {
                throw new DomainException('Deze categorie bestaat niet.');
            }
            if ($category['locked']) {
                throw new DomainException('Deze verborgen categorie wordt door de import gebruikt en kan niet worden verwijderd.');
            }
            if ($category['photos'] > 0) {
                throw new DomainException('Deze categorie wordt nog gebruikt: er zijn ' . $category['photos'] . ' foto\'s aan gekoppeld. Haal die foto\'s eerst uit de categorie.');
            }
            // Expliciet, ook zonder foreign keys: eerst de vertalingen, dan de categorie.
            $this->pdo->prepare('DELETE FROM category_translations WHERE category_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------ foto's koppelen

    /**
     * De zichtbare categorieen om foto's aan te koppelen, met de Nederlandse naam.
     *
     * @return list<array{id: int, title: string}>
     */
    public function assignable(): array
    {
        $out = [];

        foreach ($this->overview() as $category) {
            $title = $category['titles']['nl'] ?? (string)reset($category['titles']);

            $out[] = [
                'id' => $category['id'],
                'title' => ($title !== '' && $title !== false ? $title : 'Categorie ' . $category['id'])
                    . (!$category['visible'] ? ' (verborgen)' : ''),
            ];
        }

        return $out;
    }

    /** @return list<int> id's van alle categorieen waaraan deze foto gekoppeld is (ook verborgen) */
    public function photoCategoryIds(int $photoId): array
    {
        $statement = $this->pdo->prepare('SELECT category_id FROM photo_category WHERE photo_id = ?');
        $statement->execute([$photoId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Zet de koppelingen van een foto met de zichtbare categorieen gelijk aan de gekozen lijst. Koppelingen met verborgen
     * categorieen blijven onaangeroerd. Nieuwe koppelingen komen achteraan in de categorie. Alles of niets.
     *
     * @param list<int> $categoryIds gekozen categorieen (onbekende of verborgen id's worden genegeerd)
     * @return array{added: int, removed: int}
     */
    public function setPhotoCategories(int $photoId, array $categoryIds): array
    {
        $visible = [];
        foreach ($this->assignable() as $category) {
            $visible[$category['id']] = true;
        }
        $wanted = [];
        foreach ($categoryIds as $id) {
            if (isset($visible[$id])) {
                $wanted[$id] = true;
            }
        }
        $current = array_flip($this->photoCategoryIds($photoId));

        $added = 0;
        $removed = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($wanted as $id => $_) {
                if (!isset($current[$id])) {
                    $max = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM photo_category WHERE category_id = ?');
                    $max->execute([$id]);
                    $this->pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')
                        ->execute([$photoId, $id, (int)$max->fetchColumn() + 1]);
                    $added++;
                }
            }
            foreach (array_keys($visible) as $id) {
                if (isset($current[$id]) && !isset($wanted[$id])) {
                    $this->pdo->prepare('DELETE FROM photo_category WHERE photo_id = ? AND category_id = ?')->execute([$photoId, $id]);
                    $removed++;
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['added' => $added, 'removed' => $removed];
    }

    // ------------------------------------------------------------------ hulpfuncties

    private function uniqueSlug(string $lang, string $title, int $categoryId): string
    {
        $base = preg_match('/[\p{L}\p{N}]/u', $title) === 1 ? Services::slugify($title) : 'categorie';
        // De slug van de verborgen importcategorie is gereserveerd.
        $reserved = ['websitebeelden', 'website-images'];
        $slug = $base;
        $n = 2;
        while (in_array($slug, $reserved, true) || $this->slugTaken($lang, $slug, $categoryId)) {
            $slug = $base . '-' . $n;
            $n++;
        }
        return $slug;
    }

    private function slugTaken(string $lang, string $slug, int $categoryId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM category_translations WHERE lang = ? AND slug = ? AND category_id <> ?');
        $statement->execute([$lang, $slug, $categoryId]);
        return (int)$statement->fetchColumn() > 0;
    }
}
