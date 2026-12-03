<?php
declare(strict_types=1);

/**
 * Voert openstaande databasemigraties uit.
 *   php scripts/migrate.php            uitvoeren
 *   php scripts/migrate.php --status   alleen tonen wat er speelt
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Migrator;

$pdo = Database::connection();
$migrator = new Migrator($pdo, Database::driver(), base_path('database/migrations'));

echo 'Database: ', Database::driver(), "\n";

if (in_array('--status', $argv, true)) {
    echo 'Uitgevoerd: ', implode(', ', $migrator->applied()) ?: '(geen)', "\n";
    echo 'Openstaand: ', implode(', ', array_keys($migrator->pending())) ?: '(geen)', "\n";
    exit(0);
}

$ran = $migrator->migrate();
echo $ran === [] ? "Database is up-to-date.\n" : 'Uitgevoerd: ' . implode(', ', $ran) . "\n";
