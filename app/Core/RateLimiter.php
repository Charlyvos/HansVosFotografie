<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

/** Beperkt het aantal acties per IP-adres, met de tabel login_attempts. Faalt open als de database niet werkt. */
final class RateLimiter
{
    public static function tooMany(string $scope, int $max, int $seconds, ?PDO $pdo = null): bool
    {
        try {
            $pdo ??= Database::connection();
            $statement = $pdo->prepare(
                'SELECT COUNT(*) FROM login_attempts WHERE scope = ? AND ip_hash = ? AND attempted_at >= ?'
            );
            $statement->execute([$scope, Security::ipHash(), gmdate('Y-m-d H:i:s', time() - $seconds)]);
            return (int)$statement->fetchColumn() >= $max;
        } catch (Throwable) {
            return false;
        }
    }

    public static function hit(string $scope, ?PDO $pdo = null): void
    {
        try {
            $pdo ??= Database::connection();
            $insert = $pdo->prepare('INSERT INTO login_attempts (scope, ip_hash, attempted_at) VALUES (?, ?, ?)');
            $insert->execute([$scope, Security::ipHash(), gmdate('Y-m-d H:i:s')]);

            $cleanup = $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?');
            $cleanup->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
        } catch (Throwable) {
            // Niet kritiek.
        }
    }
}
