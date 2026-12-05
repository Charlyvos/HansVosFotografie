<?php
declare(strict_types=1);

namespace App\Admin;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/** Beheerders aanmaken en controleren. Verwachte fouten zijn een DomainException met een Nederlandse melding. */
final class AdminUsers
{
    /** Kosten van het wachtwoord-hash. Tests zetten dit lager om snel te blijven. */
    public static int $cost = 12;

    public const MIN_PASSWORD = 12;
    /** bcrypt gebruikt alleen de eerste 72 bytes. Langer weigeren we, zodat er niets stilzwijgend wordt afgekapt. */
    public const MAX_PASSWORD_BYTES = 72;

    public static function count(PDO $pdo): int
    {
        return (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /**
     * @return list<string> foutmeldingen; leeg als alles klopt. De gebruikersnaam moet al in kleine letters zijn.
     */
    public static function validate(string $username, string $password, string $repeat): array
    {
        $errors = [];

        if (preg_match('/^[a-z0-9][a-z0-9._-]{2,49}$/', $username) !== 1) {
            $errors[] = 'De gebruikersnaam moet 3 tot 50 tekens lang zijn, met kleine letters, cijfers, punt, streepje of underscore, en beginnen met een letter of cijfer.';
        }

        $length = mb_strlen($password);
        if ($length < self::MIN_PASSWORD) {
            $errors[] = 'Het wachtwoord moet minimaal ' . self::MIN_PASSWORD . ' tekens lang zijn.';
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            $errors[] = 'Het wachtwoord mag hooguit ' . self::MAX_PASSWORD_BYTES . ' bytes lang zijn (ongeveer 72 tekens).';
        }
        if ($username !== '' && $length > 0 && stripos($password, $username) !== false) {
            $errors[] = 'Het wachtwoord mag de gebruikersnaam niet bevatten.';
        }
        if ($length >= self::MIN_PASSWORD && count(array_unique(mb_str_split($password))) < 5) {
            $errors[] = 'Het wachtwoord bevat te weinig verschillende tekens.';
        }
        if ($password !== $repeat) {
            $errors[] = 'De twee wachtwoorden zijn niet gelijk.';
        }

        return $errors;
    }

    /**
     * Maakt een beheerder aan en geeft het id terug.
     *
     * @throws DomainException bij ongeldige invoer, een bestaande gebruikersnaam, of (met $onlyIfEmpty) als er al een beheerder is
     */
    public static function create(PDO $pdo, string $username, string $password, string $displayName = '', bool $onlyIfEmpty = false): int
    {
        $username = strtolower(trim($username));
        $errors = self::validate($username, $password, $password);
        if ($errors !== []) {
            throw new DomainException(implode(' ', $errors));
        }

        $displayName = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $displayName));
        $displayName = mb_substr($displayName, 0, 150);

        $hash = password_hash($password, PASSWORD_DEFAULT, ['cost' => self::$cost]);
        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('Het wachtwoord kan niet worden gehasht.');
        }

        $pdo->beginTransaction();
        try {
            if ($onlyIfEmpty && self::count($pdo) > 0) {
                throw new DomainException('Er bestaat al een beheerder.');
            }
            $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
            $exists->execute([$username]);
            if ((int)$exists->fetchColumn() > 0) {
                throw new DomainException('Deze gebruikersnaam bestaat al.');
            }

            $now = gmdate('Y-m-d H:i:s');
            $insert = $pdo->prepare(
                'INSERT INTO users (username, password_hash, display_name, password_changed_at) VALUES (?, ?, ?, ?)'
            );
            $insert->execute([$username, $hash, $displayName !== '' ? $displayName : null, $now]);
            $id = (int)$pdo->lastInsertId();

            $log = $pdo->prepare('INSERT INTO admin_log (user_id, event, detail, created_at) VALUES (?, ?, ?, ?)');
            $log->execute([$id, 'admin_created', null, $now]);

            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
