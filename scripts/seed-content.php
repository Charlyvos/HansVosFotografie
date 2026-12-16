<?php
declare(strict_types=1);

/**
 * Zet de bestaande teksten, paginatitels, beschrijvingen en diensten in de database als beginwaarden.
 *
 *   php scripts/seed-content.php             eerst de databasemigraties, daarna de inhoud overnemen
 *   php scripts/seed-content.php --dry-run   alleen tonen wat er zou gebeuren
 *
 * Veilig om vaker te draaien: bestaande rijen worden nooit gewijzigd of overschreven.
 *
 * --dry-run wijzigt niets: er worden geen migraties uitgevoerd en er wordt niets naar de database geschreven.
 * Bij SQLite draait de proefrun op een tijdelijke kopie van het databasebestand, dat daarna wordt verwijderd.
 * Ontbreken de benodigde tabellen nog, dan stopt de proefrun met een melding: voer dan eerst de normale
 * uitvoering (zonder --dry-run) of php scripts/migrate.php uit.
 *
 * --database=/absoluut/pad.sqlite gebruikt een ander SQLite-bestand dan in de configuratie (bedoeld voor tests).
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\ContentSeeder;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\RecordSeeder;

/**
 * Welke tabellen en kolommen de inhoud nodig heeft (migratie 003 en 004). Alleen lezen, nooit schrijven.
 *
 * @return list<string> wat ontbreekt
 */
function seedMissingSchema(PDO $pdo): array
{
    $required = [
        'pages' => 'page_key, page_type, is_system, sort_order',
        'page_translations' => 'page_id, lang, title, seo_title, seo_description, slug, is_published',
        'page_content' => 'page_id, lang, field_key, field_type, field_value, origin',
        'page_items' => 'page_id, item_group, item_key, sort_order, is_visible, is_featured, archived_at',
        'page_item_translations' => 'item_id, lang, slug, title, body',
    ];
    $missing = [];
    foreach ($required as $table => $columns) {
        try {
            $pdo->query('SELECT ' . $columns . ' FROM ' . $table . ' LIMIT 1')->closeCursor();
        } catch (Throwable) {
            $missing[] = $table;
        }
    }
    return $missing;
}

/**
 * Proefrun zonder enige wijziging: geen migraties, geen schrijfacties op de echte database.
 *
 * @param list<string> $languages
 * @return array{result: array<string, mixed>, note: string}
 */
function seedDryRun(array $languages): array
{
    $copy = null;

    try {
        if (Database::driver() === 'sqlite') {
            $path = (string)Config::get('db.sqlite.path', 'storage/database/hansvos.sqlite');
            if ($path === '' || $path[0] !== '/') {
                $path = base_path($path);
            }
            // Niet verbinden met een bestand dat er niet is: dat zou het kunnen aanmaken.
            if (!is_file($path)) {
                throw new RuntimeException(
                    "De database bestaat nog niet ({$path}).\n"
                    . "Voer eerst de normale migratie uit: php scripts/migrate.php\n"
                    . 'Er is niets gewijzigd.'
                );
            }
            $copy = sys_get_temp_dir() . '/hansvos-seed-dryrun-' . bin2hex(random_bytes(6)) . '.sqlite';
            if (!copy($path, $copy)) {
                throw new RuntimeException('Er kan geen tijdelijke kopie van de database worden gemaakt. Er is niets gewijzigd.');
            }
            $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $copy]]);
            $note = 'De proefrun draaide op een tijdelijke kopie van de database. De echte database is niet aangeraakt.';
        } else {
            $pdo = Database::connection();
            $note = 'De proefrun is binnen een transactie uitgevoerd en teruggedraaid. Er is niets bewaard.';
        }

        $missing = seedMissingSchema($pdo);
        if ($missing !== []) {
            throw new RuntimeException(
                'De database is nog niet bijgewerkt (ontbrekende tabellen of kolommen: ' . implode(', ', $missing) . ").\n"
                . "Voer eerst de normale migratie uit: php scripts/migrate.php (of dit script zonder --dry-run).\n"
                . 'Er is niets gewijzigd.'
            );
        }

        return ['result' => (new ContentSeeder($pdo, $languages))->run(true), 'note' => $note];
    } finally {
        if ($copy !== null) {
            foreach ([$copy, $copy . '-journal', $copy . '-wal', $copy . '-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
}

$dryRun = false;
$database = null;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($argument, '--database=')) {
        $database = substr($argument, 11);
    } else {
        fwrite(STDERR, "Onbekende optie: {$argument}\n");
        exit(1);
    }
}

if ($database !== null) {
    if ($database === '' || $database[0] !== '/') {
        fwrite(STDERR, "--database vraagt om een absoluut pad, bijvoorbeeld --database=/tmp/test.sqlite\n");
        exit(1);
    }
    Config::merge(['db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $database]]]);
}

$note = '';
$records = null;
try {
    $languages = array_values((array)Config::get('languages', ['nl', 'en']));

    if ($dryRun) {
        $dry = seedDryRun($languages);
        $result = $dry['result'];
        $note = $dry['note'];
    } else {
        $pdo = Database::connection();
        (new Migrator($pdo, Database::driver(), base_path('database/migrations')))->migrate();
        $result = (new ContentSeeder($pdo, $languages))->run(false);
        $records = RecordSeeder::run($pdo);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "\nFout: " . $e->getMessage() . "\n");
    exit(1);
}

$labels = [
    'pages' => "pagina's",
    'translations' => 'paginavertalingen (titel, beschrijving, adres)',
    'fields' => 'tekstvelden',
    'items' => 'diensten',
    'item_translations' => 'dienstvertalingen',
];

echo $dryRun ? "Proefrun: er wordt niets geschreven.\n\n" : "Inhoud overgenomen.\n\n";
echo str_pad('', 52, '-'), "\n", str_pad('', 36), "nieuw  bestond al\n";
foreach ($labels as $key => $label) {
    printf("%-36s%5d  %10d\n", $label, $result['created'][$key], $result['existing'][$key]);
}

if ($result['missing'] !== []) {
    echo "\nNiet overgenomen (leeg of ontbrekend in het taalbestand):\n";
    foreach ($result['missing'] as $entry) {
        echo '  - ', $entry, "\n";
    }
}
if ($records !== null) {
    echo "\nBoeken, publicaties, prijzen en exposities: ", match ($records['status']) {
        'seeded' => $records['created'] . ' items overgenomen uit config/placeholder_content.php; het CMS beheert ze nu.',
        'already' => 'al overgenomen, niets gewijzigd.',
        default => 'nog niet overgenomen (de pagina Over Hans of migratie 006 ontbreekt).',
    }, "\n";
}
if ($note !== '') {
    echo "\n", $note, "\n";
}
echo "\nBestaande inhoud is nooit overschreven.\n";
