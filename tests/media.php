<?php
declare(strict_types=1);

/**
 * Automatische controles voor mijlpaal 3a: migratie 005 (mediabibliotheek), veilige bestandsopslag (MediaStorage),
 * importerconflicten en database-integriteit.
 * Gebruik: php tests/media.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database en de echte mediamap: alles gebeurt in een tijdelijke map.
 * Raakt public/media/photos en storage/database nooit aan.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\MediaStorage;
use App\Core\Migrator;
use App\Core\PhotoImporter;

$failures = 0;
$total = 0;

function check(string $name, bool $ok): void
{
    global $failures, $total;
    $total++;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? '  ok      ' : '  MISLUKT ') . $name . "\n";
}

function rrmdir(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    foreach (scandir($directory) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $directory . '/' . $item;
        is_dir($path) && !is_link($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($directory);
}

function scalar(PDO $pdo, string $sql): int
{
    return (int)$pdo->query($sql)->fetchColumn();
}

/** Namen van alle bestanden in een map, ook verborgen (zonder . en ..). @return list<string> */
function names(string $directory): array
{
    $list = array_values(array_filter(scandir($directory) ?: [], static fn(string $n): bool => $n !== '.' && $n !== '..'));
    sort($list);
    return $list;
}

function tempLeft(string $directory): int
{
    return count(array_filter(names($directory), static fn(string $n): bool => str_starts_with($n, '.tmp-')));
}

function throws(callable $run): string
{
    try {
        $run();
    } catch (Throwable $e) {
        return $e->getMessage();
    }
    return '';
}

$work = sys_get_temp_dir() . '/hansvos-media-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);

// Migraties 001 t/m 004 apart, om een bestaande database van voor mijlpaal 3a na te bootsen.
$dir4 = $work . '/mig4';
mkdir($dir4, 0755, true);
foreach (['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql'] as $file) {
    copy(base_path('database/migrations/' . $file), $dir4 . '/' . $file);
}

$counter = 0;
$legacy = static function () use ($work, $dir4, &$counter): PDO {
    $counter++;
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/legacy' . $counter . '.sqlite']]);
    (new Migrator($pdo, 'sqlite', $dir4))->migrate();
    return $pdo;
};
$current = static function () use ($work, &$counter): PDO {
    $counter++;
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/current' . $counter . '.sqlite']]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    return $pdo;
};

try {
    // ------------------------------------------------------------ migratie 005
    echo "Migratie 005 op een bestaande database\n";
    $old = $legacy();
    $variants = json_encode([['w' => 640, 'f' => 'oud-640.webp'], ['w' => 1280, 'f' => 'oud-1280.webp']]);
    $old->exec("INSERT INTO categories (sort_order) VALUES (1)");
    $old->exec("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (1, 'nl', 'Oud', 'oud')");
    foreach ([1, 2, 3] as $n) {
        $insert = $old->prepare('INSERT INTO photos (file_key, width, height, variants, photo_year, is_featured) VALUES (?, 1280, 853, ?, 2020, ?)');
        $insert->execute(['oud-' . $n . '-abcdef123456', $variants, $n === 1 ? 1 : 0]);
        $id = (int)$old->lastInsertId();
        $old->prepare("INSERT INTO photo_translations (photo_id, lang, title) VALUES (?, 'nl', ?)")->execute([$id, 'Oud ' . $n]);
        $old->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, 1, ?)')->execute([$id, $n * 10]);
    }
    $oldColumns = 'id, file_key, width, height, variants, photo_year, colour_mode, is_featured, featured_sort, print_available, created_at, updated_at';
    $before = md5((string)json_encode($old->query('SELECT ' . $oldColumns . ' FROM photos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
    $keysBefore = $old->query('SELECT file_key FROM photos ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

    $migrator = new Migrator($old, 'sqlite', base_path('database/migrations'));
    check('Alleen migratie 005, 006 en 007 moeten nog draaien', array_keys($migrator->pending()) === ['005_media_library', '006_records', '007_portfolio_archive']);
    check('Migratie 005, 006 en 007 worden uitgevoerd', $migrator->migrate() === ['005_media_library', '006_records', '007_portfolio_archive']);
    check('Tweede keer uitvoeren doet niets', $migrator->migrate() === [] && $migrator->pending() === []);

    $columns = array_column($old->query('PRAGMA table_info(photos)')->fetchAll(), 'name');
    check('photos heeft de nieuwe kolommen', count(array_intersect(['sha256', 'original_filename', 'original_width', 'original_height', 'original_bytes', 'archived_at'], $columns)) === 6);
    check('Bestaande rijen zijn byte voor byte gelijk (id, file_key, afmetingen, formaten, jaartal, vlaggen, datums)', md5((string)json_encode($old->query('SELECT ' . $oldColumns . ' FROM photos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))) === $before);
    check('Alle file_key-waarden zijn ongewijzigd', $old->query('SELECT file_key FROM photos ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === $keysBefore);
    check('Bestaande foto\'s krijgen geen verzonnen metadata (alles NULL, niet gearchiveerd)', scalar($old, 'SELECT COUNT(*) FROM photos WHERE sha256 IS NULL AND original_filename IS NULL AND original_width IS NULL AND original_height IS NULL AND original_bytes IS NULL AND archived_at IS NULL') === 3);
    check('Vertalingen en categoriekoppelingen zijn onaangeroerd', scalar($old, 'SELECT COUNT(*) FROM photo_translations') === 3 && scalar($old, 'SELECT COUNT(*) FROM photo_category') === 3);

    $indexes = $old->query('PRAGMA index_list(photos)')->fetchAll();
    $byName = [];
    foreach ($indexes as $index) {
        $byName[(string)$index['name']] = (int)$index['unique'];
    }
    check('Index op sha256 en archived_at bestaan, sha256 is NIET uniek', array_key_exists('idx_photos_sha256', $byName) && $byName['idx_photos_sha256'] === 0 && array_key_exists('idx_photos_archived', $byName) && $byName['idx_photos_archived'] === 0);
    $hash = str_repeat('a', 64);
    $old->prepare('UPDATE photos SET sha256 = ? WHERE id IN (1, 2)')->execute([$hash]);
    check('Dezelfde SHA-256 bij twee foto\'s is toegestaan (geen unieke index)', scalar($old, "SELECT COUNT(*) FROM photos WHERE sha256 = '" . $hash . "'") === 2);
    check('file_key blijft uniek', throws(static function () use ($old): void {
        $old->exec("INSERT INTO photos (file_key) VALUES ('oud-1-abcdef123456')");
    }) !== '');
    check('Verwijzingen kloppen (foreign key check)', $old->query('PRAGMA foreign_key_check')->fetchAll() === []);

    $mediaFk = false;
    foreach (['page_content', 'page_items'] as $table) {
        foreach ($old->query('PRAGMA foreign_key_list(' . $table . ')')->fetchAll() as $fk) {
            if ((string)$fk['from'] === 'media_id') {
                $mediaFk = true;
            }
        }
    }
    check('De media_id-kolommen zijn bewust ongewijzigd en nog zonder foreign key', !$mediaFk && in_array('media_id', array_column($old->query('PRAGMA table_info(page_content)')->fetchAll(), 'name'), true) && in_array('media_id', array_column($old->query('PRAGMA table_info(page_items)')->fetchAll(), 'name'), true));

    $migration = (string)file_get_contents(base_path('database/migrations/005_media_library.sql'));
    $sql = (string)preg_replace('/^--.*$/m', '', $migration);
    check('Migratie 005 verwijdert of wijzigt niets, heeft geen unieke index en gebruikt alleen standaard-SQL', !preg_match('/\b(DROP|DELETE|TRUNCATE|UPDATE|UNIQUE)\b/i', $sql) && !str_contains($sql, 'PRAGMA') && !str_contains($sql, 'AUTOINCREMENT') && substr_count($sql, 'ADD COLUMN') === 6);

    // ------------------------------------------------------------ MediaStorage
    echo "\nMediaStorage (veilige bestandsopslag)\n";
    $dir = $work . '/store';
    $storage = new MediaStorage($dir);
    $storage->prepare();
    check('De map wordt aangemaakt en is beschrijfbaar', is_dir($dir) && is_writable($dir));
    check('Geldige bestandsnamen', MediaStorage::isValidName('foto-abc123-640.webp') && MediaStorage::isValidName('A_b.c-1.webp'));
    $invalid = ['', '../x.webp', 'a/b.webp', '.htaccess', '.tmp-abc', 'a b.webp', 'a..b.webp', "a\0b.webp", str_repeat('a', 200) . '.webp'];
    $allInvalid = true;
    foreach ($invalid as $name) {
        $allInvalid = $allInvalid && !MediaStorage::isValidName($name) && throws(static fn() => $storage->path($name)) !== '';
    }
    check('Ongeldige namen (leeg, pad, verborgen, spaties, te lang) worden geweigerd', $allInvalid);

    $temp = $storage->newTempPath();
    file_put_contents($temp, 'eerste');
    $storage->store($temp, 'a-640.webp');
    check('Opslaan zet het bestand onder zijn naam en ruimt het tijdelijke bestand op', file_get_contents($dir . '/a-640.webp') === 'eerste' && !is_file($temp) && $storage->exists('a-640.webp'));
$tempNameCheck = $storage->newTempPath();
check(
    'Tijdelijke bestanden beginnen met een punt (nooit publiek)',
    str_starts_with(basename($tempNameCheck), '.tmp-')
);
$storage->discardTemp($tempNameCheck);
$other = new MediaStorage($dir);

    $foreignTemp = $other->newTempPath();
file_put_contents($foreignTemp, 'ANDERE INSTANTIE');

$storage->discardTemp($foreignTemp);

check(
    'Een instantie kan geen tijdelijk bestand van een andere instantie verwijderen',
    file_get_contents($foreignTemp) === 'ANDERE INSTANTIE'
);

$other->discardTemp($foreignTemp);

check(
    'De eigenaar kan het eigen tijdelijke bestand verwijderen',
    !is_file($foreignTemp)
);
    $temp = $storage->newTempPath();
    file_put_contents($temp, 'tweede');
    $message = throws(static fn() => $storage->store($temp, 'a-640.webp'));
    check('Opslaan onder een bestaande naam wordt geweigerd', str_contains($message, 'niet overschreven'));
    check('Het bestaande bestand is ongewijzigd en het tijdelijke bestand is weg', file_get_contents($dir . '/a-640.webp') === 'eerste' && !is_file($temp) && tempLeft($dir) === 0);

    $temp = $storage->newTempPath();
    file_put_contents($temp, '');
    check('Een leeg tijdelijk bestand wordt geweigerd', throws(static fn() => $storage->store($temp, 'leeg-640.webp')) !== '' && !$storage->exists('leeg-640.webp'));

    file_put_contents($dir . '/oud-640.webp', 'OUD');
    check('discard() verwijdert een bestand dat deze operatie zelf aanmaakte', $storage->discard('a-640.webp') === true && !is_file($dir . '/a-640.webp'));
    check('discard() weigert een bestand dat al bestond (blijft staan)', $storage->discard('oud-640.webp') === false && file_get_contents($dir . '/oud-640.webp') === 'OUD');

    $temp = $storage->newTempPath();
    file_put_contents($temp, 'b');
    $storage->store($temp, 'b-640.webp');
    check('Een andere instantie kan een bestand niet verwijderen dat zij niet zelf aanmaakte', $other->discard('b-640.webp') === false && is_file($dir . '/b-640.webp'));
    $storage->keep('b-640.webp');
    check('Na keep() verwijdert discard() het bestand niet meer', $storage->discard('b-640.webp') === false && is_file($dir . '/b-640.webp'));
    $storage->discardTemp($dir . '/oud-640.webp');
    $storage->discardTemp($work . '/store-buiten.tmp');
    check('discardTemp() raakt alleen tijdelijke bestanden in de map aan', file_get_contents($dir . '/oud-640.webp') === 'OUD');


    // Een willekeurig .tmp-bestand mag niet worden verwijderd.
    $forgedTemp = $dir . '/.tmp-niet-van-deze-instantie';
    file_put_contents($forgedTemp, 'NIET AANRAKEN');

    $storage->discardTemp($forgedTemp);

    check(
        'discardTemp() weigert een willekeurig .tmp-bestand in de mediamap',
        file_get_contents($forgedTemp) === 'NIET AANRAKEN'
    );

    @unlink($forgedTemp);

    // Een andere instantie mag elkaars tijdelijke bestanden niet verwijderen.
    $tempFromOther = $other->newTempPath();
    file_put_contents($tempFromOther, 'ANDERE INSTANTIE');

    $storage->discardTemp($tempFromOther);

    check(
        'Een instantie kan geen tijdelijk bestand van een andere instantie opruimen',
        file_get_contents($tempFromOther) === 'ANDERE INSTANTIE'
    );

    $other->discardTemp($tempFromOther);

    check(
        'De eigenaar kan het eigen tijdelijke bestand wel opruimen',
        !is_file($tempFromOther)
    );

    // Een andere instantie mag ook geen bestand van deze instantie opslaan.
    $foreignTemp = $other->newTempPath();
    file_put_contents($foreignTemp, 'VREEMD');

    $foreignMessage = throws(
        static fn() => $storage->store($foreignTemp, 'foreign-640.webp')
    );

    check(
        'store() weigert een tijdelijk bestand van een andere instantie',
        str_contains($foreignMessage, 'niet door deze opslagoperatie')
        && file_get_contents($foreignTemp) === 'VREEMD'
        && !$storage->exists('foreign-640.webp')
    );

    $other->discardTemp($foreignTemp);

    // Eigen tijdelijke bestanden kunnen wel worden opgeruimd.
    $ownedTemp = $storage->newTempPath();
    file_put_contents($ownedTemp, 'eigen');

    $storage->discardTemp($ownedTemp);

    check(
        'discardTemp() verwijdert een eigen, gereserveerd tijdelijk bestand',
        !is_file($ownedTemp)
    );

    if (@symlink($work . '/bestaat-niet-doel', $dir . '/s-640.webp')) {
        $temp = $storage->newTempPath();
        file_put_contents($temp, 'x');
        check('Ook een (kapotte) symbolische link telt als bestaand en wordt niet overschreven', $storage->exists('s-640.webp') && throws(static fn() => $storage->store($temp, 's-640.webp')) !== '' && !file_exists($work . '/bestaat-niet-doel'));
    }

    // ------------------------------------------------------------ PhotoImporter
    echo "\nPhotoImporter: metadata, conflicten en integriteit\n";
    $requirements = PhotoImporter::missingRequirements();
    if ($requirements !== []) {
        echo '  overgeslagen: ' . implode(' ', $requirements) . "\n";
    } else {
        $make = static function (int $w, int $h, int $shade = 40): string {
            $im = imagecreatetruecolor($w, $h);
            imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, $shade, $shade, $shade));
            imagefilledrectangle($im, intdiv($w, 4), intdiv($h, 4), intdiv($w * 3, 4), intdiv($h * 3, 4), imagecolorallocate($im, 200, 200, 200));
            ob_start();
            imagejpeg($im, null, 85);
            return (string)ob_get_clean();
        };
        $content = $make(800, 500);
        $source = $work . '/raw';
        mkdir($source . '/architectuur-industrie', 0755, true);
        file_put_contents($source . '/architectuur-industrie/Zalmtoren.jpg', $content);
        $key = PhotoImporter::slug('Zalmtoren') . '-' . substr(md5($content), 0, 12);
        $log = [];
        $logger = static function (string $line) use (&$log): void {
            $log[] = $line;
        };

        // --- Nieuwe foto: metadata
        $dbA = $current();
        $mediaA = $work . '/media-a';
        $importer = new PhotoImporter($dbA, $mediaA, ['nl', 'en']);
        $result = $importer->import($source, null, false, $logger);
        check('Import van een nieuwe foto slaagt', $result['imported'] === 1 && $result['failed'] === 0 && $result['errors'] === []);
        $row = $dbA->query('SELECT * FROM photos')->fetch(PDO::FETCH_ASSOC);
        check('file_key is nog steeds bestandsnaam plus MD5 (importidentiteit ongewijzigd)', is_array($row) && $row['file_key'] === $key);
        check('Metadata: SHA-256 van het origineel', is_array($row) && $row['sha256'] === hash('sha256', $content));
        check('Metadata: oorspronkelijke bestandsnaam', is_array($row) && $row['original_filename'] === 'Zalmtoren.jpg');
        check('Metadata: originele afmetingen en bestandsgrootte', is_array($row) && (int)$row['original_width'] === 800 && (int)$row['original_height'] === 500 && (int)$row['original_bytes'] === strlen($content));
        check('Nieuwe foto is niet gearchiveerd', is_array($row) && $row['archived_at'] === null);
        $files = names($mediaA);
        check('Bestanden staan er onder de bekende namen, zonder tijdelijke resten', $files === [$key . '-640.webp', $key . '-800.webp'] && tempLeft($mediaA) === 0);

        // --- Opnieuw draaien
        $fingerprint = static fn(string $dir): string => md5((string)json_encode(array_map(static fn(string $n): string => $n . ':' . md5_file($dir . '/' . $n), names($dir))));
        $filesBefore = $fingerprint($mediaA);
        $rowBefore = md5((string)json_encode($dbA->query('SELECT * FROM photos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
        $again = $importer->import($source);
        check('Opnieuw importeren: overgeslagen, niets nieuw, niets gewijzigd', $again['imported'] === 0 && $again['skipped'] === 1 && $fingerprint($mediaA) === $filesBefore && md5((string)json_encode($dbA->query('SELECT * FROM photos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))) === $rowBefore);

        // --- Een bestaande foto van voor 3a wordt niet aangevuld of herimporteerd
        $dbE = $current();
        $mediaE = $work . '/media-e';
        $dbE->prepare('INSERT INTO photos (file_key, width, height, variants) VALUES (?, 800, 500, ?)')->execute([$key, json_encode([['w' => 800, 'f' => $key . '-800.webp']])]);
        $resultE = (new PhotoImporter($dbE, $mediaE, ['nl', 'en']))->import($source);
        check('Bestaande foto (zonder metadata): overgeslagen, niet aangevuld, geen bestanden geschreven', $resultE['skipped'] === 1 && $resultE['imported'] === 0 && scalar($dbE, 'SELECT COUNT(*) FROM photos') === 1 && scalar($dbE, 'SELECT COUNT(*) FROM photos WHERE sha256 IS NULL AND original_filename IS NULL AND original_bytes IS NULL') === 1 && names($mediaE) === []);

        // --- Conflict: een bestand bestaat al zonder databaserij
        foreach (['800' => '-800.webp', '640' => '-640.webp'] as $label => $suffix) {
            $db = $current();
            $media = $work . '/media-conflict-' . $label;
            mkdir($media, 0755, true);
            file_put_contents($media . '/' . $key . $suffix, 'BESTAAND-' . $label);
            file_put_contents($media . '/andere-foto-640.webp', 'ANDERS');
            $r = (new PhotoImporter($db, $media, ['nl', 'en']))->import($source);
            check('Conflict op ' . $label . ' px: de foto mislukt met een duidelijke melding', $r['failed'] === 1 && $r['imported'] === 0 && isset($r['errors'][0]) && str_contains($r['errors'][0], 'niet overschreven') && str_contains($r['errors'][0], $key . $suffix));
            check('Conflict op ' . $label . ' px: het bestaande bestand is ongewijzigd', file_get_contents($media . '/' . $key . $suffix) === 'BESTAAND-' . $label && file_get_contents($media . '/andere-foto-640.webp') === 'ANDERS');
            check('Conflict op ' . $label . ' px: geen databaserij, geen nieuwe bestanden, geen tijdelijke resten', scalar($db, 'SELECT COUNT(*) FROM photos') === 0 && count(names($media)) === 2 && tempLeft($media) === 0);
        }

        // --- Databasefout: alleen eigen bestanden worden opgeruimd
        $dbD = $current();
        $mediaD = $work . '/media-d';
        mkdir($mediaD, 0755, true);
        file_put_contents($mediaD . '/andere-foto-640.webp', 'ANDERS');
        $dbD->exec("CREATE TRIGGER test_blokkeer BEFORE INSERT ON photos BEGIN SELECT RAISE(ABORT, 'test'); END");
        $r = (new PhotoImporter($dbD, $mediaD, ['nl', 'en']))->import($source);
        check('Databasefout: de foto mislukt, geen rij achtergebleven', $r['failed'] === 1 && $r['imported'] === 0 && scalar($dbD, 'SELECT COUNT(*) FROM photos') === 0);
        check('Databasefout: de zojuist gemaakte bestanden zijn weg, het bestaande bestand blijft staan', names($mediaD) === ['andere-foto-640.webp'] && file_get_contents($mediaD . '/andere-foto-640.webp') === 'ANDERS');

        // --- Dezelfde inhoud onder een andere naam
        $source2 = $work . '/raw-twin';
        foreach (['architectuur-industrie', 'luchtfotografie'] as $folder) {
            mkdir($source2 . '/' . $folder, 0755, true);
        }
        file_put_contents($source2 . '/architectuur-industrie/eerste-naam.jpg', $content);
        file_put_contents($source2 . '/luchtfotografie/tweede-naam.jpg', $content);
        $dbG = $current();
        $log = [];
        $rG = (new PhotoImporter($dbG, $work . '/media-g', ['nl', 'en']))->import($source2, null, false, $logger);
        check('Dezelfde inhoud onder twee namen: twee foto\'s (identiteit ongewijzigd), met dezelfde SHA-256', $rG['imported'] === 2 && $rG['failed'] === 0 && scalar($dbG, 'SELECT COUNT(DISTINCT file_key) FROM photos') === 2 && scalar($dbG, 'SELECT COUNT(DISTINCT sha256) FROM photos') === 1);
        check('Dezelfde inhoud: alleen een melding, geen fout', count(array_filter($log, static fn(string $l): bool => str_contains($l, 'dezelfde inhoud'))) === 1);

        // --- Integriteit
        check('Na importeren: verwijzingen kloppen (foreign key check)', $dbA->query('PRAGMA foreign_key_check')->fetchAll() === [] && $dbG->query('PRAGMA foreign_key_check')->fetchAll() === []);
        check('Na importeren: elk geregistreerd formaat bestaat als bestand', (static function () use ($dbG, $work): bool {
            foreach ($dbG->query('SELECT variants FROM photos')->fetchAll(PDO::FETCH_COLUMN) as $json) {
                foreach ((array)json_decode((string)$json, true) as $variant) {
                    if (!is_file($work . '/media-g/' . $variant['f'])) {
                        return false;
                    }
                }
            }
            return true;
        })());

        // --- Database zonder migratie 005
        $oldDb = $legacy();
        $message = throws(static fn() => (new PhotoImporter($oldDb, $work . '/media-old', ['nl', 'en']))->import($source));
        check('Zonder migratie 005 start de import niet, met de oplossing in de melding', str_contains($message, 'migratie 005') && str_contains($message, 'bash scripts/dev.sh migrate') && !is_dir($work . '/media-old'));
        $steps = (new PhotoImporter($oldDb, $work . '/media-old2', ['nl', 'en']))->selfCheck();
        $failedSteps = array_filter($steps, static fn(array $s): bool => !$s['ok']);
        check('De omgevingscontrole meldt de ontbrekende migratie', count($failedSteps) === 1 && str_contains(array_values($failedSteps)[0]['name'], 'Databasetabellen'));
    }
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
