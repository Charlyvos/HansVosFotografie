<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Bento;
use App\Core\Config;
use App\Core\Content;
use App\Core\Lang;
use App\Core\PageImages;
use App\Core\Router;
use App\Core\Security;
use App\Core\Slots;
use App\Core\View;
use App\Models\PlaceholderContent;
use App\Models\Portfolio;

/** Bouwt de vaste pagina's op: de gegevens per pagina en de bijbehorende template. */
final class PageController
{
    /** Volgorde van het hoofdmenu. */
    private const NAV = ['home', 'portfolio', 'about', 'services', 'prints', 'workshops', 'contact'];

    private const TEMPLATES = [
        'home' => 'pages/home',
        'portfolio' => 'pages/portfolio',
        'about' => 'pages/about',
        'services' => 'pages/services',
        'prints' => 'pages/prints',
        'workshops' => 'pages/workshops',
        'contact' => 'pages/contact',
    ];

    public function __construct(private Router $router)
    {
    }

    /**
     * @param array<string, mixed> $query
     * @return array{status: int, body: string}
     */
    public function handle(string $routeKey, string $lang, array $query): array
    {
        $extra = [];
        if ($routeKey === 'contact') {
            Lang::setCurrent($lang);
            $subject = $query[Lang::get('contact_form.subject_param', $lang)] ?? '';
            $subject = is_string($subject) && in_array($subject, ContactController::SUBJECTS, true) ? $subject : '';
            $extra['form'] = [
                'values' => ['subject' => $subject],
                'errors' => [],
                'sent' => array_key_exists(Lang::get('contact_form.sent_param', $lang), $query),
            ];
        }
        return ['status' => 200, 'body' => $this->show($routeKey, $lang, $extra)];
    }

    /** @param array<string, mixed> $extra gegevens die de standaardgegevens aanvullen of overschrijven */
    public function show(string $routeKey, string $lang, array $extra = []): string
    {
        $data = $this->context($lang, $routeKey);
        $siteName = t('site_name');

        $seoTitle = Content::seoTitle($routeKey, $lang);
        $data['title'] = $seoTitle !== null
            ? $seoTitle
            : ($routeKey === 'home' ? $siteName : t('nav.' . $routeKey) . ' | ' . $siteName);
        $data['routeKey'] = $routeKey;
        $data['bodyClass'] = 'page-' . $routeKey;

        // Metadata
        $origin = site_origin();
        $data['canonical'] = $origin . $this->router->url($routeKey, $lang);
        $alternates = [];
        foreach ($this->router->languages() as $code) {
            $alternates[$code] = $origin . $this->router->url($routeKey, $code);
        }
        $alternates['x-default'] = $origin . $this->router->url($routeKey, $this->router->defaultLanguage());
        $data['alternates'] = $alternates;

        $description = Lang::get('meta.' . $routeKey);
        $data['description'] = $description === 'meta.' . $routeKey ? '' : $description;
        $hero = PageImages::find('hero', $lang) ?? Slots::find('hero');
        $data['ogImage'] = $hero !== null ? $origin . strtok($hero['src'], '?') : '';
        $locales = ['nl' => 'nl_NL', 'en' => 'en_GB'];
        $data['ogLocale'] = $locales[$lang] ?? $lang;
        $data['ogLocaleAlt'] = array_values(array_filter(
            array_map(static fn(string $code): string => $locales[$code] ?? '', $this->router->languages()),
            static fn(string $locale): bool => $locale !== '' && $locale !== ($locales[$lang] ?? '')
        ));
        $data['jsonLd'] = $this->jsonLd($routeKey, $lang, $origin);

        // Adressen van de vaste pagina's, voor links in alle templates
        $data['portfolioUrl'] = $this->router->url('portfolio', $lang);
        $data['aboutUrl'] = $this->router->url('about', $lang);
        $data['servicesUrl'] = $this->router->url('services', $lang);
        $data['printsUrl'] = $this->router->url('prints', $lang);
        $data['workshopsUrl'] = $this->router->url('workshops', $lang);
        $data['contactUrl'] = $this->router->url('contact', $lang);
        $data['formToken'] = Security::formToken();
        $data['form'] = ['values' => [], 'errors' => [], 'sent' => false];

        $data += match ($routeKey) {
            'home' => $this->homeData($lang),
            'portfolio' => $this->portfolioData($lang),
            'services' => ['services' => $this->services($lang)],
            'about' => ['publications' => PlaceholderContent::publications()],
            'prints' => ['videos' => PlaceholderContent::videos()],
            'contact' => ['details' => $this->contactDetails(), 'social' => $this->socialLinks()],
            default => [],
        };

        $template = self::TEMPLATES[$routeKey] ?? 'pages/placeholder';
        $data['heading'] = t('nav.' . $routeKey);

        return View::render($template, array_merge($data, $extra));
    }

    public function notFound(string $lang): string
    {
        $data = $this->context($lang, null);
        $data['title'] = t('not_found_title') . ' | ' . t('site_name');
        $data['canonical'] = '';
        $data['alternates'] = [];
        $data['description'] = '';
        $data['ogImage'] = '';
        $data['ogLocale'] = '';
        $data['ogLocaleAlt'] = [];
        $data['jsonLd'] = [];
        $data['bodyClass'] = 'page-404';

        return View::render('pages/not-found', $data);
    }

    // ------------------------------------------------------------------ gegevens per pagina

    /**
     * Homepage: vier uitgelichte diensten (de eerste vier van de dienstenpagina, met dezelfde titels en teksten)
     * en een asymmetrische selectie uit het portfolio.
     *
     * @return array<string, mixed>
     */
    private function homeData(string $lang): array
    {
        $selection = Portfolio::selection($lang, 4);
        $orientations = array_map(static fn(array $photo): string => (string)$photo['orientation'], $selection);

        return [
            'services' => array_values(array_filter($this->services($lang), static fn(array $service): bool => $service['featured'])),
            'selection' => $selection,
            'selectionLayout' => Bento::layout($orientations),
        ];
    }

    /** @return array<string, mixed> */
    private function portfolioData(string $lang): array
    {
        $tabs = Portfolio::tabs($lang);
        $slugMap = [];
        foreach ($tabs as $tab) {
            $slugMap[$tab['slug']] = $tab['slugs'];
        }
        return ['tabs' => $tabs, 'slugMap' => $slugMap];
    }

    /**
     * Alle publiek zichtbare diensten, voor de dienstenpagina. De homepage gebruikt de uitgelichte diensten,
     * zodat titels en teksten overal gelijk zijn.
     *
     * @return list<array{key: string, slug: string, title: string, text: string, slot: string, url: string, featured: bool, aliases: list<string>}>
     */
    private function services(string $lang): array
    {
        $servicesUrl = $this->router->url('services', $lang);
        $services = [];
        foreach (PlaceholderContent::services($lang) as $service) {
            $text = (string)($service['text'] ?? '');
            if ($text === '') {
                $fallbackKey = 'services.items.' . $service['key'] . '.text';
                $fallback = Lang::get($fallbackKey, $lang);
                $text = $fallback === $fallbackKey ? '' : $fallback;
            }
            $service['text'] = $text;
            $service['featured'] = (bool)($service['featured'] ?? false);
            $service['aliases'] = (array)($service['aliases'] ?? []);
            $service['slot'] = 'service-' . $service['key'];
            $service['url'] = $servicesUrl . '#' . $service['slug'];
            $services[] = $service;
        }
        return $services;
    }

    /** @return array{email: string, phone: string, address: list<string>} */
    private function contactDetails(): array
    {
        $email = (string)Config::get('contact.email', '');
        $address = array_values(array_filter(array_map('trim', explode('|', (string)Config::get('contact.address', '')))));
        return [
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
            'phone' => trim((string)Config::get('contact.phone', '')),
            'address' => $address,
        ];
    }

    /** @return list<array{key: string, name: string, url: string}> */
    private function socialLinks(): array
    {
        $links = [];
        foreach (['youtube' => 'YouTube', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn'] as $key => $name) {
            $url = (string)Config::get('social.' . $key, '');
            if (str_starts_with($url, 'https://')) {
                $links[] = ['key' => $key, 'name' => $name, 'url' => $url];
            }
        }
        return $links;
    }

    /** @return array<string, mixed> */
    private function jsonLd(string $routeKey, string $lang, string $origin): array
    {
        if ($routeKey === 'home') {
            return [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => 'Hans Vos Fotografie',
                'url' => $origin . $this->router->url('home', $lang),
                'inLanguage' => $lang,
            ];
        }
        if ($routeKey === 'about') {
            return [
                '@context' => 'https://schema.org',
                '@type' => 'Person',
                'name' => 'Hans Vos',
                'jobTitle' => $lang === 'nl' ? 'Fotograaf' : 'Photographer',
                'url' => $origin . $this->router->url('about', $lang),
            ];
        }
        return [];
    }

    /** @return array<string, mixed> */
    private function context(string $lang, ?string $routeKey): array
    {
        Lang::setCurrent($lang);

        $portfolioUrl = $this->router->url('portfolio', $lang);
        $servicesUrl = $this->router->url('services', $lang);

        $navTree = [];
        foreach (self::NAV as $key) {
            $children = [];
            if ($key === 'portfolio') {
                foreach (Portfolio::categories($lang) as $category) {
                    $children[] = ['label' => $category['title'], 'url' => $portfolioUrl . '#' . $category['slug']];
                }
            } elseif ($key === 'services') {
                foreach (PlaceholderContent::services($lang) as $service) {
                    $children[] = ['label' => $service['title'], 'url' => $servicesUrl . '#' . $service['slug']];
                }
            }
            $navTree[] = [
                'key' => $key,
                'label' => t('nav.' . $key),
                'url' => $this->router->url($key, $lang),
                'current' => $key === $routeKey,
                'children' => $children,
            ];
        }

        // Taalwisselaar: naar dezelfde pagina in de andere taal, bij een 404 naar de homepage.
        $switch = [];
        foreach ($this->router->languages() as $code) {
            $switch[] = [
                'code' => $code,
                'label' => Lang::get('lang_name.' . $code, $lang),
                'url' => $this->router->url($routeKey ?? 'home', $code),
                'current' => $code === $lang,
            ];
        }

        return [
            'lang' => $lang,
            'navTree' => $navTree,
            'switch' => $switch,
            'homeUrl' => $this->router->url('home', $lang),
            'noindex' => (bool)Config::get('noindex', true),
            'debug' => Config::get('env') === 'local',
            'bodyClass' => '',
        ];
    }
}
