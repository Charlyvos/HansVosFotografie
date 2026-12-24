<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Content;
use App\Core\PageImages;
use App\Core\Slots;
use App\Models\Portfolio;
use DomainException;
use PDO;
use Throwable;

/**
 * Afbeeldingen van de vaste pagina's koppelen aan foto's uit de mediabibliotheek (per pagina, taal en afbeeldingsplek).
 *
 * - Een koppeling is een rij in page_content (field_key 'image:{slot}', field_type 'image', media_id = photos.id).
 *   Geen nieuwe tabel en geen migratie: media_id en field_type bestonden al (migratie 003).
 * - Alleen slots uit config/page_types.php ('images') zijn beheerbaar, alleen bij hun eigen pagina.
 * - Een foto mag alleen gekozen worden als hij bestaat, niet gearchiveerd is en bruikbare formaten heeft. Dat wordt hier
 *   server-side gecontroleerd, los van wat het formulier toont.
 * - Er wordt nooit iets in photos of in de mediamap gewijzigd. Een koppeling wissen verwijdert alleen de rij in page_content.
 * - Alle SQL is vaste tekst met prepared statements, standaard-SQL (SQLite en MySQL).
 */
final class PageImageAdmin
{
    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    public function isLanguage(string $lang): bool
    {
        return in_array($lang, $this->languages, true);
    }

    /** @return array<string, string> slot => label, voor deze pagina */
    public function slots(string $pageKey): array
    {
        return Content::schema()[$pageKey]['images'] ?? [];
    }

    public function isSlot(string $pageKey, string $slot): bool
    {
        return isset($this->slots($pageKey)[$slot]);
    }

    /** Id van de pagina in de database, of null als hij er nog niet in staat. */
    public function pageId(string $pageKey): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM pages WHERE page_key = ?');
        $statement->execute([$pageKey]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * De afbeeldingsposities van een pagina met hun huidige toestand, voor de editor.
     * state: none (geen koppeling), active, archived (gearchiveerd: de website toont de standaardafbeelding) of
     * missing (foto bestaat niet meer: idem).
     *
     * @return list<array{slot: string, label: string, state: string, mediaId: int|null, name: string, thumb: string|null, default: string|null}>
     */
    public function forEditor(string $pageKey, string $lang): array
    {
        $slots = $this->slots($pageKey);
        if ($slots === []) {
            return [];
        }
        $pageId = $this->pageId($pageKey);
        $linked = [];
        if ($pageId !== null) {
            $statement = $this->pdo->prepare(
                'SELECT c.field_key, c.media_id, p.id AS photo_id, p.file_key, p.original_filename, p.variants, p.archived_at '
                . 'FROM page_content c LEFT JOIN photos p ON p.id = c.media_id '
                . "WHERE c.page_id = ? AND c.lang = ? AND c.field_type = 'image'"
            );
            $statement->execute([$pageId, $lang]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $linked[(string)$row['field_key']] = $row;
            }
        }

        $out = [];
        foreach ($slots as $slot => $label) {
            $row = $linked[PageImages::PREFIX . $slot] ?? null;
            $default = Slots::find((string)$slot);
            $item = [
                'slot' => (string)$slot,
                'label' => (string)$label,
                'state' => 'none',
                'mediaId' => null,
                'name' => '',
                'thumb' => null,
                'default' => $default !== null ? $default['src'] : null,
            ];
            if ($row !== null && $row['media_id'] !== null) {
                $item['mediaId'] = (int)$row['media_id'];
                if ($row['photo_id'] === null) {
                    $item['state'] = 'missing';
                } else {
                    $original = is_string($row['original_filename'] ?? null) ? trim($row['original_filename']) : '';
                    $item['name'] = MediaAdmin::displayName(MediaAdmin::dutchTitles($this->pdo, [(int)$row['media_id']])[(int)$row['media_id']] ?? '', $original, (string)$row['file_key']);
                    $thumb = MediaAdmin::variant($row['variants'] ?? null, 480);
                    $item['thumb'] = $thumb !== null ? $thumb['src'] : null;
                    $item['state'] = $row['archived_at'] === null ? 'active' : 'archived';
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /** Toestand van een positie (zie forEditor), of null als het slot niet bij deze pagina hoort. */
    public function position(string $pageKey, string $lang, string $slot): ?array
    {
        foreach ($this->forEditor($pageKey, $lang) as $item) {
            if ($item['slot'] === $slot) {
                return $item;
            }
        }
        return null;
    }

    /** Mag deze foto nieuw gekozen worden? Bestaat, is actief en heeft bruikbare formaten. */
    public function reasonNotSelectable(int $mediaId): ?string
    {
        $statement = $this->pdo->prepare('SELECT variants, width, height, archived_at FROM photos WHERE id = ?');
        $statement->execute([$mediaId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return 'Deze foto bestaat niet.';
        }
        if ($row['archived_at'] !== null) {
            return 'Deze foto is gearchiveerd en kan niet worden gekozen.';
        }
        if (Portfolio::image((string)($row['variants'] ?? ''), null, null) === null) {
            return 'Deze foto heeft geen bruikbare afbeeldingsformaten.';
        }
        return null;
    }

    /**
     * Koppelt een foto aan een afbeeldingsplek in een taal. Alles of niets.
     *
     * @return bool false als de foto al gekoppeld was
     * @throws DomainException bij een onbekende pagina, taal of plek, of een foto die niet gekozen mag worden
     */
    public function set(string $pageKey, string $lang, string $slot, int $mediaId): bool
    {
        $pageId = $this->guard($pageKey, $lang, $slot);
        $reason = $this->reasonNotSelectable($mediaId);
        if ($reason !== null) {
            throw new DomainException($reason);
        }

        $key = PageImages::PREFIX . $slot;
        $now = gmdate('Y-m-d H:i:s');
        $changed = true;

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT media_id, field_type FROM page_content WHERE page_id = ? AND lang = ? AND field_key = ?');
            $statement->execute([$pageId, $lang, $key]);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);

            if (!is_array($existing)) {
                $insert = $this->pdo->prepare(
                    'INSERT INTO page_content (page_id, lang, field_key, field_type, field_value, media_id, origin, updated_at) '
                    . 'VALUES (?, ?, ?, ?, NULL, ?, ?, ?)'
                );
                $insert->execute([$pageId, $lang, $key, 'image', $mediaId, 'edited', $now]);
            } elseif ($existing['media_id'] !== null && (int)$existing['media_id'] === $mediaId && (string)$existing['field_type'] === 'image') {
                $changed = false;
            } else {
                $update = $this->pdo->prepare(
                    "UPDATE page_content SET field_type = 'image', field_value = NULL, media_id = ?, origin = 'edited', updated_at = ? "
                    . 'WHERE page_id = ? AND lang = ? AND field_key = ?'
                );
                $update->execute([$mediaId, $now, $pageId, $lang, $key]);
            }
            if ($changed) {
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

    /**
     * Wist de koppeling: de plek valt terug op de standaardafbeelding. De foto zelf blijft ongemoeid.
     *
     * @return bool false als er geen koppeling was
     */
    public function clear(string $pageKey, string $lang, string $slot): bool
    {
        $pageId = $this->guard($pageKey, $lang, $slot);
        $delete = $this->pdo->prepare("DELETE FROM page_content WHERE page_id = ? AND lang = ? AND field_key = ? AND field_type = 'image'");
        $delete->execute([$pageId, $lang, PageImages::PREFIX . $slot]);
        $done = $delete->rowCount() > 0;
        if ($done) {
            $touch = $this->pdo->prepare('UPDATE pages SET updated_at = ? WHERE id = ?');
            $touch->execute([gmdate('Y-m-d H:i:s'), $pageId]);
        }
        Content::reset();
        return $done;
    }

    /** @throws DomainException */
    private function guard(string $pageKey, string $lang, string $slot): int
    {
        if (!$this->isLanguage($lang) || !$this->isSlot($pageKey, $slot)) {
            throw new DomainException('Onbekende pagina, taal of afbeeldingsplek.');
        }
        $pageId = $this->pageId($pageKey);
        if ($pageId === null) {
            throw new DomainException('De pagina staat nog niet in de database. Draai eerst: php scripts/seed-content.php');
        }
        return $pageId;
    }
}
