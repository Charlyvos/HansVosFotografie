<?php
declare(strict_types=1);

namespace App\Core;

final class Config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    public static function load(string $directory): void
    {
        /** @var array<string, mixed> $items */
        $items = require $directory . '/config.php';

        $local = $directory . '/config.local.php';
        if (is_file($local)) {
            /** @var array<string, mixed> $override */
            $override = require $local;
            $items = array_replace_recursive($items, $override);
        }

        self::$items = $items;
    }

    /** Vervangt de volledige configuratie (voor tests). */
    public static function set(array $items): void
    {
        self::$items = $items;
    }

    /** Voegt waarden samen met de bestaande configuratie (voor tests). */
    public static function merge(array $items): void
    {
        self::$items = array_replace_recursive(self::$items, $items);
    }

    /** Waarde ophalen met puntnotatie, bijvoorbeeld db.sqlite.path. */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$items;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
