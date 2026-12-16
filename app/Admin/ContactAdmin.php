<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\ContactDetails;
use App\Core\Settings;
use PDO;
use Throwable;

/**
 * Beheer van de contactgegevens (e-mailadres, telefoonnummer, adres- of vestigingsgegevens) bij de Contact-pagina in het CMS.
 *
 * - Opslag: de bestaande tabel settings (setting_key 'contact.email', 'contact.phone', 'contact.address'). Geen migratie.
 * - De gegevens gelden voor alle talen. Een leeg veld betekent: dit gegeven staat niet op de website.
 * - Platte tekst, geen HTML: de website escapet alles. Het adres bestaat uit maximaal 6 regels van hooguit 120 tekens.
 * - Bij een fout wordt niets opgeslagen. Opslaan is alles of niets (transactie). Alleen gewijzigde velden worden geschreven.
 */
final class ContactAdmin
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, string> veld => huidige waarde op de website (adres: een regel per regel) */
    public function current(): array
    {
        $out = [];
        foreach (ContactDetails::FIELDS as $field) {
            $out[$field] = ContactDetails::raw($field);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{values: array<string, string>, errors: array<string, string>, old: array<string, string>}
     */
    public function validate(array $post): array
    {
        $posted = is_array($post['contact'] ?? null) ? $post['contact'] : [];
        $values = ['email' => '', 'phone' => '', 'address' => ''];
        $errors = [];
        $old = [];

        // E-mail
        $email = self::text($posted['email'] ?? '', false);
        $old['contact:email'] = $email ?? '';
        if ($email === null) {
            $errors['contact:email'] = 'Vul een geldig e-mailadres in.';
        } elseif ($email !== '' && !ContactDetails::emailValid($email)) {
            $errors['contact:email'] = 'Vul een geldig e-mailadres in, bijvoorbeeld naam@voorbeeld.nl (hooguit ' . ContactDetails::EMAIL_MAX . ' tekens).';
        } else {
            $values['email'] = $email;
        }

        // Telefoon
        $phone = self::text($posted['phone'] ?? '', false);
        $old['contact:phone'] = $phone ?? '';
        if ($phone === null) {
            $errors['contact:phone'] = 'Vul een geldig telefoonnummer in.';
        } elseif ($phone !== '' && !ContactDetails::phoneValid($phone)) {
            $errors['contact:phone'] = 'Vul een telefoonnummer in met alleen cijfers, spaties en de tekens + ( ) - . / (minstens 6 cijfers, hooguit ' . ContactDetails::PHONE_MAX . ' tekens).';
        } else {
            $values['phone'] = $phone;
        }

        // Adres: een regel per regel
        $raw = $posted['address'] ?? '';
        $old['contact:address'] = is_string($raw) ? trim(str_replace(["\r\n", "\r"], "\n", $raw)) : '';
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            $errors['contact:address'] = 'Vul een geldig adres in.';
        } else {
            $clean = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/', '', str_replace(["\r\n", "\r"], "\n", $raw));
            $lines = [];
            foreach (explode("\n", $clean) as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
            $problem = '';
            if (count($lines) > ContactDetails::ADDRESS_LINES) {
                $problem = 'Het adres mag hooguit ' . ContactDetails::ADDRESS_LINES . ' regels bevatten.';
            }
            foreach ($lines as $line) {
                if (mb_strlen($line) > ContactDetails::ADDRESS_LINE_MAX) {
                    $problem = 'Een adresregel mag hooguit ' . ContactDetails::ADDRESS_LINE_MAX . ' tekens bevatten.';
                } elseif (str_contains($line, '|')) {
                    $problem = 'Gebruik in het adres geen |-teken. Zet elk onderdeel op een eigen regel.';
                }
            }
            if ($problem !== '') {
                $errors['contact:address'] = $problem;
            } else {
                $values['address'] = implode("\n", $lines);
            }
        }

        return ['values' => $values, 'errors' => $errors, 'old' => $old];
    }

    /**
     * Slaat de gegevens op. Alleen gewijzigde velden worden geschreven.
     *
     * @param array<string, string> $values veld => waarde (leeg = geen gegeven)
     * @return int aantal gewijzigde velden
     */
    public function save(array $values): int
    {
        $changed = 0;
        $this->pdo->beginTransaction();
        try {
            foreach (ContactDetails::FIELDS as $field) {
                // Het formulier toont de huidige waarde (CMS of configuratie): wat hier binnenkomt is dus de bewuste keuze, ook als het leeg is.
                $value = (string)($values[$field] ?? '');
                if (Settings::put($this->pdo, ContactDetails::PREFIX . $field, $value)) {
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
        ContactDetails::reset();
        return $changed;
    }

    /** Een regel tekst: stuurtekens worden een spatie. Null als het geen tekst is of geen geldige UTF-8. */
    private static function text(mixed $raw, bool $multiline): ?string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
    }
}
