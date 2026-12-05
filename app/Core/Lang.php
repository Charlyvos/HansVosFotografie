<?php
declare(strict_types=1);

namespace App\Core;

final class Lang
{
    private static string $current = 'nl';

    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    public static function setCurrent(string $lang): void
    {
        self::$current = $lang;
    }

    public static function current(): string
    {
        return self::$current;
    }

    /**
     * Vertaling met puntnotatie. Eerst de bewerkbare inhoud uit de database (zie Content), daarna het taalbestand.
     * Ontbreekt de sleutel overal, dan komt de sleutel zelf terug.
     */
    public static function get(string $key, ?string $lang = null): string
    {
        $lang ??= self::$current;

        $override = Content::override($key, $lang);
        if ($override !== null) {
            return $override;
        }

        $messages = self::load($lang);
        $value = $messages;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $key;
            }
            $value = $value[$part];
        }
        return is_string($value) ? $value : $key;
    }

    /** @return array<string, mixed> */
    private static function load(string $lang): array
    {
        if (!preg_match('/^[a-z]{2}$/', $lang)) {
            return [];
        }
        if (!isset(self::$cache[$lang])) {
            $file = base_path('lang/' . $lang . '.php');
            self::$cache[$lang] = is_file($file) ? (array)require $file : [];
        }
        return self::$cache[$lang];
    }
}
