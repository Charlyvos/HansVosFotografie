<?php
declare(strict_types=1);

namespace App\Core;

use App\Admin\AdminController;
use App\Controllers\ContactController;
use App\Controllers\PageController;
use App\Controllers\StatusController;
use App\Models\Portfolio;
use App\Models\Redirect;

/** Verwerkt een verzoek van begin tot eind. Aangeroepen vanuit public/index.php. */
final class App
{
    public static function run(): void
    {
        Response::securityHeaders();

        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string)parse_url($uri, PHP_URL_PATH);
        $query = parse_url($uri, PHP_URL_QUERY);
        $query = is_string($query) ? $query : '';
        $path = rawurldecode($path === '' ? '/' : $path);

        if (str_contains($path, "\0")) {
            Response::text("Bad Request\n", 400);
            return;
        }

        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            header('Allow: GET, HEAD, POST');
            Response::text("Method Not Allowed\n", 405);
            return;
        }

        $isLocal = Config::get('env') === 'local';

        // Beheeromgeving: eigen routes, eigen sessies en eigen beveiligingsheaders.
        // De publieke pagina's gebruiken geen sessies en blijven hieronder ongewijzigd.
        if ($path === '/beheer' || str_starts_with($path, '/beheer/')) {
            self::admin($method, $path, $isLocal);
            return;
        }

        $router = Router::fromConfig();
        $pages = new PageController($router);
        $match = $router->match($path);

        // Alleen het contactformulier accepteert POST.
        if ($method === 'POST') {
            if ($match['status'] === 200 && $match['route'] === 'contact') {
                $result = (new ContactController($router, $pages))->submit((string)$match['lang'], $_POST);
                self::respond($result, $isLocal);
                return;
            }
            header('Allow: GET, HEAD');
            Response::text("Method Not Allowed\n", 405);
            return;
        }

        if ($path === '/robots.txt') {
            Response::raw(Seo::robots(), 'text/plain; charset=utf-8');
            return;
        }
        if ($path === '/sitemap.xml') {
            Response::raw(Seo::sitemap($router, base_path('config/routes.php')), 'application/xml; charset=utf-8');
            return;
        }
        if ($isLocal && $path === '/_status') {
            (new StatusController())->show();
            return;
        }

        if ($match['status'] === 301) {
            self::redirect((string)$match['location'], $query, 301, $isLocal);
            return;
        }

        if ($match['status'] === 200) {
            self::respond($pages->handle((string)$match['route'], (string)$match['lang'], $_GET), $isLocal);
            return;
        }

        // Onbekend pad: oude categorie-URL's, daarna redirects uit de database.
        $legacy = Portfolio::legacyRedirect($path);
        if ($legacy !== null) {
            self::redirect($legacy, $query, 301, $isLocal);
            return;
        }

        $target = Redirect::find($path);
        if ($target !== null) {
            self::redirect($target['new_path'], $query, $target['status_code'], $isLocal);
            return;
        }

        Response::html($pages->notFound((string)$match['lang']), 404);
    }

    /** Beheeromgeving (/beheer). De sessie wordt hier gestart, voordat er uitvoer is. */
    private static function admin(string $method, string $path, bool $isLocal): void
    {
        $result = (new AdminController(Database::connection()))->handle($method, $path, $_GET, $_POST, $_FILES);

        // Deze headers vervangen de algemene (bijvoorbeeld X-Frame-Options: DENY in plaats van SAMEORIGIN).
        foreach ((array)($result['headers'] ?? []) as $line) {
            header((string)$line);
        }
        if (isset($result['json'])) {
            Response::json($result['json'], $result['status']);
            return;
        }
        self::respond($result, $isLocal);
    }

    /** @param array{status: int, body?: string, location?: string} $result */
    private static function respond(array $result, bool $isLocal): void
    {
        if (in_array($result['status'], [301, 302, 303], true)) {
            self::redirect((string)$result['location'], '', $result['status'], $isLocal);
            return;
        }
        Response::html((string)($result['body'] ?? ''), $result['status']);
    }

    /**
     * Lokaal wordt een 301 als 302 verstuurd, zodat de browser tijdens het ontwikkelen
     * geen oude doorverwijzingen blijft onthouden. Een query wordt niet achter een #-onderdeel gezet.
     */
    private static function redirect(string $location, string $query, int $status, bool $isLocal): void
    {
        if ($query !== '' && !str_contains($location, '?') && !str_contains($location, '#')) {
            $location .= '?' . $query;
        }
        if ($isLocal && $status === 301) {
            $status = 302;
        }
        Response::redirect($location, $status);
    }
}
