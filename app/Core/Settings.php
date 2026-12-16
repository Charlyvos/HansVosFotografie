<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Kleine hulp voor de bestaande tabel settings (setting_key, setting_value, updated_at). Geen nieuwe tabel.
 * Lezen geeft alleen sleutels die er echt zijn; schrijven gebeurt met prepared statements en alleen als de waarde echt anders is.
 */
final class Settings
{
    /**
     * @param list<string> $keys
     * @return array<string, string> sleutel => waarde (alleen bestaande rijen)
     */
    public static function read(PDO $pdo, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $statement = $pdo->prepare(
            'SELECT setting_key, setting_value FROM settings WHERE setting_key IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')'
        );
        $statement->execute(array_values($keys));
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string)$row['setting_key']] = trim((string)($row['setting_value'] ?? ''));
        }
        return $out;
    }

    /** Schrijft een waarde. @return bool true als er iets is gewijzigd of toegevoegd */
    public static function put(PDO $pdo, string $key, string $value): bool
    {
        $statement = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $statement->execute([$key]);
        $existing = $statement->fetchColumn();
        $now = gmdate('Y-m-d H:i:s');
        if ($existing === false) {
            $pdo->prepare('INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)')->execute([$key, $value, $now]);
            return true;
        }
        if ((string)$existing !== $value) {
            $pdo->prepare('UPDATE settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?')->execute([$value, $now, $key]);
            return true;
        }
        return false;
    }

    /** Verwijdert een rij. @return bool true als hij er was */
    public static function forget(PDO $pdo, string $key): bool
    {
        $statement = $pdo->prepare('DELETE FROM settings WHERE setting_key = ?');
        $statement->execute([$key]);
        return $statement->rowCount() > 0;
    }
}
