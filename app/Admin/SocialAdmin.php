<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Social;
use PDO;
use Throwable;

/**
 * Beheer van de socialmedia-links (staan bij de Contact-pagina in het CMS).
 *
 * - Opslag: de bestaande tabel settings (setting_key 'social.{platform}'). Geen nieuwe tabel en geen migratie.
 * - De links zijn voor alle talen gelijk. Een leeg veld betekent: geen link voor dit platform (er staat dan geen icoon op de website).
 * - Een link moet een volledig https-adres zijn (Social::usable). Bij een fout wordt niets opgeslagen.
 * - Alleen de platforms uit Social::PLATFORMS worden opgeslagen; onbekende velden in het formulier worden genegeerd.
 * - Alle SQL is vaste tekst met prepared statements, standaard-SQL (SQLite en MySQL). Opslaan is alles of niets (transactie).
 */
final class SocialAdmin
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, string> platform => huidige waarde op de website (leeg als er geen is) */
    public function current(): array
    {
        $out = [];
        foreach (array_keys(Social::PLATFORMS) as $platform) {
            $out[$platform] = Social::url($platform);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{values: array<string, string>, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(array $post): array
    {
        $posted = is_array($post['social'] ?? null) ? $post['social'] : [];
        $values = [];
        $errors = [];
        $old = [];
        foreach (Social::PLATFORMS as $platform => $name) {
            $raw = $posted[$platform] ?? '';
            $url = is_string($raw) ? trim($raw) : '';
            $old['social:' . $platform] = $url;
            $values[$platform] = $url;
            if (!is_string($raw)) {
                $errors['social:' . $platform] = 'Vul een geldig webadres in.';
            } elseif ($url !== '' && !Social::usable($url)) {
                $errors['social:' . $platform] = 'Vul het volledige webadres in, beginnend met https:// (bijvoorbeeld https://www.instagram.com/gebruikersnaam).';
            }
        }
        return ['values' => $values, 'errors' => $errors, 'old' => $old];
    }

    /**
     * Slaat de links op. Alleen gewijzigde platforms worden geschreven.
     *
     * @param array<string, string> $values platform => link (leeg = geen link)
     * @return int aantal gewijzigde platforms
     */
    public function save(array $values): int
    {
        $changed = 0;
        $now = gmdate('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            foreach (array_keys(Social::PLATFORMS) as $platform) {
                $url = $values[$platform] ?? '';
                $key = Social::PREFIX . $platform;

                $statement = $this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
                $statement->execute([$key]);
                $existing = $statement->fetchColumn();

                if ($existing === false) {
                    $insert = $this->pdo->prepare('INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
                    $insert->execute([$key, $url, $now]);
                    $changed++;
                } elseif ((string)$existing !== $url) {
                    $update = $this->pdo->prepare('UPDATE settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?');
                    $update->execute([$url, $now, $key]);
                    $changed++;
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        Social::reset();
        return $changed;
    }
}
