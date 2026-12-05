<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Core\View;
use DomainException;
use PDO;

/**
 * Routes van de beheeromgeving onder /beheer/:
 *   /beheer/             dashboard (alleen ingelogd; in mijlpaal 1 nog een eenvoudige welkomstpagina)
 *   /beheer/inloggen/    inlogformulier
 *   /beheer/uitloggen/   uitloggen (alleen POST, met CSRF-token)
 *   /beheer/installatie/ eerste beheerder aanmaken (alleen zolang er geen beheerder is en een installatiecode is ingesteld)
 *
 * De publieke router weet niets van deze routes; App::run stuurt alles onder /beheer hierheen.
 */
final class AdminController
{
    public const BASE = '/beheer/';
    public const SETUP_CODE_MIN = 24;

    private const HEADERS = [
        'Cache-Control: no-store',
        'X-Robots-Tag: noindex, nofollow',
        'X-Frame-Options: DENY',
        "Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    ];

    private Auth $auth;

    public function __construct(private PDO $pdo)
    {
        $this->auth = new Auth($pdo);
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @return array{status: int, headers: list<string>, body?: string, location?: string}
     */
    public function handle(string $method, string $path, array $get, array $post): array
    {
        Session::start();

        $method = strtoupper($method);
        if ($method === 'HEAD') {
            $method = 'GET';
        }
        if ($method !== 'GET' && $method !== 'POST') {
            return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.');
        }

        $path = (string)preg_replace('#/{2,}#', '/', $path);
        if ($path === '/beheer') {
            return $this->redirect(301, self::BASE);
        }
        if (!str_starts_with($path, self::BASE)) {
            return $this->notFound();
        }
        if (!str_ends_with($path, '/')) {
            return $this->redirect(301, $path . '/');
        }

        $route = trim(substr($path, strlen(self::BASE)), '/');

        return match ($route) {
            '' => $this->dashboard($method),
            'inloggen' => $this->login($method, $post),
            'uitloggen' => $this->logout($method, $post),
            'installatie' => $this->setup($method, $post),
            default => $this->notFound(),
        };
    }

    // ------------------------------------------------------------------ pagina's

    private function dashboard(string $method): array
    {
        if ($method !== 'GET') {
            return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.');
        }
        if ($this->auth->user() === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }
        return $this->page('dashboard', ['title' => 'Beheer']);
    }

    /** @param array<string, mixed> $post */
    private function login(string $method, array $post): array
    {
        if ($this->auth->user() !== null) {
            return $this->redirect(302, self::BASE);
        }

        $values = ['username' => ''];

        if ($method === 'POST') {
            $values['username'] = $this->line(self::str($post, 'username'));

            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->loginPage($values, 'Het formulier is verlopen. Probeer het opnieuw.', 422);
            }

            $result = $this->auth->attempt($values['username'], self::str($post, 'password'));
            if ($result['ok']) {
                return $this->redirect(303, self::BASE);
            }
            if ($result['error'] === 'rate') {
                return $this->loginPage($values, 'Te veel mislukte pogingen. Probeer het over 15 minuten opnieuw.', 429);
            }
            return $this->loginPage($values, 'Onjuiste gebruikersnaam of wachtwoord.', 422);
        }

        return $this->loginPage($values, '', 200);
    }

    /** @param array<string, mixed> $post */
    private function logout(string $method, array $post): array
    {
        if ($method !== 'POST') {
            return $this->redirect(302, self::BASE);
        }
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Uitloggen mislukt', 'Het formulier is verlopen. Ga terug naar het beheer en probeer het opnieuw.', self::BASE, 'Terug naar het beheer');
        }
        $this->auth->logout();
        return $this->redirect(303, self::BASE . 'inloggen/');
    }

    /** @param array<string, mixed> $post */
    private function setup(string $method, array $post): array
    {
        // Zodra er een beheerder is, bestaat deze pagina niet meer.
        if (AdminUsers::count($this->pdo) > 0) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }

        $code = (string)Config::get('admin.setup_code', '');
        if (strlen($code) < self::SETUP_CODE_MIN) {
            return $this->notice(
                403,
                'Installatie niet beschikbaar',
                'Om de eerste beheerder via de website aan te maken is een installatiecode nodig. Zet in config/config.local.php op de server een lange, willekeurige code (minimaal ' . self::SETUP_CODE_MIN . ' tekens) en laad deze pagina opnieuw. Zie docs/CMS.md.',
                null,
                null,
                "'admin' => ['setup_code' => 'uw-eigen-lange-willekeurige-code']"
            );
        }

        $values = ['username' => '', 'display_name' => ''];

        if ($method !== 'POST') {
            return $this->setupPage($values, [], 200);
        }

        $values['username'] = strtolower($this->line(self::str($post, 'username')));
        $values['display_name'] = $this->line(self::str($post, 'display_name'));

        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->setupPage($values, ['Het formulier is verlopen. Probeer het opnieuw.'], 422);
        }
        if (RateLimiter::tooMany('admin-setup', 5, 900, $this->pdo)) {
            return $this->setupPage($values, ['Te veel pogingen. Probeer het over 15 minuten opnieuw.'], 429);
        }
        if (!hash_equals($code, self::str($post, 'setup_code'))) {
            RateLimiter::hit('admin-setup', $this->pdo);
            return $this->setupPage($values, ['De installatiecode klopt niet.'], 422);
        }

        $password = self::str($post, 'password');
        $errors = AdminUsers::validate($values['username'], $password, self::str($post, 'password_repeat'));
        if ($errors !== []) {
            return $this->setupPage($values, $errors, 422);
        }

        try {
            AdminUsers::create($this->pdo, $values['username'], $password, $values['display_name'], true);
        } catch (DomainException $e) {
            return $this->setupPage($values, [$e->getMessage()], 422);
        }

        Session::set('flash', 'De beheerder is aangemaakt. U kunt nu inloggen.');
        return $this->redirect(303, self::BASE . 'inloggen/');
    }

    // ------------------------------------------------------------------ opbouw

    /** @param array<string, string> $values */
    private function loginPage(array $values, string $error, int $status): array
    {
        $setupAvailable = AdminUsers::count($this->pdo) === 0
            && strlen((string)Config::get('admin.setup_code', '')) >= self::SETUP_CODE_MIN;

        return $this->page('login', [
            'title' => 'Inloggen',
            'values' => $values,
            'error' => $error,
            'notice' => $status === 200 ? (string)Session::pull('flash', '') : '',
            'setupAvailable' => $setupAvailable,
        ], $status);
    }

    /**
     * @param array<string, string> $values
     * @param list<string> $errors
     */
    private function setupPage(array $values, array $errors, int $status): array
    {
        return $this->page('setup', ['title' => 'Eerste beheerder aanmaken', 'values' => $values, 'errors' => $errors], $status);
    }

    private function notFound(): array
    {
        return $this->notice(404, 'Pagina niet gevonden', 'Deze pagina bestaat niet.', self::BASE, 'Naar het beheer');
    }

    private function notice(int $status, string $heading, string $text, ?string $href = null, ?string $label = null, string $code = ''): array
    {
        return $this->page('notice', [
            'title' => $heading,
            'heading' => $heading,
            'text' => $text,
            'href' => $href,
            'label' => $label,
            'code' => $code,
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function page(string $template, array $data, int $status = 200): array
    {
        $body = View::render('admin/' . $template, $data + ['user' => $this->auth->user()], 'admin/layout');
        return ['status' => $status, 'headers' => self::HEADERS, 'body' => $body];
    }

    private function redirect(int $status, string $location): array
    {
        return ['status' => $status, 'headers' => self::HEADERS, 'location' => $location];
    }

    /** @param array<string, mixed> $post */
    private static function str(array $post, string $key): string
    {
        $value = $post[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    private function line(string $value): string
    {
        $value = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
        return mb_substr($value, 0, 150);
    }
}
