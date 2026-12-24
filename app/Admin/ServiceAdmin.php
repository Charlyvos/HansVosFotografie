<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Content;
use App\Core\Slots;
use App\Models\Services;
use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Beheer van de diensten (mijlpaal 2c): overzicht, toevoegen, bewerken, publiceren, uitlichten, archiveren en sorteren.
 *
 * - Een dienst is een rij in page_items (pagina 'services', groep 'services') met een vertaling per taal in
 *   page_item_translations. De publieke site leest alles via App\Models\Services.
 * - Publiceren (is_visible) kan alleen als alle talen een titel en een tekst hebben. Een concept mag onvolledig zijn,
 *   maar de Nederlandse titel is altijd verplicht.
 * - Archiveren (archived_at) verbergt een dienst en verwijdert niets. Er is geen permanente verwijdering.
 * - Ankers: per taal afgeleid van de titel in die taal bij het aanmaken (of zodra een titel voor het eerst wordt
 *   ingevuld). Daarna verandert een anker nooit vanzelf. Alleen met de uitdrukkelijke keuze 'anker aanpassen' wordt
 *   een nieuw anker afgeleid van de huidige titel; het oude anker blijft dan bewaard als alias (page_item_slug_aliases).
 * - Ankers zijn uniek per taal, ook ten opzichte van de aliassen van andere diensten (dubbele krijgen -2, -3, ...).
 * - Alle SQL gebruikt prepared statements met alleen vaste tekst. Standaard-SQL, dus SQLite en MySQL.
 * - Opslaan is alles of niets (transactie). Bij een validatiefout wordt niets geschreven.
 * - Afbeelding: een dienst heeft een foto uit de bestaande mediabibliotheek in page_items.media_id (kolom uit migratie 003,
 *   geen databasewijziging). Die koppeling hoort bij de dienst en is dus voor alle talen gelijk en los van de teksten.
 *   Er wordt nooit iets in photos of in de mediamap gewijzigd; wissen leegt alleen media_id.
 */
final class ServiceAdmin
{
    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    // ------------------------------------------------------------------ lezen

    /**
     * Alle diensten op volgorde, ook concepten en gearchiveerde.
     *
     * @return list<array{id: int, key: string, position: int, title: string, published: bool, archived: bool, featured: bool, status: string, langs: array<string, array{slug: string, title: string, complete: bool}>}>
     */
    public function overview(): array
    {
        $rows = $this->load();
        $list = [];
        $position = 0;
        foreach ($rows as $row) {
            $position++;
            $langs = [];
            foreach ($this->languages as $lang) {
                $t = $row['langs'][$lang];
                $langs[$lang] = [
                    'slug' => $t['slug'],
                    'title' => $t['title'],
                    'complete' => $t['title'] !== '' && $t['body'] !== '',
                ];
            }
            $nl = $row['langs']['nl']['title'] ?? '';
            $list[] = [
                'id' => $row['id'],
                'key' => $row['key'],
                'position' => $position,
                'title' => $nl !== '' ? $nl : $row['key'],
                'published' => $row['published'],
                'archived' => $row['archived'],
                'featured' => $row['featured'],
                'status' => $row['archived'] ? 'archived' : ($row['published'] ? 'published' : 'draft'),
                'langs' => $langs,
            ];
        }
        return $list;
    }

    /**
     * Een dienst met alle talen en aliassen, of null als de dienst niet bestaat.
     *
     * @return array{id: int, key: string, published: bool, archived: bool, featured: bool, langs: array<string, array{slug: string, title: string, body: string}>, aliases: array<string, list<string>>}|null
     */
    public function find(int $id): ?array
    {
        $service = null;
        foreach ($this->load() as $candidate) {
            if ($candidate['id'] === $id) {
                $service = $candidate;
            }
        }
        if ($service === null) {
            return null;
        }

        $aliases = [];
        foreach ($this->languages as $lang) {
            $aliases[$lang] = [];
        }
        $statement = $this->pdo->prepare('SELECT lang, slug FROM page_item_slug_aliases WHERE item_id = ? ORDER BY id');
        $statement->execute([$id]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($aliases[(string)$row['lang']])) {
                $aliases[(string)$row['lang']][] = (string)$row['slug'];
            }
        }
        $service['aliases'] = $aliases;
        return $service;
    }

    /**
     * De afbeelding van een dienst, voor de editor. state: none (geen koppeling), active, archived (gearchiveerd: de
     * website toont de standaardafbeelding) of missing (foto bestaat niet meer: idem).
     *
     * @return array{state: string, mediaId: int|null, name: string, thumb: string|null, default: string|null}
     */
    public function image(int $id): array
    {
        $item = ['state' => 'none', 'mediaId' => null, 'name' => '', 'thumb' => null, 'default' => null];
        $statement = $this->pdo->prepare(
            'SELECT i.item_key, i.media_id, p.id AS photo_id, p.file_key, p.original_filename, p.variants, p.archived_at '
            . 'FROM page_items i LEFT JOIN photos p ON p.id = i.media_id WHERE i.id = ?'
        );
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $item;
        }

        $default = Slots::find('service-' . (string)$row['item_key']);
        $item['default'] = $default !== null ? $default['src'] : null;
        if ($row['media_id'] === null) {
            return $item;
        }

        $item['mediaId'] = (int)$row['media_id'];
        if ($row['photo_id'] === null) {
            $item['state'] = 'missing';
            return $item;
        }
        $original = is_string($row['original_filename'] ?? null) ? trim($row['original_filename']) : '';
        $item['name'] = MediaAdmin::displayName(MediaAdmin::dutchTitles($this->pdo, [(int)$row['media_id']])[(int)$row['media_id']] ?? '', $original, (string)$row['file_key']);
        $thumb = MediaAdmin::variant($row['variants'] ?? null, 480);
        $item['thumb'] = $thumb !== null ? $thumb['src'] : null;
        $item['state'] = $row['archived_at'] === null ? 'active' : 'archived';
        return $item;
    }

    /**
     * De actieve foto's uit de mediabibliotheek voor de kiezer (zoeken, categoriefilter en paginering van MediaAdmin).
     *
     * @param array<string, mixed> $get
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, filters: array{q: string, category: int}, categories: list<array<string, mixed>>}
     */
    public function picker(array $get): array
    {
        return (new MediaAdmin($this->pdo, $this->languages))->listing(['status' => 'actief'] + $get, MediaAdmin::overviewPerPage());
    }

    /** Is dit een dienst (van de dienstenpagina)? */
    public function isService(int $id): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM page_items i JOIN pages p ON p.id = i.page_id WHERE i.id = ? AND p.page_key = ? AND i.item_group = ?'
        );
        $statement->execute([$id, Services::PAGE, Services::GROUP]);
        return (int)$statement->fetchColumn() > 0;
    }

    /** Staat de dienstenpagina in de database? Zonder die pagina kunnen er geen diensten worden toegevoegd. */
    public function ready(): bool
    {
        return $this->pageId() !== null;
    }

    // ------------------------------------------------------------------ validatie

    /**
     * Controleert en normaliseert het formulier.
     *
     * 'errors' en 'old' hebben platte sleutels: title:{taal}, body:{taal}, published, featured en regen:{taal}.
     *
     * @param array<string, mixed> $post
     * @return array{values: array{titles: array<string, string>, bodies: array<string, string>, published: bool, featured: bool, regen: array<string, bool>}, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(array $post): array
    {
        $titles = [];
        $bodies = [];
        $regen = [];
        $errors = [];
        $old = [];

        $postedTitles = is_array($post['title'] ?? null) ? $post['title'] : [];
        $postedBodies = is_array($post['body'] ?? null) ? $post['body'] : [];
        $postedRegen = is_array($post['regen'] ?? null) ? $post['regen'] : [];
        $published = self::checked($post['published'] ?? null);
        $featured = self::checked($post['featured'] ?? null);

        foreach ($this->languages as $lang) {
            $title = PageAdmin::normalize(array_key_exists($lang, $postedTitles) ? $postedTitles[$lang] : '', false);
            $body = PageAdmin::normalize(array_key_exists($lang, $postedBodies) ? $postedBodies[$lang] : '', true);
            $old['title:' . $lang] = $title ?? '';
            $old['body:' . $lang] = $body ?? '';
            $regen[$lang] = self::checked($postedRegen[$lang] ?? null);
            $old['regen:' . $lang] = $regen[$lang] ? '1' : '';

            if ($title === null) {
                $errors['title:' . $lang] = 'Vul een geldige tekst in.';
            } elseif (mb_strlen($title) > PageAdmin::TEXT_MAX) {
                $errors['title:' . $lang] = 'De titel mag hooguit ' . PageAdmin::TEXT_MAX . ' tekens bevatten.';
            }
            if ($body === null) {
                $errors['body:' . $lang] = 'Vul een geldige tekst in.';
            } elseif (mb_strlen($body) > PageAdmin::LONGTEXT_MAX) {
                $errors['body:' . $lang] = 'De tekst mag hooguit ' . PageAdmin::LONGTEXT_MAX . ' tekens bevatten.';
            }

            $titles[$lang] = $title ?? '';
            $bodies[$lang] = $body ?? '';
        }

        if (($titles['nl'] ?? '') === '' && !isset($errors['title:nl'])) {
            $errors['title:nl'] = 'De Nederlandse titel is verplicht.';
        }
        foreach ($this->languages as $lang) {
            if ($titles[$lang] === '' && $bodies[$lang] !== '' && !isset($errors['title:' . $lang])) {
                $errors['title:' . $lang] = 'Vul een titel in: er staat al een tekst.';
            }
            if ($published) {
                if ($titles[$lang] === '' && !isset($errors['title:' . $lang])) {
                    $errors['title:' . $lang] = 'Vul de titel in om de dienst te kunnen publiceren.';
                }
                if ($bodies[$lang] === '' && !isset($errors['body:' . $lang])) {
                    $errors['body:' . $lang] = 'Vul de tekst in om de dienst te kunnen publiceren.';
                }
            }
        }
        $old['published'] = $published ? '1' : '';
        $old['featured'] = $featured ? '1' : '';
        if ($published && array_filter($errors, static fn(string $key): bool => $key !== 'published', ARRAY_FILTER_USE_KEY) !== []) {
            $errors['published'] = 'Publiceren kan pas als de titel en de tekst in alle talen zijn ingevuld.';
        }

        return [
            'values' => ['titles' => $titles, 'bodies' => $bodies, 'published' => $published, 'featured' => $featured, 'regen' => $regen],
            'errors' => $errors,
            'old' => $old,
        ];
    }

    // ------------------------------------------------------------------ schrijven

    /**
     * Voegt een dienst toe, achteraan. Ankers worden per taal afgeleid van de titel in die taal.
     *
     * @param array{titles: array<string, string>, bodies: array<string, string>, published: bool, featured: bool, regen: array<string, bool>} $values
     * @return int het id van de nieuwe dienst
     */
    public function create(array $values): int
    {
        $pageId = $this->pageId();
        if ($pageId === null) {
            throw new RuntimeException('De pagina Diensten staat nog niet in de database. Draai eerst: php scripts/seed-content.php');
        }
        $now = gmdate('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $key = $this->uniqueKey($pageId, Services::slugify($values['titles']['nl']));

            $statement = $this->pdo->prepare('SELECT MAX(sort_order) FROM page_items WHERE page_id = ? AND item_group = ?');
            $statement->execute([$pageId, Services::GROUP]);
            $sort = (int)$statement->fetchColumn() + 10;

            $insert = $this->pdo->prepare(
                'INSERT INTO page_items (page_id, item_group, item_key, sort_order, is_visible, is_featured, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$pageId, Services::GROUP, $key, $sort, $values['published'] ? 1 : 0, $values['featured'] ? 1 : 0, $now, $now]);
            $id = (int)$this->pdo->lastInsertId();

            foreach ($this->languages as $lang) {
                $title = $values['titles'][$lang];
                if ($title === '') {
                    continue;
                }
                $translation = $this->pdo->prepare(
                    'INSERT INTO page_item_translations (item_id, lang, slug, title, body, origin) VALUES (?, ?, ?, ?, ?, ?)'
                );
                $translation->execute([$id, $lang, $this->uniqueSlug($lang, Services::slugify($title), $id), $title, $values['bodies'][$lang], 'edited']);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        Content::reset();
        return $id;
    }

    /**
     * Slaat een bestaande dienst op. Ankers blijven gelijk, behalve voor talen met de keuze 'anker aanpassen'
     * (dan wordt het oude anker een alias) en voor talen waar nog geen anker was.
     *
     * @param array{titles: array<string, string>, bodies: array<string, string>, published: bool, featured: bool, regen: array<string, bool>} $values
     * @return int aantal gewijzigde of nieuwe rijen
     */
    public function update(int $id, array $values): int
    {
        if (!$this->isService($id)) {
            throw new RuntimeException('Onbekende dienst.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $changed = 0;

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT is_visible, is_featured FROM page_items WHERE id = ?');
            $statement->execute([$id]);
            $flags = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($flags)) {
                throw new RuntimeException('Onbekende dienst.');
            }
            $visible = $values['published'] ? 1 : 0;
            $featured = $values['featured'] ? 1 : 0;
            if ((int)$flags['is_visible'] !== $visible || (int)$flags['is_featured'] !== $featured) {
                $update = $this->pdo->prepare('UPDATE page_items SET is_visible = ?, is_featured = ?, updated_at = ? WHERE id = ?');
                $update->execute([$visible, $featured, $now, $id]);
                $changed++;
            }

            foreach ($this->languages as $lang) {
                $title = $values['titles'][$lang];
                $body = $values['bodies'][$lang];

                $statement = $this->pdo->prepare('SELECT slug, title, body FROM page_item_translations WHERE item_id = ? AND lang = ?');
                $statement->execute([$id, $lang]);
                $row = $statement->fetch(PDO::FETCH_ASSOC);

                if (!is_array($row)) {
                    if ($title === '') {
                        continue;
                    }
                    $insert = $this->pdo->prepare(
                        'INSERT INTO page_item_translations (item_id, lang, slug, title, body, origin) VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $insert->execute([$id, $lang, $this->uniqueSlug($lang, Services::slugify($title), $id), $title, $body, 'edited']);
                    $changed++;
                    continue;
                }

                $slug = trim((string)($row['slug'] ?? ''));
                $newSlug = $slug;
                if ($title !== '') {
                    if ($slug === '') {
                        $newSlug = $this->uniqueSlug($lang, Services::slugify($title), $id);
                    } elseif ($values['regen'][$lang] ?? false) {
                        $newSlug = $this->uniqueSlug($lang, Services::slugify($title), $id);
                    }
                }

                if ($newSlug === $slug && (string)($row['title'] ?? '') === $title && (string)($row['body'] ?? '') === $body) {
                    continue;
                }

                if ($newSlug !== $slug) {
                    if ($slug !== '') {
                        $this->addAlias($id, $lang, $slug);
                    }
                    $this->removeAlias($id, $lang, $newSlug);
                }
                $update = $this->pdo->prepare(
                    "UPDATE page_item_translations SET slug = ?, title = ?, body = ?, origin = 'edited' WHERE item_id = ? AND lang = ?"
                );
                $update->execute([$newSlug, $title, $body, $id, $lang]);
                $changed++;
            }

            if ($changed > 0) {
                $touch = $this->pdo->prepare('UPDATE page_items SET updated_at = ? WHERE id = ?');
                $touch->execute([$now, $id]);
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

    /**
     * Koppelt een foto uit de mediabibliotheek aan een dienst (voor alle talen). Een foto mag alleen gekozen worden als hij
     * bestaat, niet gearchiveerd is en bruikbare formaten heeft (dezelfde controle als bij de pagina-afbeeldingen).
     *
     * @return bool false als dezelfde foto al gekoppeld was
     * @throws DomainException bij een onbekende dienst of een foto die niet gekozen mag worden
     */
    public function setImage(int $id, int $mediaId): bool
    {
        if (!$this->isService($id)) {
            throw new DomainException('Onbekende dienst.');
        }
        $reason = (new PageImageAdmin($this->pdo, $this->languages))->reasonNotSelectable($mediaId);
        if ($reason !== null) {
            throw new DomainException($reason);
        }

        $statement = $this->pdo->prepare('SELECT media_id FROM page_items WHERE id = ?');
        $statement->execute([$id]);
        $current = $statement->fetchColumn();
        if ($current !== false && $current !== null && (int)$current === $mediaId) {
            return false;
        }

        $update = $this->pdo->prepare('UPDATE page_items SET media_id = ?, updated_at = ? WHERE id = ?');
        $update->execute([$mediaId, gmdate('Y-m-d H:i:s'), $id]);
        Content::reset();
        return true;
    }

    /**
     * Wist de koppeling: de dienst valt terug op de standaardafbeelding of placeholder. De foto zelf blijft ongemoeid.
     *
     * @return bool false als er geen koppeling was
     * @throws DomainException bij een onbekende dienst
     */
    public function clearImage(int $id): bool
    {
        if (!$this->isService($id)) {
            throw new DomainException('Onbekende dienst.');
        }
        $update = $this->pdo->prepare('UPDATE page_items SET media_id = NULL, updated_at = ? WHERE id = ? AND media_id IS NOT NULL');
        $update->execute([gmdate('Y-m-d H:i:s'), $id]);
        Content::reset();
        return $update->rowCount() > 0;
    }

    /** Archiveert een dienst: niet meer publiek, niets verwijderd. @return bool false als hij al gearchiveerd was */
    public function archive(int $id): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $statement = $this->pdo->prepare('UPDATE page_items SET archived_at = ?, updated_at = ? WHERE id = ? AND archived_at IS NULL');
        $statement->execute([$now, $now, $id]);
        Content::reset();
        return $statement->rowCount() > 0;
    }

    /** Haalt een dienst uit het archief. Hij krijgt zijn vorige status terug. @return bool false als hij niet gearchiveerd was */
    public function restore(int $id): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $statement = $this->pdo->prepare('UPDATE page_items SET archived_at = NULL, updated_at = ? WHERE id = ? AND archived_at IS NOT NULL');
        $statement->execute([$now, $id]);
        Content::reset();
        return $statement->rowCount() > 0;
    }

    /**
     * Verplaatst een dienst een plek omhoog of omlaag in de volgorde. De volgorde van alle diensten wordt opnieuw
     * genummerd (10, 20, 30, ...); de diensten zelf en hun id's veranderen niet.
     *
     * @param 'up'|'down' $direction
     * @return bool false als de dienst al bovenaan of onderaan staat
     */
    public function move(int $id, string $direction): bool
    {
        $pageId = $this->pageId();
        if ($pageId === null || !in_array($direction, ['up', 'down'], true)) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT id, sort_order FROM page_items WHERE page_id = ? AND item_group = ? ORDER BY sort_order, id');
            $statement->execute([$pageId, Services::GROUP]);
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

        Content::reset();
        return true;
    }

    // ------------------------------------------------------------------ hulpfuncties

    /** Een vinkje uit een formulier: alleen de waarden 1, on en true tellen. */
    public static function checked(mixed $value): bool
    {
        return is_string($value) && in_array($value, ['1', 'on', 'true'], true);
    }

    private function pageId(): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM pages WHERE page_key = ?');
        $statement->execute([Services::PAGE]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * Laadt alle diensten met hun vertalingen (zonder aliassen), op volgorde.
     *
     * @return list<array{id: int, key: string, published: bool, archived: bool, featured: bool, langs: array<string, array{slug: string, title: string, body: string}>}>
     */
    private function load(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT i.id, i.item_key, i.is_visible, i.is_featured, i.archived_at, t.lang, t.slug, t.title, t.body '
            . 'FROM page_items i JOIN pages p ON p.id = i.page_id '
            . 'LEFT JOIN page_item_translations t ON t.item_id = i.id '
            . 'WHERE p.page_key = ? AND i.item_group = ? '
            . 'ORDER BY i.sort_order, i.id'
        );
        $statement->execute([Services::PAGE, Services::GROUP]);

        $empty = [];
        foreach ($this->languages as $lang) {
            $empty[$lang] = ['slug' => '', 'title' => '', 'body' => ''];
        }

        $services = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $itemId = (int)$row['id'];
            if (!isset($services[$itemId])) {
                $services[$itemId] = [
                    'id' => $itemId,
                    'key' => (string)$row['item_key'],
                    'published' => (int)$row['is_visible'] === 1,
                    'archived' => $row['archived_at'] !== null && $row['archived_at'] !== '',
                    'featured' => (int)$row['is_featured'] === 1,
                    'langs' => $empty,
                ];
            }
            $lang = (string)($row['lang'] ?? '');
            if ($lang !== '' && isset($services[$itemId]['langs'][$lang])) {
                $services[$itemId]['langs'][$lang] = [
                    'slug' => trim((string)($row['slug'] ?? '')),
                    'title' => trim((string)($row['title'] ?? '')),
                    'body' => trim((string)($row['body'] ?? '')),
                ];
            }
        }
        return array_values($services);
    }

    /** Een vrije dienstsleutel (identiteit van de dienst), afgeleid van de basis. */
    private function uniqueKey(int $pageId, string $base): string
    {
        $base = substr($base, 0, 50);
        $candidate = $base;
        for ($n = 2; $n < 1000; $n++) {
            $statement = $this->pdo->prepare('SELECT COUNT(*) FROM page_items WHERE page_id = ? AND item_group = ? AND item_key = ?');
            $statement->execute([$pageId, Services::GROUP, $candidate]);
            if ((int)$statement->fetchColumn() === 0) {
                return $candidate;
            }
            $candidate = $base . '-' . $n;
        }
        throw new RuntimeException('Er kan geen unieke sleutel voor de dienst worden gemaakt.');
    }

    /**
     * Een anker dat in deze taal nog niet bij een andere dienst hoort, als anker of als alias.
     * Het eigen huidige anker en de eigen aliassen van deze dienst tellen niet als bezet.
     */
    private function uniqueSlug(string $lang, string $base, int $itemId): string
    {
        $candidate = $base;
        for ($n = 2; $n < 1000; $n++) {
            if (!$this->slugTaken($lang, $candidate, $itemId)) {
                return $candidate;
            }
            $candidate = $base . '-' . $n;
        }
        throw new RuntimeException('Er kan geen uniek anker worden gemaakt.');
    }

    private function slugTaken(string $lang, string $slug, int $itemId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM page_item_translations WHERE lang = ? AND slug = ? AND item_id <> ?');
        $statement->execute([$lang, $slug, $itemId]);
        if ((int)$statement->fetchColumn() > 0) {
            return true;
        }
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM page_item_slug_aliases WHERE lang = ? AND slug = ? AND item_id <> ?');
        $statement->execute([$lang, $slug, $itemId]);
        return (int)$statement->fetchColumn() > 0;
    }

    private function addAlias(int $itemId, string $lang, string $slug): void
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM page_item_slug_aliases WHERE item_id = ? AND lang = ? AND slug = ?');
        $statement->execute([$itemId, $lang, $slug]);
        if ((int)$statement->fetchColumn() > 0) {
            return;
        }
        $insert = $this->pdo->prepare('INSERT INTO page_item_slug_aliases (item_id, lang, slug) VALUES (?, ?, ?)');
        $insert->execute([$itemId, $lang, $slug]);
    }

    /** Een alias die weer het actuele anker wordt, hoeft geen alias meer te zijn. */
    private function removeAlias(int $itemId, string $lang, string $slug): void
    {
        $delete = $this->pdo->prepare('DELETE FROM page_item_slug_aliases WHERE item_id = ? AND lang = ? AND slug = ?');
        $delete->execute([$itemId, $lang, $slug]);
    }
}
