<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Csrf;
use App\Core\RateLimiter;
use App\Core\Security;
use App\Core\Session;
use PDO;
use Throwable;

/**
 * Inloggen, uitloggen en de ingelogde beheerder.
 *
 * - Wachtwoorden worden alleen met password_verify gecontroleerd.
 * - Een onbekende gebruiker kost evenveel tijd als een bekende en geeft dezelfde melding.
 * - Maximaal 5 mislukte pogingen per 15 minuten per IP-adres (anoniem opgeslagen).
 * - Bij het inloggen krijgt de sessie een nieuw ID en een nieuw CSRF-token.
 */
final class Auth
{
    public const SCOPE = 'admin-login';
    public const MAX_ATTEMPTS = 5;
    public const WINDOW = 900;

    private static ?string $dummyHash = null;

    /** @var array{id: int, username: string, name: string}|null */
    private ?array $cached = null;
    private bool $resolved = false;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{id: int, username: string, name: string}|null */
    public function user(): ?array
    {
        if ($this->resolved) {
            return $this->cached;
        }
        $this->resolved = true;
        $this->cached = null;

        $id = Session::get('uid');
        if (!is_int($id)) {
            return null;
        }

        $statement = $this->pdo->prepare('SELECT id, username, display_name FROM users WHERE id = ? AND is_active = 1');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            // Gebruiker bestaat niet meer of is uitgezet: de sessie telt niet meer.
            Session::destroy();
            return null;
        }

        $name = trim((string)($row['display_name'] ?? ''));
        $this->cached = [
            'id' => (int)$row['id'],
            'username' => (string)$row['username'],
            'name' => $name !== '' ? $name : (string)$row['username'],
        ];
        return $this->cached;
    }

    /** @return array{ok: bool, error: string|null} error is 'rate' of 'invalid' */
    public function attempt(string $username, string $password): array
    {
        $this->resolved = false;

        if (RateLimiter::tooMany(self::SCOPE, self::MAX_ATTEMPTS, self::WINDOW, $this->pdo)) {
            return ['ok' => false, 'error' => 'rate'];
        }

        $username = strtolower(trim($username));
        $row = null;
        if ($username !== '' && strlen($username) <= 50 && strlen($password) <= 1000) {
            $statement = $this->pdo->prepare('SELECT id, password_hash FROM users WHERE username = ? AND is_active = 1');
            $statement->execute([$username]);
            $found = $statement->fetch();
            $row = is_array($found) ? $found : null;
        }

        $hash = $row !== null ? (string)$row['password_hash'] : self::dummyHash();
        $verified = password_verify($password, $hash);

        if ($row === null || !$verified) {
            RateLimiter::hit(self::SCOPE, $this->pdo);
            $this->log(null, 'login_failed');
            return ['ok' => false, 'error' => 'invalid'];
        }

        $id = (int)$row['id'];

        if (password_needs_rehash($hash, PASSWORD_DEFAULT, ['cost' => AdminUsers::$cost])) {
            $newHash = password_hash($password, PASSWORD_DEFAULT, ['cost' => AdminUsers::$cost]);
            if (is_string($newHash)) {
                $update = $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $update->execute([$newHash, $id]);
            }
        }
        $seen = $this->pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
        $seen->execute([gmdate('Y-m-d H:i:s'), $id]);

        Session::regenerate();
        $now = time();
        Session::set('uid', $id);
        Session::set('created', $now);
        Session::set('last', $now);
        Csrf::rotate();

        $this->log($id, 'login');
        return ['ok' => true, 'error' => null];
    }

    public function logout(): void
    {
        $user = $this->user();
        if ($user !== null) {
            $this->log($user['id'], 'logout');
        }
        Session::destroy();
        $this->resolved = false;
        $this->cached = null;
    }

    private static function dummyHash(): string
    {
        if (self::$dummyHash === null) {
            self::$dummyHash = (string)password_hash('dummy-' . bin2hex(random_bytes(8)), PASSWORD_DEFAULT, ['cost' => AdminUsers::$cost]);
        }
        return self::$dummyHash;
    }

    /** Legt een gebeurtenis vast. Slaat nooit wachtwoorden of ingevoerde gebruikersnamen op. */
    private function log(?int $userId, string $event): void
    {
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO admin_log (user_id, event, detail, ip_hash, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([$userId, $event, null, Security::ipHash(), gmdate('Y-m-d H:i:s')]);
        } catch (Throwable) {
            // Het logboek mag het inloggen nooit blokkeren.
        }
    }
}
