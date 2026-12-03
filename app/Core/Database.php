<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * PDO-verbinding. SQLite is de standaard, MySQL is voorbereid voor later.
 * De rest van de code gebruikt alleen PDO met standaard-SQL.
 */
final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection === null) {
            self::$connection = self::connect((array)Config::get('db', []));
        }
        return self::$connection;
    }

    public static function driver(): string
    {
        return (string)Config::get('db.driver', 'sqlite');
    }

    /** Maakt een nieuwe verbinding op basis van een db-configuratie. */
    public static function connect(array $config): PDO
    {
        $driver = (string)($config['driver'] ?? 'sqlite');

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        if ($driver === 'sqlite') {
            $path = (string)($config['sqlite']['path'] ?? 'storage/database/hansvos.sqlite');
            if ($path !== ':memory:') {
                if ($path === '' || $path[0] !== '/') {
                    $path = base_path($path);
                }
                $directory = dirname($path);
                if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new RuntimeException("Databasemap kan niet worden aangemaakt: {$directory}");
                }
                if (!is_writable($directory)) {
                    throw new RuntimeException("Databasemap is niet beschrijfbaar: {$directory}");
                }
            }

            $pdo = new PDO('sqlite:' . $path, null, null, $options);
            // Standaard staan foreign keys in SQLite uit. Per verbinding inschakelen.
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            return $pdo;
        }

        if ($driver === 'mysql') {
            $m = (array)($config['mysql'] ?? []);
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                (string)($m['host'] ?? 'localhost'),
                (int)($m['port'] ?? 3306),
                (string)($m['name'] ?? ''),
                (string)($m['charset'] ?? 'utf8mb4')
            );
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
            return new PDO($dsn, (string)($m['user'] ?? ''), (string)($m['password'] ?? ''), $options);
        }

        throw new InvalidArgumentException("Onbekende databasedriver: {$driver}");
    }
}
