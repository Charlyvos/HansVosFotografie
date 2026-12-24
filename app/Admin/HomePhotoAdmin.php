<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\HomePhotos;
use App\Core\Settings;
use DomainException;
use PDO;
use Throwable;

/**
 * Beheer van de vier handmatig gekozen portfoliofoto's op de homepage (zie App\Core\HomePhotos).
 *
 * - Opslag: de bestaande tabel settings ('home.photo.1' tot en met 'home.photo.4' = photos.id). Geen migratie, geen nieuwe tabel.
 * - Een foto mag alleen gekozen worden als hij bestaat, niet gearchiveerd is en bruikbare formaten heeft (dezelfde controle als bij
 *   de dienstenfoto's en paginafoto's), en nog niet op een andere positie staat. Dat wordt hier server-side gecontroleerd.
 * - Er wordt nooit iets in photos of in de mediamap gewijzigd. Wissen verwijdert alleen de rij in settings.
 * - Alle SQL is vaste tekst met prepared statements, standaard-SQL (SQLite en MySQL).
 */
final class HomePhotoAdmin
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * De vier posities met hun toestand. state: none (leeg), active, archived (gearchiveerd: de website slaat de positie over),
     * missing (foto bestaat niet meer: idem) of unusable (geen bruikbare formaten: idem).
     *
     * @return list<array{position: int, state: string, mediaId: int|null, name: string, thumb: string|null}>
     */
    public function positions(): array
    {
        $ids = HomePhotos::ids($this->pdo);
        $rows = [];
        if ($ids !== []) {
            $unique = array_values(array_unique($ids));
            $statement = $this->pdo->prepare(
                'SELECT id, file_key, original_filename, variants, archived_at FROM photos WHERE id IN (' . implode(', ', array_fill(0, count($unique), '?')) . ')'
            );
            $statement->execute($unique);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[(int)$row['id']] = $row;
            }
        }

        $out = [];
        for ($position = 1; $position <= HomePhotos::COUNT; $position++) {
            $item = ['position' => $position, 'state' => 'none', 'mediaId' => null, 'name' => '', 'thumb' => null];
            $id = $ids[$position] ?? null;
            if ($id !== null) {
                $item['mediaId'] = $id;
                $row = $rows[$id] ?? null;
                if ($row === null) {
                    $item['state'] = 'missing';
                } else {
                    $original = is_string($row['original_filename'] ?? null) ? trim($row['original_filename']) : '';
                    $item['name'] = MediaAdmin::displayName(MediaAdmin::dutchTitles($this->pdo, [(int)$id])[(int)$id] ?? '', $original, (string)$row['file_key']);
                    $thumb = MediaAdmin::variant($row['variants'] ?? null, 480);
                    $item['thumb'] = $thumb !== null ? $thumb['src'] : null;
                    $item['state'] = $row['archived_at'] !== null ? 'archived' : ($thumb === null ? 'unusable' : 'active');
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /** @return array{position: int, state: string, mediaId: int|null, name: string, thumb: string|null}|null */
    public function position(int $position): ?array
    {
        foreach ($this->positions() as $item) {
            if ($item['position'] === $position) {
                return $item;
            }
        }
        return null;
    }

    /** Op welke positie staat deze foto? Null als hij niet op de homepage is gekozen. */
    public function positionOf(int $mediaId): ?int
    {
        foreach (HomePhotos::ids($this->pdo) as $position => $id) {
            if ($id === $mediaId) {
                return $position;
            }
        }
        return null;
    }

    /**
     * Kiest een foto voor een positie (nieuw of ter vervanging). Alles of niets.
     *
     * @return bool false als deze foto al op deze positie stond
     * @throws DomainException bij een ongeldige positie, een foto die niet gekozen mag worden of een foto die al op een andere positie staat
     */
    public function set(int $position, int $mediaId): bool
    {
        if (!HomePhotos::isPosition($position)) {
            throw new DomainException('Deze positie bestaat niet.');
        }
        $reason = (new PageImageAdmin($this->pdo))->reasonNotSelectable($mediaId);
        if ($reason !== null) {
            throw new DomainException($reason);
        }
        $other = $this->positionOf($mediaId);
        if ($other !== null && $other !== $position) {
            throw new DomainException('Deze foto staat al op positie ' . $other . ' van de homepage. Kies een andere foto, of wis eerst positie ' . $other . '.');
        }

        $this->pdo->beginTransaction();
        try {
            $changed = Settings::put($this->pdo, HomePhotos::key($position), (string)$mediaId);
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
     * Wist de koppeling van een positie. De foto zelf blijft ongemoeid.
     *
     * @return bool false als de positie al leeg was
     * @throws DomainException bij een ongeldige positie
     */
    public function clear(int $position): bool
    {
        if (!HomePhotos::isPosition($position)) {
            throw new DomainException('Deze positie bestaat niet.');
        }
        return Settings::forget($this->pdo, HomePhotos::key($position));
    }

    /**
     * De actieve foto's voor de kiezer, met per foto de positie waarop hij al staat (of null).
     *
     * @param array<string, mixed> $get
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, filters: array{q: string, category: int}, categories: array<int, array<string, mixed>>, taken: array<int, int>}
     */
    public function picker(array $get, array $languages = ['nl', 'en']): array
    {
        $list = (new MediaAdmin($this->pdo, $languages))->listing(['status' => 'actief'] + $get, MediaAdmin::overviewPerPage());
        $list['taken'] = array_flip(HomePhotos::ids($this->pdo));
        return $list;
    }
}
