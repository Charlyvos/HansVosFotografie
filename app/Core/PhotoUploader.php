<?php
declare(strict_types=1);

namespace App\Core;

use DomainException;
use GdImage;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Slaat een in de browser verwerkte foto op in de bestaande mediabibliotheek. Het origineel komt nooit op de server:
 * de browser stuurt alleen de webformaten (PhotoImporter::WIDTHS) zonder metadata.
 *
 * - Elk formaat wordt echt gedecodeerd. Een schone WebP wordt ongewijzigd bewaard; JPEG en PNG (browsers zonder
 *   WebP-export, zoals Safari) en WebP met extra metadata worden met GD opnieuw als WebP geschreven.
 * - Opslag via MediaStorage (nooit overschrijven) en daarna de rijen in photos, photo_translations en photo_category,
 *   alles of niets per foto.
 * - Een foto met dezelfde SHA-256 als een bestaande foto wordt niet nog eens toegevoegd en niet gewijzigd.
 */
final class PhotoUploader
{
    public const MAX_VARIANT_BYTES = 8388608;       // 8 MB per webformaat
    public const MAX_ORIGINAL_BYTES = 83886080;     // 80 MB (alleen in de browser gelezen)
    private const MAX_PIXELS = 16000000;

    private MediaStorage $storage;

    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, string $mediaDir, private array $languages = ['nl', 'en'])
    {
        $this->storage = new MediaStorage($mediaDir);
    }

    /**
     * @param array<string, mixed> $meta category, name, width, height, bytes, sha256, year
     * @param array<int, string> $files breedte => pad van het ontvangen bestand
     * @return array{status: 'added'|'duplicate', id: int, name: string}
     * @throws DomainException bij ongeldige invoer (de melding mag getoond worden)
     */
    public function store(array $meta, array $files): array
    {
        $missing = PhotoImporter::missingRequirements();
        if ($missing !== []) {
            throw new DomainException('De server kan geen afbeeldingen verwerken: ' . implode(' ', $missing));
        }

        $number = static function (string $key, int $max) use ($meta): int {
            $value = $meta[$key] ?? '';
            if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/', $value) !== 1 || (int)$value > $max) {
                throw new DomainException('Ongeldige gegevens bij de foto (' . $key . ').');
            }
            return (int)$value;
        };

        $categoryId = $number('category', PHP_INT_MAX);
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE id = ?');
        $check->execute([$categoryId]);
        if ((int)$check->fetchColumn() === 0) {
            throw new DomainException('De gekozen categorie bestaat niet (meer).');
        }

        $name = $meta['name'] ?? '';
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            throw new DomainException('Ongeldige bestandsnaam.');
        }
        $name = str_replace('\\', '/', (string)preg_replace('/[\x00-\x1F\x7F]+/', '', $name));
        $name = mb_substr(trim((string)substr($name, (int)strrpos('/' . $name, '/'))), 0, 255);
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new DomainException('Alleen JPEG, PNG en WebP worden ondersteund.');
        }

        $originalWidth = $number('width', 40000);
        $originalHeight = $number('height', 40000);
        $bytes = $number('bytes', self::MAX_ORIGINAL_BYTES);
        $sha = $meta['sha256'] ?? '';
        $sha = is_string($sha) && preg_match('/^[0-9a-f]{64}$/', $sha) === 1 ? $sha : null;
        $year = $meta['year'] ?? '';
        $year = is_string($year) && preg_match('/^(18|19|20)[0-9]{2}$/', $year) === 1 && (int)$year <= (int)gmdate('Y') + 1 ? (int)$year : null;

        $variants = $this->inspect($files);
        $largest = $variants[array_key_last($variants)];
        // Zonder SHA-256 van de browser (geen veilige verbinding) geldt de inhoud van het grootste formaat.
        $hash = $sha ?? (string)hash_file('sha256', $largest['path']);

        if ($sha !== null) {
            $select = $this->pdo->prepare('SELECT id, original_filename, file_key FROM photos WHERE sha256 = ? ORDER BY id LIMIT 1');
            $select->execute([$sha]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return ['status' => 'duplicate', 'id' => (int)$row['id'], 'name' => (string)($row['original_filename'] ?? $row['file_key'])];
            }
        }

        $this->storage->prepare();
        $base = pathinfo($name, PATHINFO_FILENAME);
        $fileKey = $this->freeKey(PhotoImporter::slug($base) . '-' . substr($hash, 0, 12), array_keys($variants));
        $created = [];
        $temp = null;
        try {
            $stored = [];
            foreach ($variants as $width => $variant) {
                $file = $fileKey . '-' . $width . '.webp';
                $temp = $this->storage->newTempPath();
                $this->write($variant, $temp);
                $this->storage->store($temp, $file);
                $temp = null;
                $created[] = $file;
                $stored[] = ['w' => $width, 'f' => $file];
            }

            $this->pdo->beginTransaction();
            $this->pdo->prepare(
                'INSERT INTO photos (file_key, width, height, variants, photo_year, sha256, original_filename, original_width, original_height, original_bytes) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$fileKey, $largest['w'], $largest['h'], json_encode($stored), $year, $sha, $name, $originalWidth, $originalHeight, $bytes]);
            $photoId = (int)$this->pdo->lastInsertId();

            $title = PhotoImporter::titleFromFilename($base);
            if ($title !== '') {
                $insert = $this->pdo->prepare('INSERT INTO photo_translations (photo_id, lang, title, alt_text) VALUES (?, ?, ?, ?)');
                foreach ($this->languages as $lang) {
                    $insert->execute([$photoId, $lang, $title, $title]);
                }
            }
            $max = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM photo_category WHERE category_id = ?');
            $max->execute([$categoryId]);
            $this->pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')
                ->execute([$photoId, $categoryId, (int)$max->fetchColumn() + 1]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($temp !== null) {
                $this->storage->discardTemp($temp);
            }
            // Alleen wat in deze upload is aangemaakt.
            foreach ($created as $file) {
                $this->storage->discard($file);
            }
            throw $e;
        }
        foreach ($created as $file) {
            $this->storage->keep($file);
        }
        return ['status' => 'added', 'id' => $photoId, 'name' => $name];
    }

    /**
     * Controleert de ontvangen formaten: echte afbeeldingen, de juiste breedtes en dezelfde verhouding.
     *
     * @param array<int, string> $files
     * @return array<int, array{path: string, w: int, h: int, type: int}> op breedte, van klein naar groot
     */
    private function inspect(array $files): array
    {
        if ($files === [] || count($files) > count(PhotoImporter::WIDTHS)) {
            throw new DomainException('De webformaten van de foto ontbreken of zijn onjuist.');
        }
        ksort($files);
        $out = [];
        foreach ($files as $width => $path) {
            $size = is_file($path) ? (int)filesize($path) : 0;
            if ($size <= 0 || $size > self::MAX_VARIANT_BYTES) {
                throw new DomainException('Een webformaat is leeg of groter dan 8 MB.');
            }
            $info = @getimagesize($path);
            if ($info === false || !in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                throw new DomainException('Het bestand is geen geldige afbeelding.');
            }
            if ($info[0] !== $width || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
                throw new DomainException('De afmetingen van een webformaat kloppen niet.');
            }
            if ($this->decode($path) === null) {
                throw new DomainException('De afbeelding is beschadigd en kan niet worden gelezen.');
            }
            $out[$width] = ['path' => $path, 'w' => $info[0], 'h' => $info[1], 'type' => $info[2]];
        }

        $largest = $out[array_key_last($out)];
        $expected = array_values(array_unique(array_map(static fn(int $w): int => min($w, $largest['w']), PhotoImporter::WIDTHS)));
        sort($expected);
        if ($largest['w'] > max(PhotoImporter::WIDTHS) || array_keys($out) !== $expected) {
            throw new DomainException('De set webformaten is niet compleet.');
        }
        foreach ($out as $variant) {
            if (abs($variant['h'] - $largest['h'] * $variant['w'] / $largest['w']) > 2) {
                throw new DomainException('De webformaten hebben niet dezelfde verhouding.');
            }
        }
        return $out;
    }

    private function decode(string $path): ?GdImage
    {
        $image = @imagecreatefromstring((string)file_get_contents($path));
        return $image instanceof GdImage ? $image : null;
    }

    /** @param array{path: string, type: int} $variant */
    private function write(array $variant, string $target): void
    {
        $data = (string)file_get_contents($variant['path']);
        if ($variant['type'] === IMAGETYPE_WEBP && self::isCleanWebp($data)) {
            if (file_put_contents($target, $data) !== strlen($data)) {
                throw new RuntimeException('Schrijven is mislukt (rechten of schijfruimte).');
            }
            return;
        }
        $image = $this->decode($variant['path']);
        if ($image === null) {
            throw new RuntimeException('Afbeelding kan niet worden gelezen.');
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        if (!@imagewebp($image, $target, PhotoImporter::QUALITY)) {
            throw new RuntimeException('WebP schrijven is mislukt.');
        }
    }

    /** Een enkelvoudige WebP zonder EXIF, XMP, animatie of gegevens na het einde. */
    public static function isCleanWebp(string $data): bool
    {
        $length = strlen($data);
        if ($length < 20 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WEBP'
            || unpack('V', substr($data, 4, 4))[1] + 8 !== $length) {
            return false;
        }
        for ($offset = 12; $offset + 8 <= $length; $offset += 8 + $size + ($size & 1)) {
            $size = unpack('V', substr($data, $offset + 4, 4))[1];
            if (!in_array(substr($data, $offset, 4), ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ICCP'], true)) {
                return false;
            }
        }
        return $offset === $length;
    }

    /** @param list<int> $widths */
    private function freeKey(string $key, array $widths): string
    {
        $candidate = $key;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $select = $this->pdo->prepare('SELECT COUNT(*) FROM photos WHERE file_key = ?');
            $select->execute([$candidate]);
            $taken = (int)$select->fetchColumn() > 0;
            foreach ($widths as $width) {
                $taken = $taken || $this->storage->exists($candidate . '-' . $width . '.webp');
            }
            if (!$taken) {
                return $candidate;
            }
            $candidate = $key . '-' . bin2hex(random_bytes(3));
        }
        throw new RuntimeException('Er kan geen vrije bestandsnaam worden gevonden.');
    }
}
