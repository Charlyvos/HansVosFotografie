<?php
declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * De contactgegevens op de contactpagina: e-mailadres, telefoonnummer en adres- of vestigingsgegevens.
 *
 * - Bron: de bestaande tabel settings (setting_key 'contact.email', 'contact.phone', 'contact.address'), beheerd via het
 *   CMS (zie App\Admin\ContactAdmin). Staat er voor een gegeven een rij, dan geldt die, ook als hij leeg is (bewust gewist).
 *   Staat er geen rij, dan geldt de configuratie (contact.* in config), zoals voor het CMS. Bestaande gegevens verdwijnen dus niet.
 * - De gegevens zijn voor alle talen gelijk; de labels (E-mail, Telefoon, Adres) komen uit de taalbestanden.
 * - Het adres bestaat uit regels. In de configuratie staan ze gescheiden door een |, in het CMS elk op een eigen regel.
 * - Alleen lezen. Schrijven gebeurt in App\Admin\ContactAdmin.
 */
final class ContactDetails
{
    public const PREFIX = 'contact.';
    public const FIELDS = ['email', 'phone', 'address'];
    public const EMAIL_MAX = 190;
    public const PHONE_MAX = 40;
    public const ADDRESS_LINES = 6;
    public const ADDRESS_LINE_MAX = 120;

    /** @var array<string, string>|null veld => opgeslagen waarde (alleen velden met een rij) */
    private static ?array $stored = null;

    public static function reset(): void
    {
        self::$stored = null;
    }

    /** Is dit een bruikbaar e-mailadres? */
    public static function emailValid(string $email): bool
    {
        return $email !== '' && strlen($email) <= self::EMAIL_MAX && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Is dit een bruikbaar telefoonnummer? Cijfers met spaties en + ( ) - . /, minstens 6 cijfers, hooguit 40 tekens. Alleen bij opslaan in het CMS. */
    public static function phoneValid(string $phone): bool
    {
        return preg_match('/^[0-9+()\/. -]{6,' . self::PHONE_MAX . '}$/', $phone) === 1 && strlen((string)preg_replace('/[^0-9]/', '', $phone)) >= 6;
    }

    /** De ruwe waarde van een veld zoals de website hem gebruikt (adres: regels gescheiden door een regeleinde). */
    public static function raw(string $field): string
    {
        if (!in_array($field, self::FIELDS, true)) {
            return '';
        }
        $stored = self::stored();
        if (array_key_exists($field, $stored)) {
            return $stored[$field];
        }
        $value = trim((string)Config::get(self::PREFIX . $field, ''));
        return $field === 'address' ? implode("\n", self::lines($value)) : $value;
    }

    /** @return list<string> de regels van een adres (gescheiden door regeleinden of |), zonder lege regels */
    public static function lines(string $address): array
    {
        $parts = preg_split('/[\r\n|]+/', $address) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn(string $line): bool => $line !== ''));
    }

    /** @return array{email: string, phone: string, address: list<string>} wat de website toont; een ongeldig e-mailadres telt als leeg */
    public static function current(): array
    {
        $email = self::raw('email');
        $phone = self::raw('phone');
        return [
            'email' => self::emailValid($email) ? $email : '',
            'phone' => $phone,
            'address' => self::lines(self::raw('address')),
        ];
    }

    /** @return array<string, string> */
    private static function stored(): array
    {
        if (self::$stored !== null) {
            return self::$stored;
        }
        $out = [];
        try {
            $keys = array_map(static fn(string $field): string => self::PREFIX . $field, self::FIELDS);
            foreach (Settings::read(Content::pdo(), $keys) as $key => $value) {
                $out[substr($key, strlen(self::PREFIX))] = $value;
            }
        } catch (Throwable) {
            // Geen database of tabel: dan geldt de configuratie.
            $out = [];
        }
        return self::$stored = $out;
    }
}
