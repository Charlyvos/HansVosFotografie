<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use Throwable;

/** Redirects uit de database (door Hans te beheren in het CMS). */
final class Redirect
{
    /** @return array{new_path: string, status_code: int}|null */
    public static function find(string $path): ?array
    {
        $trimmed = rtrim($path, '/');
        $variants = array_values(array_unique([$path, $trimmed, $trimmed . '/']));

        try {
            $pdo = Database::connection();
            $placeholders = implode(',', array_fill(0, count($variants), '?'));
            $statement = $pdo->prepare(
                "SELECT new_path, status_code FROM redirects WHERE old_path IN ({$placeholders}) LIMIT 1"
            );
            $statement->execute($variants);
            $row = $statement->fetch();
        } catch (Throwable) {
            // Database of tabel ontbreekt: gewoon een 404 laten volgen.
            return null;
        }

        if (!is_array($row)) {
            return null;
        }

        $newPath = (string)$row['new_path'];
        // Alleen eigen paden of absolute http(s)-adressen, geen '//host'.
        if (!preg_match('#^(/(?!/)|https?://)#', $newPath)) {
            return null;
        }

        return ['new_path' => $newPath, 'status_code' => (int)$row['status_code']];
    }
}
