<?php
declare(strict_types=1);

/**
 * Alleen-lezen controle van de foto's die in photo-catalog/data/categories.json bij 'websitebeelden' staan.
 *
 *   php scripts/check-website-images.php
 *   php scripts/check-website-images.php --photos=/pad/naar/photos-clean --staging=/pad/naar/catalog-staging
 *   (optioneel --database=/absoluut/pad.sqlite voor een ander databasebestand)
 *
 * Per bestand: bestaat het in photos-clean, staat het in de importmap (catalog-staging), en komt het (op
 * bestandssleutel, SHA-256 of oorspronkelijke bestandsnaam) al voor in de database? Zo is vooraf te zien of een
 * import nieuwe foto's maakt of dubbelen zou geven. Er wordt niets geschreven: geen database, geen bestanden.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\PhotoImporter;

$options = ['photos' => base_path('photos-clean'), 'staging' => base_path('content-import/catalog-staging')];
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--photos=')) {
        $options['photos'] = rtrim(substr($argument, 9), '/');
    } elseif (str_starts_with($argument, '--staging=')) {
        $options['staging'] = rtrim(substr($argument, 10), '/');
    } elseif (str_starts_with($argument, '--database=')) {
        // Een ander SQLite-bestand lezen dan in de configuratie (bedoeld voor tests); absoluut pad.
        $database = substr($argument, 11);
        if ($database === '' || $database[0] !== '/') {
            fwrite(STDERR, "--database vraagt om een absoluut pad.\n");
            exit(1);
        }
        Config::merge(['db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $database]]]);
    } else {
        fwrite(STDERR, "Onbekende optie: {$argument}\n");
        exit(1);
    }
}

$catalogFile = base_path('photo-catalog/data/categories.json');
if (!is_file($catalogFile)) {
    fwrite(STDERR, "Catalogus niet gevonden: {$catalogFile}\n");
    exit(1);
}
$catalog = json_decode((string)file_get_contents($catalogFile), true);
if (!is_array($catalog)) {
    fwrite(STDERR, "De catalogus heeft geen geldige structuur.\n");
    exit(1);
}

$entries = [];
foreach ($catalog as $path => $categories) {
    if (is_string($path) && is_array($categories) && in_array('websitebeelden', $categories, true)) {
        $entries[] = str_replace('\\', '/', $path);
    }
}
sort($entries);

// Database alleen lezen, en een ontbrekend SQLite-bestand niet aanmaken.
$pdo = null;
$dbNote = '';
try {
    if (Database::driver() === 'sqlite') {
        $dbPath = (string)Config::get('db.sqlite.path', 'storage/database/hansvos.sqlite');
        $dbPath = ($dbPath !== '' && $dbPath[0] === '/') ? $dbPath : base_path($dbPath);
        if (is_file($dbPath)) {
            $pdo = Database::connection();
        } else {
            $dbNote = "Database niet gevonden ({$dbPath}): alleen de bestanden zijn gecontroleerd.";
        }
    } else {
        $pdo = Database::connection();
    }
    if ($pdo !== null) {
        $pdo->query('SELECT sha256, original_filename FROM photos LIMIT 1')->closeCursor();
    }
} catch (Throwable $e) {
    $pdo = null;
    $dbNote = 'Database niet te lezen (' . $e->getMessage() . '): alleen de bestanden zijn gecontroleerd.';
}

$stagedNames = [];
$stagingDir = $options['staging'] . '/websitebeelden';
foreach (is_dir($stagingDir) ? (scandir($stagingDir) ?: []) : [] as $name) {
    if ($name !== '.' && $name !== '..') {
        $stagedNames[$name] = true;
    }
}

printf("Websitebeelden in de catalogus: %d\nFotomap: %s\nImportmap: %s\n\n", count($entries), $options['photos'], $options['staging']);

$counts = ['nieuw' => 0, 'bestaat al' => 0, 'zelfde inhoud, andere naam' => 0, 'ontbreekt in fotomap' => 0, 'in importmap' => 0];
$seenKeys = [];
$seenHashes = [];
$problems = [];

foreach ($entries as $relative) {
    $base = basename($relative);
    $file = $options['photos'] . '/' . $relative;
    $staged = isset($stagedNames[$base]);
    $counts['in importmap'] += $staged ? 1 : 0;

    if (!is_file($file) || preg_match('~(^|/)\.\.(/|$)~', $relative) === 1) {
        $counts['ontbreekt in fotomap']++;
        printf("  %-22s %s\n", 'ONTBREEKT in fotomap', $relative);
        continue;
    }

    $md5 = md5_file($file);
    $sha = hash_file('sha256', $file);
    if ($md5 === false || $sha === false) {
        $problems[] = $relative . ': niet leesbaar';
        continue;
    }
    $key = PhotoImporter::slug(pathinfo($base, PATHINFO_FILENAME)) . '-' . substr($md5, 0, 12);
    $state = 'nieuw';
    $detail = '';

    if ($pdo !== null) {
        $byKey = $pdo->prepare('SELECT id FROM photos WHERE file_key = ?');
        $byKey->execute([$key]);
        $id = $byKey->fetchColumn();
        if ($id !== false) {
            $state = 'bestaat al';
            $detail = 'foto-id ' . $id;
        } else {
            $bySha = $pdo->prepare('SELECT file_key FROM photos WHERE sha256 = ? LIMIT 1');
            $bySha->execute([$sha]);
            $other = $bySha->fetchColumn();
            if ($other !== false) {
                $state = 'zelfde inhoud, andere naam';
                $detail = 'bestaande foto ' . $other;
            }
        }
    }
    if (isset($seenKeys[$key]) || isset($seenHashes[$sha])) {
        $problems[] = $relative . ': dezelfde inhoud als ' . ($seenKeys[$key] ?? $seenHashes[$sha]) . ' (binnen de websitebeelden)';
    }
    $seenKeys[$key] = $relative;
    $seenHashes[$sha] = $relative;
    $counts[$state]++;

    printf("  %-22s %s%s%s\n", strtoupper($state), $relative, $staged ? '  [in importmap]' : '', $detail !== '' ? '  (' . $detail . ')' : '');
}

echo "\nSamenvatting\n";
foreach ($counts as $label => $count) {
    printf("  %-30s %d\n", $label, $count);
}
if ($dbNote !== '') {
    echo "\n", $dbNote, "\n";
}
if ($pdo !== null) {
    $category = $pdo->query("SELECT category_id FROM category_translations WHERE (lang = 'nl' AND slug = 'websitebeelden') OR (lang = 'en' AND slug = 'website-images') LIMIT 1");
    echo "\nCategorie 'websitebeelden' in de database: ", ($category !== false && $category->fetchColumn() !== false) ? 'ja (wordt hergebruikt)' : 'nee (de import maakt hem verborgen aan)', "\n";
}
if ($problems !== []) {
    echo "\nAandachtspunten:\n";
    foreach ($problems as $problem) {
        echo '  - ', $problem, "\n";
    }
}
echo "\nAlleen gelezen: er is niets gewijzigd.\n";
