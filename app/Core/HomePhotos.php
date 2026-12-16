<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * De vier handmatig gekozen portfoliofoto's op de homepage.
 *
 * - Opslag: de bestaande tabel settings, een rij per positie: setting_key 'home.photo.1' tot en met 'home.photo.4',
 *   setting_value = photos.id uit de bestaande mediabibliotheek. Geen nieuwe tabel en geen migratie.
 * - De positie is de volgorde op de homepage. Een positie zonder rij is leeg.
 * - Onafhankelijk van portfoliocategorieen: een lege of verborgen categorie heeft hier geen invloed op.
 * - Alleen lezen. Schrijven gebeurt in App\Admin\HomePhotoAdmin. Het tonen op de website doet App\Models\Portfolio::selection(),
 *   dat gearchiveerde of onbruikbare foto's overslaat (nooit een kapotte afbeelding).
 */
final class HomePhotos
{
    public const COUNT = 4;
    public const PREFIX = 'home.photo.';

    public static function key(int $position): string
    {
        return self::PREFIX . $position;
    }

    public static function isPosition(int $position): bool
    {
        return $position >= 1 && $position <= self::COUNT;
    }

    /**
     * @return array<int, int> positie => foto-id, alleen posities met een geldig id, op positie
     */
    public static function ids(PDO $pdo): array
    {
        $keys = [];
        for ($position = 1; $position <= self::COUNT; $position++) {
            $keys[] = self::key($position);
        }
        $stored = Settings::read($pdo, $keys);
        $out = [];
        for ($position = 1; $position <= self::COUNT; $position++) {
            $raw = $stored[self::key($position)] ?? '';
            if (preg_match('/^[1-9][0-9]{0,9}$/', $raw) === 1) {
                $out[$position] = (int)$raw;
            }
        }
        return $out;
    }
}
