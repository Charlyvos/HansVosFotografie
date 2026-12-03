<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

/**
 * Voert SQL-migraties uit (database/migrations/*.sql) en onthoudt welke al gedraaid zijn.
 *
 * Eén SQL-bestand werkt voor SQLite en MySQL. Drie plaatshouders verschillen per driver:
 *   {{PK}}     primaire sleutel met automatische nummering
 *   {{FK}}     kolomtype voor verwijzingen naar die sleutel
 *   {{ENGINE}} tabelopties (alleen MySQL)
 */
final class Migrator
{
    public function __construct(
        private PDO $pdo,
        private string $driver,
        private string $directory,
    ) {
    }

    /** @return list<string> versies die al zijn uitgevoerd */
    public function applied(): array
    {
        $this->ensureTable();
        $rows = $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll();
        return array_map(static fn(array $row): string => (string)$row['version'], $rows);
    }

    /** @return array<string, string> versie => bestandspad van migraties die nog moeten draaien */
    public function pending(): array
    {
        $done = $this->applied();
        $pending = [];
        $files = glob(rtrim($this->directory, '/') . '/*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (!in_array($version, $done, true)) {
                $pending[$version] = $file;
            }
        }
        return $pending;
    }

    /** @return list<string> versies die nu zijn uitgevoerd */
    public function migrate(): array
    {
        $ran = [];
        foreach ($this->pending() as $version => $file) {
            $this->run($version, (string)file_get_contents($file));
            $ran[] = $version;
        }
        return $ran;
    }

    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations ('
            . 'version VARCHAR(190) NOT NULL PRIMARY KEY, '
            . 'applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)'
        );
    }

    private function run(string $version, string $sql): void
    {
        $statements = $this->statements($this->prepare($sql));

        // SQLite kan DDL in een transactie draaien. MySQL niet (impliciete commit).
        $transaction = $this->driver === 'sqlite';
        if ($transaction) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach ($statements as $statement) {
                $this->pdo->exec($statement);
            }
            $insert = $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
            $insert->execute([$version]);
            if ($transaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($transaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function prepare(string $sql): string
    {
        if ($this->driver === 'mysql') {
            $map = [
                '{{PK}}' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                '{{FK}}' => 'INT UNSIGNED',
                '{{ENGINE}}' => ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        } else {
            $map = [
                '{{PK}}' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
                '{{FK}}' => 'INTEGER',
                '{{ENGINE}}' => '',
            ];
        }
        return strtr($sql, $map);
    }

    /** @return list<string> */
    private function statements(string $sql): array
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $sql) ?: [] as $line) {
            if (!str_starts_with(ltrim($line), '--')) {
                $lines[] = $line;
            }
        }
        $parts = preg_split('/;\s*(?:\r?\n|$)/', implode("\n", $lines)) ?: [];
        $statements = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $statements[] = $part;
            }
        }
        return $statements;
    }
}
