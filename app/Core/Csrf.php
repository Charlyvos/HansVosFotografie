<?php
declare(strict_types=1);

namespace App\Core;

/** CSRF-bescherming voor de beheeromgeving: een geheim token per sessie, in elk formulier. */
final class Csrf
{
    public const FIELD = '_csrf';

    public static function token(): string
    {
        $token = Session::get('csrf');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            Session::set('csrf', $token);
        }
        return $token;
    }

    /** Nieuw token, bijvoorbeeld na het inloggen. */
    public static function rotate(): void
    {
        Session::set('csrf', bin2hex(random_bytes(32)));
    }

    public static function valid(mixed $submitted): bool
    {
        $token = Session::get('csrf');
        return is_string($token)
            && $token !== ''
            && is_string($submitted)
            && $submitted !== ''
            && hash_equals($token, $submitted);
    }

    /** Verborgen formulierveld. */
    public static function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . e(self::token()) . '">';
    }
}
