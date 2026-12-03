<?php
declare(strict_types=1);

namespace App\Core;

/** Formuliertokens en hulpmiddelen zonder sessies. */
final class Security
{
    private static ?string $secret = null;

    /** Geheime sleutel: uit de configuratie, anders uit storage/app.key (wordt aangemaakt). */
    public static function secret(): string
    {
        if (self::$secret !== null) {
            return self::$secret;
        }

        $configured = (string)Config::get('app.secret', '');
        if (strlen($configured) >= 16) {
            return self::$secret = $configured;
        }

        $file = base_path('storage/app.key');
        if (is_file($file)) {
            $stored = trim((string)@file_get_contents($file));
            if (strlen($stored) >= 32) {
                return self::$secret = $stored;
            }
        }

        $generated = bin2hex(random_bytes(32));
        $directory = dirname($file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
        if (@file_put_contents($file, $generated, LOCK_EX) !== false) {
            @chmod($file, 0600);
            return self::$secret = $generated;
        }

        error_log('storage/app.key kan niet worden geschreven; terugval op een afgeleide sleutel.');
        return self::$secret = hash('sha256', ROOT_PATH . '|' . php_uname('n'));
    }

    public static function formToken(): string
    {
        $time = (string)time();
        return $time . '.' . hash_hmac('sha256', 'form|' . $time, self::secret());
    }

    /** Een token is geldig als het echt is, minstens $minAge en hooguit $maxAge seconden oud. */
    public static function validToken(string $token, int $minAge = 3, int $maxAge = 14400): bool
    {
        if (!preg_match('/^(\d{9,12})\.([a-f0-9]{64})$/', $token, $m)) {
            return false;
        }
        $expected = hash_hmac('sha256', 'form|' . $m[1], self::secret());
        if (!hash_equals($expected, $m[2])) {
            return false;
        }
        $age = time() - (int)$m[1];
        return $age >= $minAge && $age <= $maxAge;
    }

    /** Anonieme vingerafdruk van het IP-adres (alleen voor het beperken van aantallen). */
    public static function ipHash(): string
    {
        return hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), self::secret());
    }
}
