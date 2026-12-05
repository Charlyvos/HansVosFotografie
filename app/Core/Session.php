<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Sessies voor de beheeromgeving (/beheer). De publieke site gebruikt geen sessies.
 *
 * - Eigen sessiemap buiten de publieke map (storage/sessions).
 * - Cookie: HttpOnly, SameSite=Strict, Secure zodra de site via https wordt bezocht, alleen onder /beheer.
 * - Strikte modus: een onbekend sessie-ID van een bezoeker wordt nooit overgenomen.
 * - Verloopt na 2 uur inactiviteit of na 12 uur in totaal.
 *
 * In tests kan met useMemory() een sessie in het geheugen worden gebruikt.
 */
final class Session
{
    public const IDLE = 7200;
    public const ABSOLUTE = 43200;
    public const NAME = 'hvbeheer';

    private static bool $started = false;
    private static bool $memory = false;
    /** @var array<string, mixed> */
    private static array $data = [];
    private static int $regenerations = 0;

    /** Alleen voor tests: sessiegegevens in het geheugen, zonder cookies of bestanden. */
    public static function useMemory(): void
    {
        self::$memory = true;
        self::$started = true;
        self::$data = [];
        self::$regenerations = 0;
    }

    /** Aantal keer dat het sessie-ID is vernieuwd (alleen zinvol in geheugenmodus). */
    public static function regenerations(): int
    {
        return self::$regenerations;
    }

    /** @return array{lifetime: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string} */
    public static function cookieOptions(bool $https): array
    {
        return [
            'lifetime' => 0,
            'path' => '/beheer',
            'domain' => '',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }

    public static function start(): void
    {
        if (self::$started) {
            return;
        }

        $directory = base_path('storage/sessions');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Sessiemap kan niet worden aangemaakt: ' . $directory);
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('Sessiemap is niet beschrijfbaar: ' . $directory);
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_cookies', '1');
        ini_set('session.gc_maxlifetime', (string)self::ABSOLUTE);
        session_name(self::NAME);
        session_save_path($directory);
        session_cache_limiter('');
        session_set_cookie_params(self::cookieOptions(self::https()));

        if (!session_start()) {
            throw new RuntimeException('De sessie kan niet worden gestart.');
        }
        self::$started = true;

        if (random_int(1, 100) === 1) {
            self::cleanup($directory);
        }
        if (self::enforceLifetime(time())) {
            session_regenerate_id(true);
        }
    }

    /**
     * Wist de sessie als die te lang stil heeft gelegen of te oud is, en verlengt anders de inactiviteitstijd.
     * Geeft true terug als de sessie is gewist.
     */
    public static function enforceLifetime(int $now): bool
    {
        $store = &self::store();
        $created = $store['created'] ?? null;
        $last = $store['last'] ?? null;

        if (!is_int($created) || !is_int($last)) {
            return false;
        }
        if ($now - $last > self::IDLE || $now - $created > self::ABSOLUTE) {
            $store = [];
            return true;
        }
        $store['last'] = $now;
        return false;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $store = &self::store();
        return array_key_exists($key, $store) ? $store[$key] : $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $store = &self::store();
        $store[$key] = $value;
    }

    public static function forget(string $key): void
    {
        $store = &self::store();
        unset($store[$key]);
    }

    /** Leest een waarde en verwijdert die meteen (voor eenmalige meldingen). */
    public static function pull(string $key, mixed $default = null): mixed
    {
        $value = self::get($key, $default);
        self::forget($key);
        return $value;
    }

    /** Nieuw sessie-ID met behoud van de gegevens. Altijd doen bij inloggen (tegen session fixation). */
    public static function regenerate(): void
    {
        if (self::$memory) {
            self::$regenerations++;
            return;
        }
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Het sessie-ID kan niet worden vernieuwd.');
        }
    }

    /** Wist alle gegevens en geeft een nieuw sessie-ID. */
    public static function destroy(): void
    {
        $store = &self::store();
        $store = [];
        self::regenerate();
    }

    private static function https(): bool
    {
        $direct = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $proxy = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        return $direct || $proxy;
    }

    /** Ruimt oude sessiebestanden op (niet elke hosting doet dat zelf). */
    private static function cleanup(string $directory): void
    {
        foreach (glob($directory . '/sess_*') ?: [] as $file) {
            if (is_file($file) && (int)filemtime($file) < time() - self::ABSOLUTE) {
                @unlink($file);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function &store(): array
    {
        if (self::$memory) {
            return self::$data;
        }
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        return $_SESSION;
    }
}
