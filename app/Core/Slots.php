<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Testfoto's tijdens het ontwerp. Staat er een bestand public/assets/img/slots/{naam}.jpg
 * (of .webp, .jpeg, .png), dan wordt die foto getoond. Anders verschijnt een placeholder.
 * Dit is tijdelijk: later komen de foto's uit de database.
 */
final class Slots
{
    private const EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    /** @return array{src: string, width: int|null, height: int|null}|null */
    public static function find(string $slot): ?array
    {
        if (!preg_match('/^[a-z0-9-]+$/', $slot)) {
            return null;
        }
        foreach (self::EXTENSIONS as $ext) {
            $relative = 'assets/img/slots/' . $slot . '.' . $ext;
            $file = base_path('public/' . $relative);
            if (is_file($file)) {
                $size = @getimagesize($file);
                return [
                    'src' => '/' . $relative . '?v=' . (string)filemtime($file),
                    'width' => is_array($size) ? (int)$size[0] : null,
                    'height' => is_array($size) ? (int)$size[1] : null,
                ];
            }
        }
        return null;
    }
}
