<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/**
 * Koppelt een URL-pad aan een pagina en bouwt URL's terug.
 * De router weet niets van HTTP: hij krijgt een pad en geeft een resultaat terug.
 *
 * Resultaten van match():
 *   ['status' => 200, 'route' => 'about', 'lang' => 'nl']
 *   ['status' => 301, 'location' => '/over-hans/']
 *   ['status' => 404, 'lang' => 'nl']
 */
final class Router
{
    /**
     * @param array<string, array<string, string>> $routes          routesleutel => taal => slug
     * @param list<string>                         $languages
     * @param array<string, string>                $legacyRedirects oud pad => nieuw pad
     */
    public function __construct(
        private array $routes,
        private array $languages,
        private string $defaultLanguage,
        private array $legacyRedirects = [],
    ) {
        foreach ($this->routes as $key => $slugs) {
            foreach ($this->languages as $lang) {
                if (!isset($slugs[$lang])) {
                    throw new InvalidArgumentException("Route '{$key}' mist een slug voor taal '{$lang}'.");
                }
            }
        }
    }

    public static function fromConfig(): self
    {
        /** @var array<string, array<string, string>> $routes */
        $routes = require base_path('config/routes.php');
        /** @var array<string, string> $legacy */
        $legacy = require base_path('config/redirects.php');

        return new self(
            $routes,
            (array)Config::get('languages', ['nl', 'en']),
            (string)Config::get('default_language', 'nl'),
            $legacy
        );
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    public function defaultLanguage(): string
    {
        return $this->defaultLanguage;
    }

    /** URL-pad van een pagina in een taal, altijd met slash aan het eind. */
    public function url(string $routeKey, string $lang): string
    {
        if (!isset($this->routes[$routeKey][$lang])) {
            throw new InvalidArgumentException("Onbekende route '{$routeKey}' voor taal '{$lang}'.");
        }
        $slug = $this->routes[$routeKey][$lang];
        $prefix = $lang === $this->defaultLanguage ? '' : '/' . $lang;
        return $prefix . '/' . ($slug === '' ? '' : $slug . '/');
    }

    /** @return array<string, string> taal => URL-pad van dezelfde pagina in elke taal */
    public function alternates(string $routeKey): array
    {
        $urls = [];
        foreach ($this->languages as $lang) {
            $urls[$lang] = $this->url($routeKey, $lang);
        }
        return $urls;
    }

    /** @return array<string, mixed> */
    public function match(string $path): array
    {
        $path = (string)preg_replace('#/{2,}#', '/', $path);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        $trimmed = trim($path, '/');
        $segments = $trimmed === '' ? [] : explode('/', $trimmed);

        // Taalprefix: alleen voor talen die niet de standaardtaal zijn.
        $lang = $this->defaultLanguage;
        if ($segments !== []) {
            $first = strtolower($segments[0]);
            if ($first !== $this->defaultLanguage && in_array($first, $this->languages, true)) {
                $lang = $first;
                array_shift($segments);
            }
        }

        $slug = strtolower(implode('/', $segments));

        foreach ($this->routes as $key => $slugs) {
            if ($slugs[$lang] === $slug) {
                $canonical = $this->url($key, $lang);
                if ($path !== $canonical) {
                    // Zonder slash of met hoofdletters: doorsturen naar de nette URL.
                    return ['status' => 301, 'location' => $canonical];
                }
                return ['status' => 200, 'route' => $key, 'lang' => $lang];
            }
        }

        $legacyKey = strtolower('/' . ($trimmed === '' ? '' : $trimmed . '/'));
        if (isset($this->legacyRedirects[$legacyKey])) {
            return ['status' => 301, 'location' => $this->legacyRedirects[$legacyKey]];
        }

        return ['status' => 404, 'lang' => $lang];
    }
}
