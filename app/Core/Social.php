<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

/**
 * De socialmedia-links van de website (contactpagina en footer).
 *
 * - Bron: de bestaande tabel settings (setting_key 'social.youtube', 'social.instagram'), beheerd via het
 *   CMS (zie App\Admin\SocialAdmin). Staat er voor een platform een rij, dan geldt die, ook als hij leeg is (bewust gewist).
 *   Staat er geen rij, dan geldt de configuratie (social.* in config), zoals voor het CMS.
 * - Alleen daadwerkelijk ingevulde, bruikbare links tellen: een https-adres. Niets anders komt op de website.
 * - Alleen lezen. Schrijven gebeurt in App\Admin\SocialAdmin.
 */
final class Social
{
    public const PREFIX = 'social.';
    public const MAX = 255;

    /** Platform => weergavenaam. Voor elk platform bestaat een icoon (zie icon() in app/helpers.php). */
    public const PLATFORMS = [
        'youtube' => 'YouTube',
        'instagram' => 'Instagram',
    ];

    /** @var array<string, string>|null platform => opgeslagen waarde (alleen platforms met een rij) */
    private static ?array $stored = null;

    public static function reset(): void
    {
        self::$stored = null;
    }

    /** Is dit een bruikbare link? Een https-adres met een host, zonder spaties of stuurtekens, niet te lang. */
    public static function usable(string $url): bool
    {
        return $url !== ''
            && strlen($url) <= self::MAX
            && str_starts_with($url, 'https://')
            && preg_match('/^[\x21-\x7e]+$/', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_string(parse_url($url, PHP_URL_HOST))
            && parse_url($url, PHP_URL_HOST) !== '';
    }

    /** De link van een platform zoals de website hem gebruikt (leeg als er geen is). Niet gecontroleerd op bruikbaarheid. */
    public static function url(string $platform): string
    {
        if (!isset(self::PLATFORMS[$platform])) {
            return '';
        }
        $stored = self::stored();
        if (array_key_exists($platform, $stored)) {
            return $stored[$platform];
        }
        return trim((string)Config::get(self::PREFIX . $platform, ''));
    }

    /** @return list<array{key: string, name: string, url: string}> alleen platforms met een bruikbare link, op vaste volgorde */
    public static function links(): array
    {
        $links = [];
        foreach (self::PLATFORMS as $key => $name) {
            $url = self::url($key);
            if (self::usable($url)) {
                $links[] = ['key' => $key, 'name' => $name, 'url' => $url];
            }
        }
        return $links;
    }

    /** @return array<string, string> */
    private static function stored(): array
    {
        if (self::$stored !== null) {
            return self::$stored;
        }
        $out = [];
        try {
            $keys = array_map(static fn(string $platform): string => self::PREFIX . $platform, array_keys(self::PLATFORMS));
            $statement = Content::pdo()->prepare(
                'SELECT setting_key, setting_value FROM settings WHERE setting_key IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')'
            );
            $statement->execute($keys);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $platform = substr((string)$row['setting_key'], strlen(self::PREFIX));
                if (isset(self::PLATFORMS[$platform])) {
                    $out[$platform] = trim((string)($row['setting_value'] ?? ''));
                }
            }
        } catch (Throwable) {
            // Geen database of tabel: dan geldt de configuratie.
            $out = [];
        }
        return self::$stored = $out;
    }
}
