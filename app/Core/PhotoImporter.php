<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\PlaceholderContent;
use GdImage;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Importeert foto's uit mappen per categorie (content-import/raw/{categorie}/) in het portfolio:
 * maakt geoptimaliseerde WebP-formaten zonder metadata (dus zonder GPS) en legt ze vast in de database.
 * De originelen worden alleen gelezen, nooit gewijzigd.
 *
 * Elke vereiste wordt vooraf gecontroleerd en een ontbrekende vereiste geeft een duidelijke melding.
 * Een foto die niet verwerkt kan worden, laat geen halve bestanden of databaserijen achter.
 *
 * Veiligheid van bestanden (mijlpaal 3a, zie App\Core\MediaStorage): een bestaand bestand in de mediamap wordt nooit
 * overschreven. Bestaat een bestandsnaam al zonder bijbehorende databaserij, dan mislukt die foto met een melding.
 * Bij een fout worden alleen bestanden verwijderd die tijdens diezelfde foto-import zijn aangemaakt.
 *
 * Metadata voor nieuwe foto's: SHA-256, bestandsnaam, afmetingen en grootte van het origineel. Bestaande foto's worden
 * niet aangevuld of gewijzigd. De identiteit van een foto (file_key: naam plus MD5) is ongewijzigd.
 */
final class PhotoImporter
{
    public const WIDTHS = [640, 1280, 2000];
    public const QUALITY = 82;
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * Verborgen importcategorieen (categories.is_visible = 0): zij staan in de mediabibliotheek maar niet op de publieke
     * site (geen tab, geen menu). Bewust niet in config/placeholder_content.php: daar staan de publieke categorieen.
     * De categorie wordt alleen aangemaakt als er een map met die naam met bestanden in de bronmap staat, en nooit dubbel
     * (bestaande categorie op slug in NL of EN wordt hergebruikt).
     */
    public const HIDDEN_CATEGORIES = [
        'websitebeelden' => [
            'nl' => ['title' => 'Websitebeelden', 'slug' => 'websitebeelden'],
            'en' => ['title' => 'Website images', 'slug' => 'website-images'],
        ],
    ];

    private MediaStorage $storage;

    /** @param list<string> $languages */
    public function __construct(
        private PDO $pdo,
        private string $mediaDir,
        private array $languages = ['nl', 'en'],
    ) {
        $this->storage = new MediaStorage($mediaDir);
    }

    /** Map waar de site de geimporteerde bestanden verwacht (zie Portfolio::MEDIA_URL). */
    public static function defaultMediaDir(): string
    {
        return base_path('public/media/photos');
    }

    /**
     * Wat er ontbreekt om afbeeldingen te kunnen verwerken. Leeg als alles in orde is.
     *
     * @return list<string>
     */
    public static function missingRequirements(): array
    {
        if (!extension_loaded('gd')) {
            return ['De PHP-extensie GD ontbreekt. Gebruik een PHP-installatie met GD (bij Homebrew zit GD in php@8.4; controleer met: php -m | grep gd).'];
        }

        $missing = [];
        foreach (['getimagesize', 'imagecreatefromstring', 'imagecreatetruecolor', 'imagecopyresampled', 'imagewebp'] as $function) {
            if (!function_exists($function)) {
                $missing[] = "De PHP-functie {$function}() ontbreekt.";
            }
        }
        $info = function_exists('gd_info') ? gd_info() : [];
        if (empty($info['WebP Support'])) {
            $missing[] = 'GD is gebouwd zonder WebP-ondersteuning (controleer met: php -r \'print_r(gd_info());\').';
        }
        if (empty($info['JPEG Support'])) {
            $missing[] = 'GD is gebouwd zonder JPEG-ondersteuning.';
        }
        if (!extension_loaded('mbstring')) {
            $missing[] = 'De PHP-extensie mbstring ontbreekt.';
        }
        return $missing;
    }

    /**
     * Controleert de hele keten met een kleine testafbeelding: maken, lezen, verkleinen, als WebP schrijven,
     * terug lezen, en de uitvoermap. Zo is te zien welke stap in een omgeving niet werkt.
     *
     * @return list<array{name: string, ok: bool, detail: string}>
     */
    public function selfCheck(): array
    {
        $results = [];
        $step = static function (string $name, callable $run) use (&$results): mixed {
            try {
                $value = $run();
                $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($value) ? $value : ''];
                return $value;
            } catch (Throwable $e) {
                $results[] = ['name' => $name, 'ok' => false, 'detail' => $e->getMessage()];
                return null;
            }
        };

        $missing = self::missingRequirements();
        $step('GD met WebP en JPEG is beschikbaar', static function () use ($missing): string {
            if ($missing !== []) {
                throw new RuntimeException(implode(' ', $missing));
            }
            $info = gd_info();
            return 'GD ' . ($info['GD Version'] ?? '?');
        });
        if ($missing !== []) {
            return $results;
        }

        $directory = sys_get_temp_dir() . '/hansvos-gdcheck-' . bin2hex(random_bytes(4));
        try {
            $step('Tijdelijke map aanmaken', static function () use ($directory): void {
                if (!@mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new RuntimeException('Kan geen tijdelijke map maken in ' . sys_get_temp_dir());
                }
            });

            $jpeg = $step('Testafbeelding maken en als JPEG coderen', static function (): string {
                $image = imagecreatetruecolor(160, 100);
                if ($image === false) {
                    throw new RuntimeException('imagecreatetruecolor() mislukt.');
                }
                imagefilledrectangle($image, 0, 0, 160, 100, (int)imagecolorallocate($image, 30, 90, 160));
                ob_start();
                $ok = imagejpeg($image, null, 85);
                $data = (string)ob_get_clean();
                if (!$ok || $data === '') {
                    throw new RuntimeException('imagejpeg() leverde geen gegevens.');
                }
                return $data;
            });

            $decoded = $step('JPEG terug lezen met GD', static function () use ($jpeg): GdImage {
                $image = @imagecreatefromstring((string)$jpeg);
                if ($image === false) {
                    throw new RuntimeException('imagecreatefromstring() kan de JPEG niet lezen.');
                }
                return $image;
            });

            $step('Verkleinen en als WebP schrijven', function () use ($decoded, $directory): string {
                if (!$decoded instanceof GdImage) {
                    throw new RuntimeException('Overgeslagen: de vorige stap is mislukt.');
                }
                $path = $directory . '/test-80.webp';
                $this->writeVariant($decoded, 160, 100, 80, $path, false);
                return filesize($path) . ' bytes';
            });

            $step('WebP-bestand terug lezen', static function () use ($directory): string {
                $info = @getimagesize($directory . '/test-80.webp');
                if ($info === false || $info[0] !== 80 || $info[2] !== IMAGETYPE_WEBP) {
                    throw new RuntimeException('Het geschreven WebP-bestand is niet te lezen of heeft de verkeerde afmeting.');
                }
                return $info[0] . 'x' . $info[1];
            });

            $step('Uitvoermap is beschrijfbaar (' . $this->mediaDir . ')', function (): void {
                $this->storage->prepare();
            });

            $step('Databasetabellen en -kolommen zijn aanwezig', function (): void {
                $this->assertTables();
            });

            $step('EXIF-uitlezen (optioneel)', static function (): string {
                return function_exists('exif_read_data')
                    ? 'beschikbaar'
                    : 'niet beschikbaar: de oriëntatie wordt niet gecorrigeerd en er wordt geen jaartal uit de foto gehaald';
            });
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
        return $results;
    }

    /**
     * @param callable(string): void|null $log
     * @return array{categories: int, imported: int, skipped: int, linked: int, failed: int, errors: list<string>}
     */
    public function import(string $source, ?int $limit = null, bool $dryRun = false, ?callable $log = null): array
    {
        $log ??= static function (string $line): void {
        };
        $result = ['categories' => 0, 'imported' => 0, 'skipped' => 0, 'linked' => 0, 'failed' => 0, 'errors' => []];

        if (!is_dir($source) || !is_readable($source)) {
            throw new RuntimeException("Bronmap bestaat niet of is niet leesbaar: {$source}");
        }

        if (!$dryRun) {
            $missing = self::missingRequirements();
            if ($missing !== []) {
                throw new RuntimeException("De foto-import kan niet starten:\n - " . implode("\n - ", $missing));
            }
            $this->assertTables();
            $this->storage->prepare();
        }

        $ids = $dryRun ? [] : $this->ensureCategories();
        $result['categories'] = count($ids);
        $known = array_map(static fn(array $c): string => $c['key'], PlaceholderContent::categories('nl'));
        $known = array_merge($known, array_keys(self::HIDDEN_CATEGORIES));

        // Submappen met scandir in plaats van glob(): glob() gaat fout bij speciale tekens in het pad
        // (zoals [ of {) en GLOB_ONLYDIR werkt niet op elk systeem.
        $directories = [];
        foreach (scandir($source) ?: [] as $name) {
            if ($name !== '' && $name[0] !== '.' && is_dir(rtrim($source, '/') . '/' . $name)) {
                $directories[] = rtrim($source, '/') . '/' . $name;
            }
        }
        sort($directories);
        foreach ($directories as $directory) {
            $key = basename($directory);
            if (!in_array($key, $known, true)) {
                $log("Map '{$key}' is geen bekende categorie en wordt overgeslagen (bekend: " . implode(', ', $known) . ').');
                continue;
            }

            $files = $this->files($directory);
            $log("Categorie '{$key}': " . count($files) . ' bestand(en)');
            if (!$dryRun && $files !== [] && isset(self::HIDDEN_CATEGORIES[$key])) {
                $ids[$key] = $this->ensureHiddenCategory($key, $log);
            }

            foreach ($files as $position => $file) {
                if ($limit !== null && ($result['imported'] + $result['skipped']) >= $limit) {
                    break 2;
                }
                try {
                    $this->importFile($file, $key, ($position + 1) * 10, $ids[$key] ?? null, $dryRun, $result, $log);
                } catch (Throwable $e) {
                    $message = basename($file) . ': ' . $e->getMessage();
                    $result['failed']++;
                    $result['errors'][] = $message;
                    $log('  MISLUKT ' . $message);
                }
            }
        }

        return $result;
    }

    /** Controleert of de tabellen en de kolommen van migratie 005 aanwezig zijn. */
    private function assertTables(): void
    {
        foreach (['photos', 'photo_translations', 'categories', 'category_translations', 'photo_category'] as $table) {
            try {
                $this->pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
            } catch (Throwable) {
                throw new RuntimeException("Databasetabel '{$table}' ontbreekt. Draai eerst: bash scripts/dev.sh migrate");
            }
        }
        try {
            $this->pdo->query('SELECT sha256, original_filename, original_width, original_height, original_bytes, archived_at FROM photos LIMIT 1');
        } catch (Throwable) {
            throw new RuntimeException('De kolommen van de mediabibliotheek ontbreken in de tabel photos (migratie 005). Draai eerst: bash scripts/dev.sh migrate');
        }
    }

    /**
     * Zoekt een verborgen importcategorie op slug (NL of EN) en maakt hem alleen aan als hij ontbreekt, als onzichtbare
     * categorie achteraan. Een bestaande categorie wordt niet gewijzigd.
     *
     * @param callable(string): void $log
     */
    private function ensureHiddenCategory(string $key, callable $log): int
    {
        $definition = self::HIDDEN_CATEGORIES[$key];
        $select = $this->pdo->prepare(
            "SELECT category_id FROM category_translations WHERE (lang = 'nl' AND slug = ?) OR (lang = 'en' AND slug = ?) ORDER BY category_id LIMIT 1"
        );
        $select->execute([$definition['nl']['slug'], $definition['en']['slug']]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int)$id;
        }

        $next = $this->pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM categories');
        $order = (int)($next === false ? 0 : $next->fetchColumn()) + 10;
        $insert = $this->pdo->prepare('INSERT INTO categories (sort_order, is_visible) VALUES (?, 0)');
        $insert->execute([$order]);
        $id = (int)$this->pdo->lastInsertId();

        $translation = $this->pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)');
        foreach ($this->languages as $lang) {
            $text = $definition[$lang] ?? $definition['nl'];
            $translation->execute([$id, $lang, $text['title'], $text['slug']]);
        }
        $log("  verborgen categorie '{$key}' aangemaakt (niet zichtbaar op de website)");
        return $id;
    }

    /** @return array<string, int> categoriesleutel => id */
    private function ensureCategories(): array
    {
        $ids = [];
        $order = 0;
        foreach (PlaceholderContent::categories('nl') as $category) {
            $order += 10;
            $select = $this->pdo->prepare("SELECT category_id FROM category_translations WHERE lang = 'nl' AND slug = ?");
            $select->execute([$category['slug']]);
            $id = $select->fetchColumn();

            if ($id === false) {
                $this->pdo->exec('INSERT INTO categories (sort_order) VALUES (' . $order . ')');
                $id = (int)$this->pdo->lastInsertId();
                $insert = $this->pdo->prepare(
                    'INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)'
                );
                foreach ($this->languages as $lang) {
                    $localized = null;
                    foreach (PlaceholderContent::categories($lang) as $candidate) {
                        if ($candidate['key'] === $category['key']) {
                            $localized = $candidate;
                        }
                    }
                    $insert->execute([$id, $lang, $localized['title'] ?? $category['title'], $localized['slug'] ?? $category['slug']]);
                }
            }
            $ids[$category['key']] = (int)$id;
        }
        return $ids;
    }

    /** @return list<string> */
    private function files(string $directory): array
    {
        $files = [];
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '' || $name[0] === '.') {
                continue;
            }
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($extension, self::EXTENSIONS, true) && is_file($directory . '/' . $name)) {
                $files[] = $directory . '/' . $name;
            }
        }
        natcasesort($files);
        return array_values($files);
    }

    /**
     * @param array<string, mixed> $result
     * @param callable(string): void $log
     */
    private function importFile(string $file, string $categoryKey, int $sortOrder, ?int $categoryId, bool $dryRun, array &$result, callable $log): void
    {
        $base = pathinfo($file, PATHINFO_FILENAME);
        $hash = md5_file($file);
        if ($hash === false) {
            throw new RuntimeException('Bestand is niet leesbaar.');
        }
        // De identiteit van een foto is haar inhoud: dezelfde foto in twee mappen is een foto.
        // Dit blijft ongewijzigd (naam plus MD5): bestaande file_key-waarden en URL's hangen eraan.
        $fileKey = self::slug($base) . '-' . substr($hash, 0, 12);

        if ($dryRun) {
            $log("  zou importeren: {$fileKey}");
            $result['imported']++;
            return;
        }

        $select = $this->pdo->prepare('SELECT id FROM photos WHERE file_key = ?');
        $select->execute([$fileKey]);
        $photoId = $select->fetchColumn();

        if ($photoId === false) {
            $sha256 = hash_file('sha256', $file);
            $bytes = filesize($file);
            if ($sha256 === false || $bytes === false) {
                throw new RuntimeException('Bestand is niet leesbaar.');
            }
            $original = basename($file);
            $original = mb_check_encoding($original, 'UTF-8') ? mb_substr($original, 0, 255) : null;

            // Alleen een melding: dezelfde inhoud onder een andere naam blijft een aparte foto (identiteit ongewijzigd).
            $twin = $this->pdo->prepare('SELECT file_key FROM photos WHERE sha256 = ? LIMIT 1');
            $twin->execute([$sha256]);
            $twinKey = $twin->fetchColumn();
            if ($twinKey !== false) {
                $log("  let op: dezelfde inhoud (SHA-256) als bestaande foto {$twinKey}; wordt als aparte foto opgeslagen");
            }

            [$variants, $width, $height, $year, $sourceWidth, $sourceHeight] = $this->process($file, $fileKey);

            try {
                $this->pdo->beginTransaction();
                $insert = $this->pdo->prepare(
                    'INSERT INTO photos (file_key, width, height, variants, photo_year, sha256, original_filename, original_width, original_height, original_bytes) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([$fileKey, $width, $height, json_encode($variants), $year, $sha256, $original, $sourceWidth, $sourceHeight, $bytes]);
                $photoId = (int)$this->pdo->lastInsertId();

                $title = self::titleFromFilename($base);
                if ($title !== '') {
                    $translation = $this->pdo->prepare(
                        'INSERT INTO photo_translations (photo_id, lang, title, alt_text) VALUES (?, ?, ?, ?)'
                    );
                    foreach ($this->languages as $lang) {
                        $translation->execute([$photoId, $lang, $title, $title]);
                    }
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                // Alleen bestanden verwijderen die in deze import zijn aangemaakt (MediaStorage::discard weigert de rest).
                foreach ($variants as $variant) {
                    $this->storage->discard($variant['f']);
                }
                throw $e;
            }
            foreach ($variants as $variant) {
                $this->storage->keep($variant['f']);
            }
            $result['imported']++;
            $log('  geimporteerd ' . basename($file) . ' -> ' . $fileKey . ' (' . $width . 'x' . $height . ')');
        } else {
            $result['skipped']++;
            $log('  bestond al ' . basename($file));
        }

        if ($categoryId !== null) {
            $check = $this->pdo->prepare('SELECT COUNT(*) FROM photo_category WHERE photo_id = ? AND category_id = ?');
            $check->execute([(int)$photoId, $categoryId]);
            if ((int)$check->fetchColumn() === 0) {
                $link = $this->pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)');
                $link->execute([(int)$photoId, $categoryId, $sortOrder]);
                $result['linked']++;
                $log("  gekoppeld aan categorie '{$categoryKey}'");
            }
        }
    }

    /**
     * Leest een foto, corrigeert de oriëntatie en schrijft de WebP-formaten (zonder iets te overschrijven).
     *
     * @return array{0: list<array{w: int, f: string}>, 1: int, 2: int, 3: int|null, 4: int, 5: int}
     *         formaten, breedte, hoogte, opnamejaar, originele breedte en hoogte (zoals in het bestand opgeslagen)
     */
    private function process(string $file, string $fileKey): array
    {
        $info = @getimagesize($file);
        if ($info === false) {
            throw new RuntimeException('Geen geldig afbeeldingsbestand (of een niet-ondersteund formaat).');
        }
        [$sourceWidth, $sourceHeight, $type] = $info;

        $support = [IMAGETYPE_JPEG => 'JPEG Support', IMAGETYPE_PNG => 'PNG Support', IMAGETYPE_WEBP => 'WebP Support'];
        if (!isset($support[$type])) {
            throw new RuntimeException('Bestandstype wordt niet ondersteund (alleen JPEG, PNG en WebP).');
        }
        if (empty(gd_info()[$support[$type]])) {
            throw new RuntimeException('GD ondersteunt dit bestandstype niet in deze PHP-installatie.');
        }
        $this->assertMemory($sourceWidth, $sourceHeight);

        $data = file_get_contents($file);
        if ($data === false || $data === '') {
            throw new RuntimeException('Bestand is leeg of niet leesbaar.');
        }
        $image = @imagecreatefromstring($data);
        unset($data);
        if (!$image instanceof GdImage) {
            throw new RuntimeException('GD kan de afbeelding niet decoderen (bestand beschadigd?).');
        }

        // Oriëntatie en opnamejaar uit EXIF. De metadata zelf (ook GPS) wordt niet meegenomen.
        $orientation = 1;
        $year = null;
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            if (is_array($exif)) {
                $orientation = (int)($exif['Orientation'] ?? 1);
                if (!empty($exif['DateTimeOriginal']) && preg_match('/^(\d{4}):/', (string)$exif['DateTimeOriginal'], $m) === 1) {
                    $year = (int)$m[1];
                }
            }
        }
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($image, (float)$angle, 0);
            if ($rotated instanceof GdImage) {
                $image = $rotated;
            }
        }

        $hasAlpha = $type !== IMAGETYPE_JPEG;
        if ($hasAlpha) {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        $width = imagesx($image);
        $height = imagesy($image);

        $targets = [];
        foreach (self::WIDTHS as $target) {
            $targets[] = min($target, $width);
        }
        $targets = array_values(array_unique($targets));
        sort($targets);

        // Eerst controleren, dan pas schrijven: een bestaande bestandsnaam stopt de foto voordat er iets is aangemaakt.
        foreach ($targets as $target) {
            $name = $fileKey . '-' . $target . '.webp';
            if ($this->storage->exists($name)) {
                throw new RuntimeException(
                    "Bestand bestaat al en wordt niet overschreven: {$name} (er is geen databaserij voor deze foto; controleer de mediamap)"
                );
            }
        }

        $variants = [];
        $temp = null;
        try {
            foreach ($targets as $target) {
                $name = $fileKey . '-' . $target . '.webp';
                $temp = $this->storage->newTempPath();
                $this->writeVariant($image, $width, $height, $target, $temp, $hasAlpha);
                $this->storage->store($temp, $name);
                $temp = null;
                $variants[] = ['w' => $target, 'f' => $name];
            }
        } catch (Throwable $e) {
            if ($temp !== null) {
                $this->storage->discardTemp($temp);
            }
            // Alleen wat in deze foto-import is aangemaakt wordt weer verwijderd.
            foreach ($variants as $variant) {
                $this->storage->discard($variant['f']);
            }
            throw $e;
        }
        unset($image);

        $largest = max($targets);
        return [$variants, $largest, (int)round($height * $largest / $width), $year, (int)$sourceWidth, (int)$sourceHeight];
    }

    /**
     * Verkleint (of kopieert) naar $targetWidth en schrijft een WebP-bestand. Controleert of het bestand er echt staat.
     * Schrijft nooit over een bestaand bestand heen.
     */
    private function writeVariant(GdImage $image, int $width, int $height, int $targetWidth, string $path, bool $alpha): void
    {
        if (
            (file_exists($path) || is_link($path))
            && !$this->storage->isTempPath($path)
        ) {
            throw new RuntimeException(
                'Bestaand bestand wordt niet overschreven: ' . basename($path)
            );
        }

        if ($targetWidth === $width) {
            $output = $image;
        } else {
            $targetHeight = max(1, (int)round($height * $targetWidth / $width));
            $output = imagecreatetruecolor($targetWidth, $targetHeight);
            if (!$output instanceof GdImage) {
                throw new RuntimeException('Er kan geen afbeelding van ' . $targetWidth . ' px breed worden gemaakt (geheugen?).');
            }
            if ($alpha) {
                imagealphablending($output, false);
                imagesavealpha($output, true);
                imagefill($output, 0, 0, (int)imagecolorallocatealpha($output, 0, 0, 0, 127));
            }
            if (!imagecopyresampled($output, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                throw new RuntimeException('Verkleinen naar ' . $targetWidth . ' px is mislukt.');
            }
        }

        // Het tijdelijke pad is door MediaStorage gereserveerd; bij een schrijffout ruimen we het op.
        $written = @imagewebp($output, $path, self::QUALITY);
        if (!$written || !is_file($path) || filesize($path) === 0) {
            @unlink($path);
            $last = error_get_last();
            throw new RuntimeException(
                'WebP schrijven mislukt voor ' . basename($path) . ($last !== null ? ': ' . $last['message'] : ' (controleer rechten en schijfruimte)')
            );
        }
    }

    private function assertMemory(int $width, int $height): void
    {
        $limit = self::memoryLimit();
        if ($limit < 0) {
            return;
        }
        // Bron, eventueel gedraaide kopie en verkleinde versie, ruw geschat.
        $needed = (int)($width * $height * 4 * 2.6) + 16 * 1024 * 1024;
        if (memory_get_usage(true) + $needed > $limit) {
            throw new RuntimeException(sprintf(
                'Foto is te groot voor het geheugen (%d x %d px, geheugenlimiet %s). Verhoog memory_limit of verklein de foto.',
                $width,
                $height,
                (string)ini_get('memory_limit')
            ));
        }
    }

    private static function memoryLimit(): int
    {
        $value = trim((string)ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int)$value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public static function slug(string $name): string
    {
        $name = strtolower($name);
        $name = (string)preg_replace('/[^a-z0-9]+/', '-', $name);
        $name = trim($name, '-');
        return $name === '' ? 'foto' : substr($name, 0, 60);
    }

    /** Titel uit de bestandsnaam. Cameranamen als DSC_1234 zijn geen titel. */
    public static function titleFromFilename(string $base): string
    {
        if (preg_match('/^(img|dsc|dscf|dscn|_?mg|_?dsc|p|pxl)[-_ ]?\d+/i', $base) === 1 || preg_match('/^\d+$/', $base) === 1) {
            return '';
        }
        $title = trim((string)preg_replace('/\s+/', ' ', str_replace(['_', '-', '.'], ' ', $base)));
        return $title === '' ? '' : mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
    }
}
