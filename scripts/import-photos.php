<?php
declare(strict_types=1);

/**
 * Importeert foto's in het portfolio.
 *
 *   php scripts/import-photos.php                     importeren uit content-import/raw/
 *   php scripts/import-photos.php --check             controleert of alles voor de import in orde is
 *   php scripts/import-photos.php --dry-run           alleen tonen wat er zou gebeuren
 *   php scripts/import-photos.php --limit=10          maximaal 10 foto's (om te proberen)
 *   php scripts/import-photos.php --source=/pad/naar/map
 *
 * Zet de foto's in een map per categorie: content-import/raw/architectuur-industrie/,
 * mensen-aan-het-werk/, luchtfotografie/ en vrij-werk/. Een foto die in meerdere mappen staat
 * (zelfde bestand) wordt een keer verwerkt en aan meerdere categorieen gekoppeld.
 * De originelen worden alleen gelezen.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\PhotoImporter;

ini_set('memory_limit', '2048M');
set_time_limit(0);

$options = ['source' => base_path('content-import/raw'), 'limit' => null, 'dry-run' => false, 'check' => false];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--dry-run') {
        $options['dry-run'] = true;
    } elseif ($argument === '--check') {
        $options['check'] = true;
    } elseif (str_starts_with($argument, '--limit=')) {
        $options['limit'] = max(1, (int)substr($argument, 8));
    } elseif (str_starts_with($argument, '--source=')) {
        $options['source'] = substr($argument, 9);
    } else {
        fwrite(STDERR, "Onbekende optie: {$argument}\n");
        exit(1);
    }
}

try {
    $pdo = Database::connection();
    (new Migrator($pdo, Database::driver(), base_path('database/migrations')))->migrate();

    $importer = new PhotoImporter(
        $pdo,
        PhotoImporter::defaultMediaDir(),
        array_values((array)Config::get('languages', ['nl', 'en']))
    );

    if ($options['check']) {
        echo "Controle van de foto-import (PHP ", PHP_VERSION, ")\n";
        $failed = 0;
        foreach ($importer->selfCheck() as $step) {
            echo $step['ok'] ? '  ok      ' : '  MISLUKT ', $step['name'], $step['detail'] !== '' ? ' - ' . $step['detail'] : '', "\n";
            $failed += $step['ok'] ? 0 : 1;
        }
        echo $failed === 0 ? "\nAlles in orde: de import kan draaien.\n" : "\n{$failed} controle(s) mislukt. Los die eerst op.\n";
        exit($failed === 0 ? 0 : 1);
    }

    echo 'Bron: ', $options['source'], "\n";
    if ($options['dry-run']) {
        echo "Proefrun: er wordt niets geschreven.\n";
    }

    $started = microtime(true);
    $result = $importer->import($options['source'], $options['limit'], $options['dry-run'], static function (string $line): void {
        echo $line, "\n";
    });
} catch (Throwable $e) {
    fwrite(STDERR, "\nFout: " . $e->getMessage() . "\n");
    exit(1);
}

printf(
    "\nKlaar in %.1f s. Geimporteerd: %d, bestond al: %d, nieuw aan categorie gekoppeld: %d, mislukt: %d.\n",
    microtime(true) - $started,
    $result['imported'],
    $result['skipped'],
    $result['linked'],
    $result['failed']
);
if ($result['failed'] > 0) {
    echo "\nMislukte foto's:\n";
    foreach ($result['errors'] as $error) {
        echo '  - ', $error, "\n";
    }
}
exit($result['failed'] > 0 ? 1 : 0);
