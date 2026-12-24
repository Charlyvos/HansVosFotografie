<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\Config;
use App\Core\Order;
use App\Core\Csrf;
use App\Core\Rich;
use App\Core\RateLimiter;
use App\Core\Router;
use App\Core\Security;
use App\Core\Session;
use App\Core\View;
use App\Models\Portfolio;
use DomainException;
use PDO;
use Throwable;

/**
 * Routes van de beheeromgeving onder /beheer/:
 *   /beheer/             dashboard (alleen ingelogd; een eenvoudige welkomstpagina)
 *   /beheer/paginas/     paginaoverzicht (alleen ingelogd)
 *   /beheer/paginas/{pagina}/{taal}/   pagina-editor: GET toont het formulier, POST slaat op (alleen ingelogd, met CSRF-token)
 *   /beheer/paginas/{pagina}/{taal}/afbeelding/{plek}/   afbeelding van een pagina kiezen: GET toont de mediabibliotheek, POST koppelt (set) of wist (clear)
 *   /beheer/paginas/contact/{taal}/sociale-media/   socialmedia-links van de website: POST slaat op (de links gelden voor alle talen; GET gaat terug naar de editor)
 *   /beheer/diensten/                  dienstenoverzicht (alleen ingelogd)
 *   /beheer/diensten/nieuw/            nieuwe dienst: GET formulier, POST toevoegen
 *   /beheer/diensten/{id}/             dienst bewerken: GET formulier, POST opslaan
 *   /beheer/diensten/{id}/actie/       POST: archive, restore, up of down (met CSRF-token)
 *   /beheer/diensten/{id}/afbeelding/  foto van een dienst kiezen: GET toont de mediabibliotheek, POST koppelt (set) of wist (clear)
 *   /beheer/media/                     mediaoverzicht met zoeken, filteren en paginering (alleen ingelogd, alleen GET)
 *   /beheer/media/{id}/                detail van een foto (alleen GET)
 *   /beheer/media/{id}/actie/          POST: archive of restore (met CSRF-token)
 *   /beheer/media/{id}/categorieen/    POST: de categorieen van een foto instellen (met CSRF-token)
 *   /beheer/homepage/                  de vier portfoliofoto's van de homepage (alleen ingelogd)
 *   /beheer/homepage/{1-4}/            foto kiezen of vervangen voor een positie: GET toont de mediabibliotheek, POST koppelt (set) of wist (clear)
 *   /beheer/categorieen/               mediacategorieen: overzicht, /nieuw/, /{id}/ bewerken, /{id}/verwijderen/ (bevestigen en POST)
 *   /beheer/lijsten/                   boeken, publicaties, prijzen en exposities: overzicht, /{soort}/nieuw/, /{id}/, /{id}/actie/ (omhoog, omlaag), /{id}/verwijderen/
 *   /beheer/paginas/contact/{taal}/gegevens/   contactgegevens van de website: POST slaat op (gelden voor alle talen)
 *   /beheer/inloggen/    inlogformulier
 *   /beheer/uitloggen/   uitloggen (alleen POST, met CSRF-token)
 *   /beheer/diagnose/    serverdiagnose voor opgemaakte tekst (alleen ingelogd, alleen lezen)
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

    public function __construct(private PDO $pdo, private ?\Closure $isUpload = null, private ?string $mediaDir = null)
    {
        $this->auth = new Auth($pdo);
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @return array{status: int, headers: list<string>, body?: string, location?: string}
     */
    public function handle(string $method, string $path, array $get, array $post, array $files = []): array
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
        $segments = $route === '' ? [] : explode('/', $route);

        if (($segments[0] ?? '') === 'paginas') {
            return $this->pages($method, array_slice($segments, 1), $get, $post);
        }
        if (($segments[0] ?? '') === 'diensten') {
            return $this->services($method, array_slice($segments, 1), $get, $post);
        }
        if ($route === 'media/upload') {
            return $this->upload($method, $post, $files);
        }
        if (($segments[0] ?? '') === 'media') {
            return $this->media($method, array_slice($segments, 1), $get, $post);
        }
        if (($segments[0] ?? '') === 'portfolio') {
            return $this->portfolio($method, array_slice($segments, 1), $get, $post);
        }
        if (($segments[0] ?? '') === 'homepage') {
            return $this->homepage($method, array_slice($segments, 1), $get, $post);
        }
        if (($segments[0] ?? '') === 'categorieen') {
            return $this->categories($method, array_slice($segments, 1), $post);
        }
        if (($segments[0] ?? '') === 'lijsten') {
            return $this->records($method, array_slice($segments, 1), $post);
        }

        return match ($route) {
            '' => $this->dashboard($method),
            'inloggen' => $this->login($method, $post),
            'uitloggen' => $this->logout($method, $post),
            'installatie' => $this->setup($method, $post),
            'diagnose' => $this->diagnose($method),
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
        $dashboard = new Dashboard($this->pdo, $this->languages());
        return $this->page('dashboard', ['title' => 'Beheer'] + $dashboard->data());
    }

    /**
     * Diagnose van de server voor opgemaakte tekst (DOMDocument). Alleen voor ingelogde beheerders, alleen lezen en zonder
     * gevoelige gegevens. Bedoeld voor hosting zonder SSH (STRATO): zie docs/RICH_TEXT.md.
     */
    private function diagnose(string $method): array
    {
        if ($method !== 'GET') {
            return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.');
        }
        if ($this->auth->user() === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }
        return $this->page('diagnose', ['title' => 'Diagnose', 'checks' => \App\Core\Rich::diagnose()]);
    }

    /**
     * Paginabeheer: overzicht en editor. Alleen voor ingelogde beheerders; ongeldige pagina's of talen geven een 404.
     *
     * @param list<string> $segments wat er na /beheer/paginas/ komt: [], [pagina], [pagina, taal], [pagina, taal, 'afbeelding', plek] of ['contact', taal, 'sociale-media']
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function pages(string $method, array $segments, array $get, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }

        $admin = new PageAdmin($this->pdo, array_values(array_map('strval', (array)Config::get('languages', ['nl', 'en']))));
        $count = count($segments);

        if ($count === 0) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', self::BASE . 'paginas/', 'Naar de pagina\'s');
            }
            return $this->page('pages', ['title' => 'Pagina\'s', 'rows' => $admin->overview(), 'languages' => $admin->languages()]);
        }

        $pageKey = $segments[0];
        if ($count === 4 && $segments[2] === 'afbeelding') {
            return $this->pageImage($method, $admin, $pageKey, $segments[1], $segments[3], $get, $post, (int)$user['id']);
        }
        if ($count === 3 && $pageKey === 'contact' && $segments[2] === 'sociale-media' && $admin->isPage($pageKey) && $admin->isLanguage($segments[1])) {
            return $this->socialSave($method, $admin, $segments[1], $post, (int)$user['id']);
        }
        if ($count === 3 && $pageKey === 'contact' && $segments[2] === 'gegevens' && $admin->isPage($pageKey) && $admin->isLanguage($segments[1])) {
            return $this->contactSave($method, $admin, $segments[1], $post, (int)$user['id']);
        }
        if ($count > 2 || !$admin->isPage($pageKey)) {
            return $this->pagesNotFound();
        }
        if ($count === 1) {
            return $this->redirect(302, self::BASE . 'paginas/' . $pageKey . '/' . ($admin->languages()[0] ?? 'nl') . '/');
        }

        $lang = $segments[1];
        if (!$admin->isLanguage($lang)) {
            return $this->pagesNotFound();
        }
        if ($admin->editor($pageKey, $lang) === null) {
            return $this->notice(
                409,
                'Pagina nog niet in de database',
                'Deze pagina staat nog niet in de database. Draai in de Terminal: php scripts/seed-content.php',
                self::BASE . 'paginas/',
                'Terug naar de pagina\'s'
            );
        }

        return $method === 'POST'
            ? $this->pageSave($admin, $pageKey, $lang, $post, (int)$user['id'])
            : $this->pageForm($admin, $pageKey, $lang, [], [], '', 200);
    }

    /**
     * @param array<string, string> $old ingevoerde waarden (bij een fout), anders leeg
     * @param array<string, string> $errors
     */
    private function pageForm(PageAdmin $admin, string $pageKey, string $lang, array $old, array $errors, string $formError, int $status): array
    {
        $editor = $admin->editor($pageKey, $lang);
        if ($editor === null) {
            return $this->pagesNotFound();
        }

        $publicUrl = '';
        try {
            $publicUrl = Router::fromConfig()->url($pageKey, $lang);
        } catch (Throwable) {
            $publicUrl = '';
        }

        $names = ['nl' => 'Nederlands', 'en' => 'Engels'];
        $tabs = [];
        foreach ($admin->languages() as $code) {
            $tabs[] = ['code' => $code, 'label' => $names[$code] ?? strtoupper($code), 'current' => $code === $lang];
        }

        // De editor (admin-rich.js) wordt alleen geladen als de pagina een rich-textveld heeft. Zolang config/rich_text.php
        // leeg is (milestone 2.1) is dat nooit zo en blijft de strikte CSP gelden.
        $hasRich = false;
        foreach ($editor['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                if ($field['type'] === 'longtext' && Rich::profile($field['key']) !== null) {
                    $hasRich = true;
                }
            }
        }

        return $this->page('page-edit', [
            'scripts' => $hasRich ? ['admin-rich.js'] : [],
            'title' => 'Bewerken: ' . $editor['label'] . ' (' . ($names[$lang] ?? strtoupper($lang)) . ')',
            'editor' => $editor,
            'old' => $old,
            'errors' => $errors,
            'formError' => $formError,
            'flash' => $status === 200 ? (string)Session::pull('flash_page', '') : '',
            'tabs' => $tabs,
            'langName' => $names[$lang] ?? strtoupper($lang),
            'publicUrl' => $publicUrl,
            'images' => (new PageImageAdmin($this->pdo, $admin->languages()))->forEditor($pageKey, $lang),
            'social' => $pageKey === 'contact' ? (new SocialAdmin($this->pdo))->current() : null,
            'details' => $pageKey === 'contact' ? (new ContactAdmin($this->pdo))->current() : null,
        ], $status);
    }

    /**
     * Afbeelding van een pagina kiezen (mijlpaal 4): GET toont de actieve foto's uit de mediabibliotheek,
     * POST koppelt de gekozen foto (action=set) of wist de koppeling (action=clear). Alleen ingelogd, met CSRF-token.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function pageImage(string $method, PageAdmin $pages, string $pageKey, string $lang, string $slot, array $get, array $post, int $userId): array
    {
        $images = new PageImageAdmin($this->pdo, $pages->languages());
        if (!$pages->isPage($pageKey) || !$pages->isLanguage($lang) || !$images->isSlot($pageKey, $slot)) {
            return $this->pagesNotFound();
        }
        $editorUrl = self::BASE . 'paginas/' . $pageKey . '/' . $lang . '/';
        $selfUrl = $editorUrl . 'afbeelding/' . $slot . '/';
        if ($images->pageId($pageKey) === null) {
            return $this->notice(409, 'Pagina nog niet in de database', 'Deze pagina staat nog niet in de database. Draai in de Terminal: php scripts/seed-content.php', self::BASE . 'paginas/', 'Terug naar de pagina\'s');
        }

        if ($method === 'POST') {
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $editorUrl, 'Terug naar de pagina');
            }
            $action = self::str($post, 'action');
            try {
                if ($action === 'set') {
                    $raw = self::str($post, 'media_id');
                    if (preg_match('/^[1-9][0-9]{0,9}$/', $raw) !== 1) {
                        return $this->notice(422, 'Ongeldige foto', 'De gekozen foto is ongeldig. Er is niets gewijzigd.', $selfUrl, 'Terug naar de keuze');
                    }
                    $mediaId = (int)$raw;
                    $changed = $images->set($pageKey, $lang, $slot, $mediaId);
                    if ($changed) {
                        $this->log($userId, 'page_image_set', $pageKey . ':' . $lang . ':' . $slot . ':' . $mediaId);
                    }
                    Session::set('flash_page', $changed ? 'De afbeelding is gekoppeld.' : 'Deze afbeelding was al gekoppeld.');
                } elseif ($action === 'clear') {
                    $changed = $images->clear($pageKey, $lang, $slot);
                    if ($changed) {
                        $this->log($userId, 'page_image_clear', $pageKey . ':' . $lang . ':' . $slot);
                    }
                    Session::set('flash_page', $changed ? 'De koppeling is gewist. De standaardafbeelding wordt weer getoond.' : 'Er was geen koppeling om te wissen.');
                } else {
                    return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $selfUrl, 'Terug naar de keuze');
                }
            } catch (DomainException $e) {
                return $this->notice(422, 'Niet opgeslagen', $e->getMessage() . ' Er is niets gewijzigd.', $selfUrl, 'Terug naar de keuze');
            } catch (Throwable $e) {
                error_log('Paginabeheer afbeelding: ' . $e->getMessage());
                return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', $selfUrl, 'Terug naar de keuze');
            }
            return $this->redirect(303, $editorUrl);
        }

        $media = new MediaAdmin($this->pdo, $pages->languages());
        $list = $media->listing(['status' => 'actief'] + $get, MediaAdmin::overviewPerPage());
        $names = ['nl' => 'Nederlands', 'en' => 'Engels'];
        $editor = $pages->editor($pageKey, $lang);
        return $this->page('page-image', [
            'title' => 'Afbeelding kiezen',
            'pageLabel' => $editor['label'] ?? $pageKey,
            'langName' => $names[$lang] ?? strtoupper($lang),
            'slot' => $slot,
            'position' => $images->position($pageKey, $lang, $slot),
            'editorUrl' => $editorUrl,
            'selfUrl' => $selfUrl,
            'rows' => $list['rows'],
            'total' => $list['total'],
            'page' => $list['page'],
            'pages' => $list['pages'],
            'filters' => $list['filters'],
            'categories' => $list['categories'],
            'perPage' => $list['perPage'],
            'scripts' => ['admin-media.js'],
            'connect' => true,
        ]);
    }

    /**
     * Slaat de socialmedia-links op (bij de Contact-pagina). Alleen via POST, ingelogd, met CSRF-token. Bij een fout
     * wordt niets opgeslagen en toont de editor de fouten.
     *
     * @param array<string, mixed> $post
     */
    private function socialSave(string $method, PageAdmin $admin, string $lang, array $post, int $userId): array
    {
        $editorUrl = self::BASE . 'paginas/contact/' . $lang . '/';
        if ($admin->editor('contact', $lang) === null) {
            return $this->notice(409, 'Pagina nog niet in de database', 'Deze pagina staat nog niet in de database. Draai in de Terminal: php scripts/seed-content.php', self::BASE . 'paginas/', 'Terug naar de pagina\'s');
        }
        if ($method !== 'POST') {
            return $this->redirect(303, $editorUrl);
        }

        $social = new SocialAdmin($this->pdo);
        $result = $social->validate($post);
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->pageForm($admin, 'contact', $lang, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
        }
        if ($result['errors'] !== []) {
            return $this->pageForm($admin, 'contact', $lang, $result['old'], $result['errors'], 'Er is niets opgeslagen. Controleer de gemarkeerde socialmedia-links (' . count($result['errors']) . ').', 422);
        }

        try {
            $changed = $social->save($result['values']);
            if ($changed > 0) {
                $this->log($userId, 'social_saved', (string)$changed);
            }
        } catch (Throwable $e) {
            error_log('Paginabeheer socialmedia: ' . $e->getMessage());
            return $this->pageForm($admin, 'contact', $lang, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
        }
        Session::set('flash_page', $changed > 0 ? 'De socialmedia-links zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
        return $this->redirect(303, $editorUrl);
    }

    /** @param array<string, mixed> $post */
    private function pageSave(PageAdmin $admin, string $pageKey, string $lang, array $post, int $userId): array
    {
        $result = $admin->validate($pageKey, $lang, $post);

        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->pageForm($admin, $pageKey, $lang, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
        }
        if ($result['errors'] !== []) {
            $message = 'Er is niets opgeslagen. Controleer de gemarkeerde velden (' . count($result['errors']) . ').';
            return $this->pageForm($admin, $pageKey, $lang, $result['old'], $result['errors'], $message, 422);
        }

        try {
            $changed = $admin->save($pageKey, $lang, $result['values']);
        } catch (Throwable $e) {
            error_log('Paginabeheer: ' . $e->getMessage());
            return $this->pageForm($admin, $pageKey, $lang, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
        }

        // Alleen welke pagina en taal, nooit de inhoud zelf.
        $this->log($userId, 'page_saved', $pageKey . ':' . $lang);
        Session::set('flash_page', $changed > 0 ? 'De wijzigingen zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
        return $this->redirect(303, self::BASE . 'paginas/' . $pageKey . '/' . $lang . '/');
    }

    // ------------------------------------------------------------------ diensten (mijlpaal 2c)

    /**
     * Dienstenbeheer. Alleen voor ingelogde beheerders. Onbekende adressen of id's geven een 404.
     *
     * @param list<string> $segments wat er na /beheer/diensten/ komt: [], [nieuw], [id], [id, actie] of [id, afbeelding]
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function services(string $method, array $segments, array $get, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }

        $admin = new ServiceAdmin($this->pdo, array_values(array_map('strval', (array)Config::get('languages', ['nl', 'en']))));
        $userId = (int)$user['id'];
        $count = count($segments);

        if ($count === 0) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', self::BASE . 'diensten/', 'Naar de diensten');
            }
            return $this->page('services', [
                'title' => 'Diensten',
                'rows' => $admin->overview(),
                'languages' => $admin->languages(),
                'flash' => (string)Session::pull('flash_service', ''),
                'ready' => $admin->ready(),
            ]);
        }

        if ($count === 1 && $segments[0] === 'nieuw') {
            if (!$admin->ready()) {
                return $this->notice(409, 'Pagina nog niet in de database', 'De pagina Diensten staat nog niet in de database. Draai in de Terminal: php scripts/seed-content.php', self::BASE . 'diensten/', 'Terug naar de diensten');
            }
            return $method === 'POST'
                ? $this->serviceSave($admin, null, $post, $userId)
                : $this->serviceForm($admin, null, [], [], '', 200);
        }

        if ($count > 2 || preg_match('/^[1-9][0-9]{0,9}$/', $segments[0]) !== 1 || !$admin->isService((int)$segments[0])) {
            return $this->servicesNotFound();
        }
        $id = (int)$segments[0];

        if ($count === 2 && $segments[1] === 'afbeelding') {
            return $this->serviceImage($method, $admin, $id, $get, $post, $userId);
        }

        if ($count === 2) {
            if ($segments[1] !== 'actie') {
                return $this->servicesNotFound();
            }
            if ($method !== 'POST') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', self::BASE . 'diensten/', 'Naar de diensten');
            }
            return $this->serviceAction($admin, $id, $post, $userId);
        }

        return $method === 'POST'
            ? $this->serviceSave($admin, $id, $post, $userId)
            : $this->serviceForm($admin, $id, [], [], '', 200);
    }

    /**
     * @param array<string, string> $old ingevoerde waarden (bij een fout), anders leeg
     * @param array<string, string> $errors
     */
    private function serviceForm(ServiceAdmin $admin, ?int $id, array $old, array $errors, string $formError, int $status): array
    {
        $service = $id !== null ? $admin->find($id) : null;
        if ($id !== null && $service === null) {
            return $this->servicesNotFound();
        }

        $names = ['nl' => 'Nederlands', 'en' => 'Engels'];
        return $this->page('service-edit', [
            'title' => $service === null ? 'Nieuwe dienst' : 'Dienst bewerken',
            'service' => $service,
            'image' => $id !== null ? $admin->image($id) : null,
            'languages' => $admin->languages(),
            'names' => $names,
            'old' => $old,
            'errors' => $errors,
            'formError' => $formError,
            'flash' => $status === 200 ? (string)Session::pull('flash_service', '') : '',
        ], $status);
    }

    /** @param array<string, mixed> $post */
    private function serviceSave(ServiceAdmin $admin, ?int $id, array $post, int $userId): array
    {
        $result = $admin->validate($post);

        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->serviceForm($admin, $id, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
        }
        if ($result['errors'] !== []) {
            $message = 'Er is niets opgeslagen. Controleer de gemarkeerde velden (' . count($result['errors']) . ').';
            return $this->serviceForm($admin, $id, $result['old'], $result['errors'], $message, 422);
        }

        try {
            if ($id === null) {
                $id = $admin->create($result['values']);
                $this->log($userId, 'service_created', (string)$id);
                Session::set('flash_service', 'De dienst is toegevoegd.');
            } else {
                $changed = $admin->update($id, $result['values']);
                $this->log($userId, 'service_saved', (string)$id);
                Session::set('flash_service', $changed > 0 ? 'De wijzigingen zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
            }
        } catch (Throwable $e) {
            error_log('Dienstenbeheer: ' . $e->getMessage());
            return $this->serviceForm($admin, $id, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
        }

        return $this->redirect(303, self::BASE . 'diensten/' . $id . '/');
    }

    /**
     * Foto van een dienst kiezen: GET toont de actieve foto's uit de mediabibliotheek, POST koppelt de gekozen foto
     * (action=set) of wist de koppeling (action=clear). De koppeling geldt voor alle talen. Alleen ingelogd, met CSRF-token.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function serviceImage(string $method, ServiceAdmin $admin, int $id, array $get, array $post, int $userId): array
    {
        $editorUrl = self::BASE . 'diensten/' . $id . '/';
        $selfUrl = $editorUrl . 'afbeelding/';

        if ($method === 'POST') {
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $editorUrl, 'Terug naar de dienst');
            }
            $action = self::str($post, 'action');
            try {
                if ($action === 'set') {
                    $raw = self::str($post, 'media_id');
                    if (preg_match('/^[1-9][0-9]{0,9}$/', $raw) !== 1) {
                        return $this->notice(422, 'Ongeldige foto', 'De gekozen foto is ongeldig. Er is niets gewijzigd.', $selfUrl, 'Terug naar de keuze');
                    }
                    $mediaId = (int)$raw;
                    $changed = $admin->setImage($id, $mediaId);
                    if ($changed) {
                        $this->log($userId, 'service_image_set', $id . ':' . $mediaId);
                    }
                    Session::set('flash_service', $changed ? 'De foto is gekoppeld.' : 'Deze foto was al gekoppeld.');
                } elseif ($action === 'clear') {
                    $changed = $admin->clearImage($id);
                    if ($changed) {
                        $this->log($userId, 'service_image_clear', (string)$id);
                    }
                    Session::set('flash_service', $changed ? 'De koppeling is gewist. De standaardafbeelding wordt weer getoond.' : 'Er was geen koppeling om te wissen.');
                } else {
                    return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $selfUrl, 'Terug naar de keuze');
                }
            } catch (DomainException $e) {
                return $this->notice(422, 'Niet opgeslagen', $e->getMessage() . ' Er is niets gewijzigd.', $selfUrl, 'Terug naar de keuze');
            } catch (Throwable $e) {
                error_log('Dienstenbeheer afbeelding: ' . $e->getMessage());
                return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', $selfUrl, 'Terug naar de keuze');
            }
            return $this->redirect(303, $editorUrl);
        }

        $service = $admin->find($id);
        if ($service === null) {
            return $this->servicesNotFound();
        }
        $list = $admin->picker($get);
        return $this->page('service-image', [
            'title' => 'Foto kiezen',
            'serviceTitle' => $service['langs']['nl']['title'] !== '' ? $service['langs']['nl']['title'] : $service['key'],
            'image' => $admin->image($id),
            'editorUrl' => $editorUrl,
            'selfUrl' => $selfUrl,
            'rows' => $list['rows'],
            'total' => $list['total'],
            'page' => $list['page'],
            'pages' => $list['pages'],
            'filters' => $list['filters'],
            'categories' => $list['categories'],
            'perPage' => $list['perPage'],
            'scripts' => ['admin-media.js'],
            'connect' => true,
        ]);
    }

    /** @param array<string, mixed> $post */
    private function serviceAction(ServiceAdmin $admin, int $id, array $post, int $userId): array
    {
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', self::BASE . 'diensten/', 'Terug naar de diensten');
        }

        $action = self::str($post, 'action');
        try {
            $done = match ($action) {
                'archive' => $admin->archive($id),
                'restore' => $admin->restore($id),
                'up' => $admin->move($id, 'up'),
                'down' => $admin->move($id, 'down'),
                default => null,
            };
        } catch (Throwable $e) {
            error_log('Dienstenbeheer: ' . $e->getMessage());
            Session::set('flash_service', 'De actie is mislukt. Er is niets gewijzigd.');
            return $this->redirect(303, self::BASE . 'diensten/');
        }

        if ($done === null) {
            return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', self::BASE . 'diensten/', 'Terug naar de diensten');
        }

        $messages = [
            'archive' => 'De dienst is gearchiveerd. Er is niets verwijderd.',
            'restore' => 'De dienst is teruggezet.',
            'up' => 'De dienst staat nu een plek hoger.',
            'down' => 'De dienst staat nu een plek lager.',
        ];
        if ($done) {
            $this->log($userId, 'service_' . $action, (string)$id);
            Session::set('flash_service', $messages[$action]);
        } else {
            Session::set('flash_service', 'Er is niets gewijzigd.');
        }
        return $this->redirect(303, self::BASE . 'diensten/');
    }

    // ------------------------------------------------------------------ media (mijlpaal 3b)

    /**
     * Mediabeheer. Alleen voor ingelogde beheerders. Onbekende of ongeldige id's geven een 404.
     *
     * @param list<string> $segments wat er na /beheer/media/ komt: [], [id] of [id, actie]
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function media(string $method, array $segments, array $get, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }

        $admin = new MediaAdmin($this->pdo, array_values(array_map('strval', (array)Config::get('languages', ['nl', 'en']))));
        $count = count($segments);

        if ($count === 0) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', self::BASE . 'media/', 'Naar de media');
            }
            $list = $admin->listing($get, MediaAdmin::overviewPerPage());
            return $this->page('media', [
                'title' => 'Media',
                'rows' => $list['rows'],
                'total' => $list['total'],
                'page' => $list['page'],
                'pages' => $list['pages'],
                'filters' => $list['filters'],
                'categories' => $list['categories'],
                'perPage' => $list['perPage'],
                'homeIds' => array_flip(\App\Core\HomePhotos::ids($this->pdo)),
                'assignable' => (new CategoryAdmin($this->pdo, $this->languages()))->assignable(),
                'scripts' => ['admin-media.js', 'admin-upload.js'],
                'connect' => true,
                'flash' => (string)Session::pull('flash_media', ''),
            ]);
        }

        if ($count === 1 && $segments[0] === 'bulk-categorie') {
            return $this->mediaBulkCategory($method, $post, (int)$user['id']);
        }

        if ($count > 2 || preg_match('/^[1-9][0-9]{0,9}$/', $segments[0]) !== 1 || !$admin->isPhoto((int)$segments[0])) {
            return $this->mediaNotFound();
        }
        $id = (int)$segments[0];

        if ($count === 2) {
            if (!in_array($segments[1], ['actie', 'categorieen', 'teksten'], true)) {
                return $this->mediaNotFound();
            }
            if ($method !== 'POST') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', self::BASE . 'media/' . $id . '/', 'Naar de foto');
            }
            if ($segments[1] === 'teksten') {
                return $this->mediaTexts($admin, $id, $post, (int)$user['id']);
            }
            return $segments[1] === 'categorieen'
                ? $this->mediaCategories($id, $post, (int)$user['id'])
                : $this->mediaAction($admin, $id, $post, (int)$user['id']);
        }

        if ($method !== 'GET') {
            return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', self::BASE . 'media/' . $id . '/', 'Naar de foto');
        }
        return $this->mediaDetail($admin, $id);
    }

    /**
     * Voegt de geselecteerde foto's toe aan een categorie. Pas na bevestiging (bevestigd=1).
     *
     * @param array<string, mixed> $post foto[] (id's), doelcategorie, bevestigd, terug (filters van het overzicht)
     */
    private function mediaBulkCategory(string $method, array $post, int $userId): array
    {
        $base = self::BASE . 'media/';
        if ($method !== 'POST') {
            return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $base, 'Naar de media');
        }
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $base, 'Terug naar de media');
        }
        $isId = static fn(mixed $value): bool => is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1;
        $posted = is_array($post['foto'] ?? null) ? array_values($post['foto']) : [];
        $category = $post['doelcategorie'] ?? null;
        if ($posted === [] || count($posted) > MediaAdmin::PER_PAGE_MAX || count(array_filter($posted, $isId)) !== count($posted)
            || !$isId($category) || self::str($post, 'bevestigd') !== '1') {
            return $this->notice(422, 'Niet gewijzigd', 'Kies foto\'s en een categorie en bevestig de wijziging. Er is niets gewijzigd.', $base, 'Terug naar de media');
        }
        $ids = array_values(array_unique(array_map('intval', $posted)));

        parse_str(ltrim(self::str($post, 'terug'), '?'), $query);
        $back = MediaAdmin::url(MediaAdmin::filters($query));
        try {
            $result = (new CategoryAdmin($this->pdo, $this->languages()))->addPhotos($ids, (int)$category);
        } catch (DomainException $e) {
            return $this->notice(422, 'Niet gewijzigd', $e->getMessage() . ' Er is niets gewijzigd.', $back, 'Terug naar de media');
        } catch (Throwable $e) {
            error_log('Mediabeheer bulkcategorie: ' . $e->getMessage());
            return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd.', $back, 'Terug naar de media');
        }
        if ($result['added'] > 0) {
            $this->log($userId, 'photo_categories', 'bulk:' . (int)$category . ':+' . $result['added']);
        }
        $message = $result['added'] === 1 ? '1 foto is aan de categorie toegevoegd.' : $result['added'] . ' foto\'s zijn aan de categorie toegevoegd.';
        if ($result['existing'] > 0) {
            $message .= ' ' . $result['existing'] . ($result['existing'] === 1 ? ' stond' : ' stonden') . ' er al in.';
        }
        Session::set('flash_media', $message);
        return $this->redirect(303, $back);
    }

    /**
     * @param array<string, array{title: string, alt: string}> $old ingevoerde teksten na een fout
     * @param list<string> $errors
     */
    private function mediaDetail(MediaAdmin $admin, int $id, array $old = [], array $errors = [], int $status = 200): array
    {
        $photo = $admin->find($id);
        if ($photo === null) {
            return $this->mediaNotFound();
        }
        $categoryAdmin = new CategoryAdmin($this->pdo, $this->languages());
        return $this->page('media-detail', [
            'title' => 'Foto: ' . $photo['name'],
            'photo' => $photo,
            'usage' => $admin->usage($photo),
            'portfolio' => $admin->portfolioState($id),
            'assignable' => $categoryAdmin->assignable(),
            'linked' => $categoryAdmin->photoCategoryIds($id),
            'flash' => (string)Session::pull('flash_media', ''),
            'old' => $old,
            'errors' => $errors,
        ], $status);
    }

    /** Titel en alt-tekst per taal opslaan. @param array<string, mixed> $post */
    private function mediaTexts(MediaAdmin $admin, int $id, array $post, int $userId): array
    {
        $back = self::BASE . 'media/' . $id . '/';
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $back, 'Terug naar de foto');
        }
        $result = $admin->validateTexts($post);
        if ($result['errors'] !== []) {
            return $this->mediaDetail($admin, $id, $result['values'], $result['errors'], 422);
        }
        try {
            $changed = $admin->saveTexts($id, $result['values']);
        } catch (Throwable $e) {
            error_log('Mediabeheer teksten: ' . $e->getMessage());
            return $this->mediaDetail($admin, $id, $result['values'], ['Opslaan is mislukt. Er is niets gewijzigd.'], 500);
        }
        if ($changed > 0) {
            $this->log($userId, 'photo_texts', (string)$id);
        }
        Session::set('flash_media', $changed > 0 ? 'De titel en alt-tekst zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
        return $this->redirect(303, $back);
    }

    /**
     * Ontvangt een foto per verzoek (de webformaten uit de browser) en antwoordt met JSON.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    private function upload(string $method, array $post, array $files): array
    {
        $json = static fn(int $status, array $data): array => ['status' => $status, 'headers' => self::HEADERS, 'json' => $data];
        $fail = static fn(int $status, string $message): array => $json($status, ['ok' => false, 'error' => $message]);

        $user = $this->auth->user();
        if ($user === null) {
            return $fail(401, 'Je bent uitgelogd. Log opnieuw in en probeer het nog eens.');
        }
        if ($method !== 'POST') {
            return $fail(405, 'Deze actie is niet toegestaan.');
        }
        if ($post === [] && $files === []) {
            return $fail(413, 'De server heeft niets ontvangen; de upload is waarschijnlijk te groot.');
        }
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $fail(403, 'Het formulier is verlopen. Ververs de pagina en probeer het opnieuw.');
        }

        $isUpload = $this->isUpload ?? static fn(string $path): bool => is_uploaded_file($path);
        $paths = [];
        foreach ((array)($files['variant']['tmp_name'] ?? []) as $width => $tmp) {
            $error = $files['variant']['error'][$width] ?? UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                return $fail(413, 'Het bestand is groter dan de server toestaat.');
            }
            if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !$isUpload($tmp) || !is_int($width)) {
                return $fail(400, 'De upload is niet goed aangekomen. Probeer het opnieuw.');
            }
            $paths[$width] = $tmp;
        }

        $uploader = new \App\Core\PhotoUploader($this->pdo, $this->mediaDir ?? \App\Core\PhotoImporter::defaultMediaDir(), $this->languages());
        try {
            $result = $uploader->store($post, $paths);
        } catch (DomainException $e) {
            return $fail(422, $e->getMessage());
        } catch (Throwable $e) {
            error_log('Upload: ' . $e->getMessage());
            return $fail(500, 'Opslaan is mislukt. Er is niets van deze foto bewaard.');
        }
        if ($result['status'] === 'added') {
            $this->log((int)$user['id'], 'photo_upload', (string)$result['id']);
        }
        return $json(200, ['ok' => true] + $result);
    }

    /** @param array<string, mixed> $post */
    private function mediaAction(MediaAdmin $admin, int $id, array $post, int $userId): array
    {
        $back = self::BASE . 'media/' . $id . '/';

        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $back, 'Terug naar de foto');
        }

        $action = self::str($post, 'action');
        if ($action !== 'archive' && $action !== 'restore') {
            return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $back, 'Terug naar de foto');
        }

        try {
            $done = $action === 'archive' ? $admin->archive($id) : $admin->restore($id);
        } catch (Throwable $e) {
            error_log('Mediabeheer: ' . $e->getMessage());
            Session::set('flash_media', 'De actie is mislukt. Er is niets gewijzigd.');
            return $this->redirect(303, $back);
        }

        if ($done) {
            // Alleen het foto-id, nooit bestandsnamen of andere inhoud.
            $this->log($userId, 'photo_' . $action, (string)$id);
            Session::set('flash_media', $action === 'archive'
                ? 'De foto is gearchiveerd. Er is niets verwijderd.'
                : 'De foto is teruggezet.');
        } else {
            Session::set('flash_media', 'Er is niets gewijzigd.');
        }
        return $this->redirect(303, $back);
    }

    // ------------------------------------------------------------------ portfolio (archiveren)

    /**
     * Portfolio-items bekijken, archiveren en weer activeren.
     *
     * @param list<string> $segments [] of [id, 'actie']
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function portfolio(string $method, array $segments, array $get, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }
        $base = self::BASE . 'portfolio/';
        $admin = new MediaAdmin($this->pdo, $this->languages());
        if (!Portfolio::hasItemArchive($this->pdo)) {
            return $this->notice(409, 'Database nog niet bijgewerkt', 'Voer eerst migratie 007 uit (zie de installatie-instructies). Er is niets gewijzigd.', self::BASE, 'Naar het beheer');
        }

        if (($segments[0] ?? '') === 'volgorde') {
            return $this->portfolioOrder($method, array_slice($segments, 1), $post, (int)$user['id']);
        }
        if ($segments === []) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $base, 'Naar het portfolio');
            }
            $list = $admin->listing($get, MediaAdmin::overviewPerPage(), true);
            return $this->page('portfolio', $list + [
                'title' => 'Portfolio',
                'orderCategories' => array_values(array_filter((new CategoryAdmin($this->pdo, $this->languages()))->overview(), static fn(array $c): bool => !$c['locked'])),
                'scripts' => ['admin-media.js'],
                'connect' => true,
                'flash' => (string)Session::pull('flash_portfolio', ''),
            ]);
        }

        if (count($segments) !== 2 || $segments[1] !== 'actie' || preg_match('/^[1-9][0-9]{0,9}$/', $segments[0]) !== 1 || !$admin->isPhoto((int)$segments[0])) {
            return $this->notFound();
        }
        if ($method !== 'POST') {
            return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $base, 'Naar het portfolio');
        }
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $base, 'Terug naar het portfolio');
        }
        $action = self::str($post, 'action');
        if ($action !== 'archive' && $action !== 'restore') {
            return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $base, 'Terug naar het portfolio');
        }
        $id = (int)$segments[0];
        $fromMedia = self::str($post, 'terug') === 'media';
        $back = $fromMedia ? self::BASE . 'media/' . $id . '/' : MediaAdmin::url(MediaAdmin::filters($post), null, $base);

        try {
            $done = $admin->setPortfolioArchived($id, $action === 'archive');
            $message = !$done ? 'Er is niets gewijzigd.' : ($action === 'archive'
                ? 'Het portfolio-item is gearchiveerd. De foto blijft in de mediabibliotheek.'
                : 'Het portfolio-item is weer actief.');
            if ($done) {
                $this->log((int)$user['id'], 'portfolio_' . $action, (string)$id);
            }
        } catch (Throwable $e) {
            error_log('Portfoliobeheer: ' . $e->getMessage());
            $message = 'De actie is mislukt. Er is niets gewijzigd.';
        }
        Session::set($fromMedia ? 'flash_media' : 'flash_portfolio', $message);
        return $this->redirect(303, $back);
    }

    /**
     * Volgorde van de foto's binnen een categorie.
     *
     * @param list<string> $segments [categorie-id]
     * @param array<string, mixed> $post
     */
    private function portfolioOrder(string $method, array $segments, array $post, int $userId): array
    {
        $admin = new CategoryAdmin($this->pdo, $this->languages());
        $base = self::BASE . 'portfolio/';
        $category = count($segments) === 1 && preg_match('/^[1-9][0-9]{0,9}$/', $segments[0]) === 1 ? $admin->find((int)$segments[0]) : null;
        if ($category === null || $category['locked']) {
            return $this->notice(404, 'Categorie niet gevonden', 'Deze categorie bestaat niet.', $base, 'Naar het portfolio');
        }
        $back = $base . 'volgorde/' . $category['id'] . '/';
        if ($method !== 'POST') {
            return $this->page('portfolio-order', [
                'title' => 'Volgorde',
                'category' => $category,
                'photos' => $admin->orderedPhotos($category['id']),
                'scripts' => ['admin-sort.js'],
                'flash' => (string)Session::pull('flash_order', ''),
            ]);
        }
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $back, 'Terug naar de volgorde');
        }
        $ids = Order::fromPost($post);
        if ($ids === null) {
            return $this->notice(422, 'Ongeldige volgorde', 'De volgorde is ongeldig. Er is niets gewijzigd.', $back, 'Terug naar de volgorde');
        }
        try {
            $admin->reorderPhotos($category['id'], $ids);
        } catch (DomainException $e) {
            return $this->notice(409, 'Niet opgeslagen', $e->getMessage(), $back, 'Terug naar de volgorde');
        } catch (Throwable $e) {
            error_log('Portfoliovolgorde: ' . $e->getMessage());
            return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd.', $back, 'Terug naar de volgorde');
        }
        $this->log($userId, 'portfolio_order', (string)$category['id']);
        Session::set('flash_order', 'De volgorde is opgeslagen.');
        return $this->redirect(303, $back);
    }

    // ------------------------------------------------------------------ homepagefoto's (ronde 2)

    /** @return list<string> */
    private function languages(): array
    {
        return array_values(array_map('strval', (array)Config::get('languages', ['nl', 'en'])));
    }

    /**
     * De vier portfoliofoto's van de homepage: overzicht (GET), kiezen of vervangen (GET toont de mediabibliotheek, POST koppelt
     * met action=set of wist met action=clear). Alleen ingelogd, met CSRF-token.
     *
     * @param list<string> $segments wat er na /beheer/homepage/ komt: [] of [positie]
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function homepage(string $method, array $segments, array $get, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }
        $admin = new HomePhotoAdmin($this->pdo);
        $overviewUrl = self::BASE . 'homepage/';

        if ($segments === []) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $overviewUrl, 'Naar de homepage-foto\'s');
            }
            return $this->page('homepage-photos', [
                'title' => 'Homepage-foto\'s',
                'positions' => $admin->positions(),
                'flash' => (string)Session::pull('flash_home', ''),
            ]);
        }

        if (count($segments) !== 1 || preg_match('/^[1-9]$/', $segments[0]) !== 1 || !\App\Core\HomePhotos::isPosition((int)$segments[0])) {
            return $this->notice(404, 'Positie niet gevonden', 'Deze positie bestaat niet.', $overviewUrl, 'Naar de homepage-foto\'s');
        }
        $position = (int)$segments[0];
        $selfUrl = $overviewUrl . $position . '/';

        if ($method === 'POST') {
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $overviewUrl, 'Terug naar de homepage-foto\'s');
            }
            $action = self::str($post, 'action');
            try {
                if ($action === 'set') {
                    $raw = self::str($post, 'media_id');
                    if (preg_match('/^[1-9][0-9]{0,9}$/', $raw) !== 1) {
                        return $this->notice(422, 'Ongeldige foto', 'De gekozen foto is ongeldig. Er is niets gewijzigd.', $selfUrl, 'Terug naar de keuze');
                    }
                    $changed = $admin->set($position, (int)$raw);
                    if ($changed) {
                        $this->log((int)$user['id'], 'home_photo_set', $position . ':' . (int)$raw);
                    }
                    Session::set('flash_home', $changed ? 'De foto is gekozen voor positie ' . $position . '.' : 'Deze foto stond al op positie ' . $position . '.');
                } elseif ($action === 'clear') {
                    $changed = $admin->clear($position);
                    if ($changed) {
                        $this->log((int)$user['id'], 'home_photo_clear', (string)$position);
                    }
                    Session::set('flash_home', $changed ? 'Positie ' . $position . ' is gewist. Op de homepage staat daar nu geen foto.' : 'Positie ' . $position . ' was al leeg.');
                } else {
                    return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $selfUrl, 'Terug naar de keuze');
                }
            } catch (DomainException $e) {
                return $this->notice(422, 'Niet opgeslagen', $e->getMessage() . ' Er is niets gewijzigd.', $selfUrl, 'Terug naar de keuze');
            } catch (Throwable $e) {
                error_log('Homepage-foto: ' . $e->getMessage());
                return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', $selfUrl, 'Terug naar de keuze');
            }
            return $this->redirect(303, $overviewUrl);
        }

        $list = $admin->picker($get, $this->languages());
        return $this->page('homepage-photo', [
            'title' => 'Foto kiezen voor positie ' . $position,
            'position' => $position,
            'current' => $admin->position($position),
            'overviewUrl' => $overviewUrl,
            'selfUrl' => $selfUrl,
            'rows' => $list['rows'],
            'total' => $list['total'],
            'page' => $list['page'],
            'pages' => $list['pages'],
            'filters' => $list['filters'],
            'categories' => $list['categories'],
            'perPage' => $list['perPage'],
            'scripts' => ['admin-media.js'],
            'connect' => true,
            'taken' => $list['taken'],
        ]);
    }

    // ------------------------------------------------------------------ contactgegevens (ronde 2)

    /**
     * Slaat de contactgegevens op (bij de Contact-pagina). Alleen via POST, ingelogd, met CSRF-token. Bij een fout wordt
     * niets opgeslagen en toont de editor de fouten.
     *
     * @param array<string, mixed> $post
     */
    private function contactSave(string $method, PageAdmin $admin, string $lang, array $post, int $userId): array
    {
        $editorUrl = self::BASE . 'paginas/contact/' . $lang . '/';
        if ($admin->editor('contact', $lang) === null) {
            return $this->notice(409, 'Pagina nog niet in de database', 'Deze pagina staat nog niet in de database. Draai in de Terminal: php scripts/seed-content.php', self::BASE . 'paginas/', 'Terug naar de pagina\'s');
        }
        if ($method !== 'POST') {
            return $this->redirect(303, $editorUrl);
        }

        $contact = new ContactAdmin($this->pdo);
        $result = $contact->validate($post);
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->pageForm($admin, 'contact', $lang, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
        }
        if ($result['errors'] !== []) {
            return $this->pageForm($admin, 'contact', $lang, $result['old'], $result['errors'], 'Er is niets opgeslagen. Controleer de gemarkeerde contactgegevens (' . count($result['errors']) . ').', 422);
        }
        try {
            $changed = $contact->save($result['values']);
            if ($changed > 0) {
                $this->log($userId, 'contact_saved', (string)$changed);
            }
        } catch (Throwable $e) {
            error_log('Paginabeheer contactgegevens: ' . $e->getMessage());
            return $this->pageForm($admin, 'contact', $lang, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
        }
        Session::set('flash_page', $changed > 0 ? 'De contactgegevens zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
        return $this->redirect(303, $editorUrl);
    }

    // ------------------------------------------------------------------ categorieen (ronde 2)

    /**
     * Mediacategorieen beheren. Alleen ingelogd, met CSRF-token bij elke wijziging.
     *
     * @param list<string> $segments wat er na /beheer/categorieen/ komt: [], [nieuw], [id] of [id, verwijderen]
     * @param array<string, mixed> $post
     */
    private function categories(string $method, array $segments, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }
        $admin = new CategoryAdmin($this->pdo, $this->languages());
        $base = self::BASE . 'categorieen/';
        $userId = (int)$user['id'];
        $count = count($segments);

        if ($count === 0) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $base, 'Naar de categorieën');
            }
            return $this->page('categories', [
                'title' => 'Categorieën',
                'rows' => $admin->overview(),
                'languages' => $admin->languages(),
                'flash' => (string)Session::pull('flash_category', ''),
                'scripts' => ['admin-sort.js'],
            ]);
        }

        if ($count === 1 && $segments[0] === 'volgorde') {
            if ($method !== 'POST') {
                return $this->redirect(302, $base);
            }
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $base, 'Terug naar de categorieën');
            }
            $ids = Order::fromPost($post);
            if ($ids === null) {
                return $this->notice(422, 'Ongeldige volgorde', 'De volgorde is ongeldig. Er is niets gewijzigd.', $base, 'Terug naar de categorieën');
            }
            try {
                $admin->reorder($ids);
            } catch (DomainException $e) {
                return $this->notice(409, 'Niet opgeslagen', $e->getMessage(), $base, 'Terug naar de categorieën');
            } catch (Throwable $e) {
                error_log('Categoriebeheer volgorde: ' . $e->getMessage());
                return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd.', $base, 'Terug naar de categorieën');
            }
            $this->log($userId, 'category_order', '');
            Session::set('flash_category', 'De volgorde is opgeslagen.');
            return $this->redirect(303, $base);
        }

        if ($count === 1 && $segments[0] === 'nieuw') {
            if ($method !== 'POST') {
                return $this->categoryForm($admin, null, [], [], '', 200);
            }
            $result = $admin->validate($post, null);
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->categoryForm($admin, null, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
            }
            if ($result['errors'] !== []) {
                return $this->categoryForm($admin, null, $result['old'], $result['errors'], 'Er is niets opgeslagen. Controleer de gemarkeerde velden (' . count($result['errors']) . ').', 422);
            }
            try {
                $id = $admin->create($result['values']);
                $this->log($userId, 'category_created', (string)$id);
            } catch (Throwable $e) {
                error_log('Categoriebeheer: ' . $e->getMessage());
                return $this->categoryForm($admin, null, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
            }
            Session::set('flash_category', 'De categorie is toegevoegd. Hij staat nu als tabblad op de portfoliopagina.');
            return $this->redirect(303, $base);
        }

        if ($count > 2 || preg_match('/^[1-9][0-9]{0,9}$/', $segments[0]) !== 1 || !$admin->isCategory((int)$segments[0])) {
            return $this->notice(404, 'Categorie niet gevonden', 'Deze categorie bestaat niet.', $base, 'Naar de categorieën');
        }
        $id = (int)$segments[0];
        $category = $admin->find($id);
        if ($category === null) {
            return $this->notice(404, 'Categorie niet gevonden', 'Deze categorie bestaat niet.', $base, 'Naar de categorieën');
        }

        if ($count === 2 && $segments[1] === 'zichtbaarheid') {
            if ($method !== 'POST') {
                return $this->redirect(302, $base);
            }
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $base, 'Terug naar de categorieën');
            }
            $visible = self::str($post, 'zichtbaar');
            if ($visible !== '0' && $visible !== '1') {
                return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $base, 'Terug naar de categorieën');
            }
            try {
                if ($admin->setVisible($id, $visible === '1')) {
                    $this->log($userId, $visible === '1' ? 'category_shown' : 'category_hidden', (string)$id);
                    Session::set('flash_category', $visible === '1' ? 'De categorie is zichtbaar op de website.' : 'De categorie is verborgen. Foto\'s en koppelingen zijn bewaard.');
                }
            } catch (DomainException $e) {
                return $this->notice(403, 'Niet gewijzigd', $e->getMessage(), $base, 'Terug naar de categorieën');
            } catch (Throwable $e) {
                error_log('Categoriebeheer zichtbaarheid: ' . $e->getMessage());
                return $this->notice(500, 'Opslaan mislukt', 'Opslaan is mislukt. Er is niets gewijzigd.', $base, 'Terug naar de categorieën');
            }
            return $this->redirect(303, $base);
        }

        if ($count === 2) {
            if ($segments[1] !== 'verwijderen') {
                return $this->notice(404, 'Categorie niet gevonden', 'Deze categorie bestaat niet.', $base, 'Naar de categorieën');
            }
            if ($method !== 'POST') {
                return $this->page('category-delete', ['title' => 'Categorie verwijderen', 'category' => $category]);
            }
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets verwijderd. Probeer het opnieuw.', $base, 'Terug naar de categorieën');
            }
            try {
                $admin->delete($id);
                $this->log($userId, 'category_deleted', (string)$id);
            } catch (DomainException $e) {
                return $this->notice(422, 'Niet verwijderd', $e->getMessage() . ' Er is niets verwijderd.', $base, 'Terug naar de categorieën');
            } catch (Throwable $e) {
                error_log('Categoriebeheer: ' . $e->getMessage());
                return $this->notice(500, 'Verwijderen mislukt', 'Verwijderen is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', $base, 'Terug naar de categorieën');
            }
            Session::set('flash_category', 'De categorie is verwijderd. Er zijn geen foto\'s verloren gegaan.');
            return $this->redirect(303, $base);
        }

        if ($category['locked']) {
            return $this->notice(403, 'Vergrendelde categorie', 'Deze verborgen categorie wordt door de import gebruikt en kan niet worden gewijzigd.', $base, 'Terug naar de categorieën');
        }
        if ($method !== 'POST') {
            return $this->categoryForm($admin, $category, [], [], '', 200);
        }
        $result = $admin->validate($post, $id);
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->categoryForm($admin, $category, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
        }
        if ($result['errors'] !== []) {
            return $this->categoryForm($admin, $category, $result['old'], $result['errors'], 'Er is niets opgeslagen. Controleer de gemarkeerde velden (' . count($result['errors']) . ').', 422);
        }
        try {
            $changed = $admin->update($id, $result['values']);
            if ($changed > 0) {
                $this->log($userId, 'category_saved', (string)$id);
            }
        } catch (Throwable $e) {
            error_log('Categoriebeheer: ' . $e->getMessage());
            return $this->categoryForm($admin, $category, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
        }
        Session::set('flash_category', $changed > 0 ? 'De wijzigingen zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
        return $this->redirect(303, $base);
    }

    /**
     * @param array<string, mixed>|null $category
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function categoryForm(CategoryAdmin $admin, ?array $category, array $old, array $errors, string $formError, int $status): array
    {
        return $this->page('category-edit', [
            'title' => $category === null ? 'Nieuwe categorie' : 'Categorie bewerken',
            'category' => $category,
            'languages' => $admin->languages(),
            'old' => $old,
            'errors' => $errors,
            'formError' => $formError,
        ], $status);
    }

    /** @param array<string, mixed> $post */
    private function mediaCategories(int $id, array $post, int $userId): array
    {
        $back = self::BASE . 'media/' . $id . '/';
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $back, 'Terug naar de foto');
        }
        $ids = [];
        foreach ((array)($post['categorie'] ?? []) as $raw) {
            if (is_string($raw) && preg_match('/^[1-9][0-9]{0,9}$/', $raw) === 1) {
                $ids[] = (int)$raw;
            }
        }
        try {
            $result = (new CategoryAdmin($this->pdo, $this->languages()))->setPhotoCategories($id, $ids);
        } catch (Throwable $e) {
            error_log('Mediabeheer categorieen: ' . $e->getMessage());
            Session::set('flash_media', 'Opslaan is mislukt. Er is niets gewijzigd.');
            return $this->redirect(303, $back);
        }
        if ($result['added'] + $result['removed'] > 0) {
            $this->log($userId, 'photo_categories', $id . ':+' . $result['added'] . '-' . $result['removed']);
            Session::set('flash_media', 'De categorieën van de foto zijn opgeslagen.');
        } else {
            Session::set('flash_media', 'Er is niets gewijzigd.');
        }
        return $this->redirect(303, $back);
    }

    // ------------------------------------------------------------------ boeken, publicaties, prijzen en exposities (ronde 2)

    /**
     * @param list<string> $segments wat er na /beheer/lijsten/ komt: [], [soort, nieuw], [id], [id, actie] of [id, verwijderen]
     * @param array<string, mixed> $post
     */
    private function records(string $method, array $segments, array $post): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            return $this->redirect(302, self::BASE . 'inloggen/');
        }
        $admin = new RecordAdmin($this->pdo, $this->languages());
        $base = self::BASE . 'lijsten/';
        $userId = (int)$user['id'];
        $count = count($segments);

        if (!$admin->ready()) {
            return $this->notice(409, 'Nog niet beschikbaar', 'Dit onderdeel heeft een databasemigratie nodig. Draai in de Terminal: php scripts/seed-content.php', self::BASE, 'Naar het beheer');
        }
        try {
            $admin->ensureSource();
        } catch (Throwable $e) {
            error_log('Lijstenbeheer: ' . $e->getMessage());
            return $this->notice(500, 'Overnemen mislukt', 'De bestaande lijsten konden niet worden overgenomen. Er is niets gewijzigd.', self::BASE, 'Naar het beheer');
        }
        $notFound = fn(): array => $this->notice(404, 'Niet gevonden', 'Dit item of deze soort bestaat niet.', $base, 'Naar de lijsten');

        if ($count === 0) {
            if ($method !== 'GET') {
                return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $base, 'Naar de lijsten');
            }
            return $this->page('records', [
                'title' => 'Boeken, publicaties, prijzen en exposities',
                'groups' => RecordAdmin::GROUPS,
                'items' => $admin->overview(),
                'languages' => $admin->languages(),
                'flash' => (string)Session::pull('flash_record', ''),
            ]);
        }

        if ($count === 2 && $segments[1] === 'nieuw') {
            $group = RecordAdmin::groupForSlug($segments[0]);
            if ($group === null) {
                return $notFound();
            }
            if ($method !== 'POST') {
                return $this->recordForm($admin, $group, null, [], [], '', 200);
            }
            $result = $admin->validate($post);
            if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                return $this->recordForm($admin, $group, null, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
            }
            if ($result['errors'] !== []) {
                return $this->recordForm($admin, $group, null, $result['old'], $result['errors'], 'Er is niets opgeslagen. Controleer de gemarkeerde velden (' . count($result['errors']) . ').', 422);
            }
            try {
                $id = $admin->create($group, $result['values']);
                $this->log($userId, 'record_created', $group . ':' . $id);
            } catch (Throwable $e) {
                error_log('Lijstenbeheer: ' . $e->getMessage());
                return $this->recordForm($admin, $group, null, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
            }
            Session::set('flash_record', 'Het item is toegevoegd.');
            return $this->redirect(303, $base);
        }

        if ($count > 2 || preg_match('/^[1-9][0-9]{0,9}$/', $segments[0]) !== 1) {
            return $notFound();
        }
        $id = (int)$segments[0];
        $item = $admin->find($id);
        if ($item === null) {
            return $notFound();
        }

        if ($count === 2) {
            if ($segments[1] === 'actie') {
                if ($method !== 'POST') {
                    return $this->notice(405, 'Niet toegestaan', 'Deze actie is niet toegestaan.', $base, 'Naar de lijsten');
                }
                if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                    return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets gewijzigd. Probeer het opnieuw.', $base, 'Terug naar de lijsten');
                }
                $action = self::str($post, 'action');
                if ($action !== 'up' && $action !== 'down') {
                    return $this->notice(422, 'Onbekende actie', 'Deze actie bestaat niet.', $base, 'Terug naar de lijsten');
                }
                try {
                    $done = $admin->move($id, $action);
                } catch (Throwable $e) {
                    error_log('Lijstenbeheer: ' . $e->getMessage());
                    Session::set('flash_record', 'De actie is mislukt. Er is niets gewijzigd.');
                    return $this->redirect(303, $base);
                }
                if ($done) {
                    $this->log($userId, 'record_' . $action, (string)$id);
                }
                Session::set('flash_record', $done ? 'De volgorde is aangepast.' : 'Er is niets gewijzigd.');
                return $this->redirect(303, $base);
            }
            if ($segments[1] === 'verwijderen') {
                if ($method !== 'POST') {
                    return $this->page('record-delete', ['title' => 'Item verwijderen', 'item' => $item, 'groupLabel' => RecordAdmin::GROUPS[$item['group']][2]]);
                }
                if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
                    return $this->notice(403, 'Formulier verlopen', 'Het formulier is verlopen. Er is niets verwijderd. Probeer het opnieuw.', $base, 'Terug naar de lijsten');
                }
                try {
                    $admin->delete($id);
                    $this->log($userId, 'record_deleted', $item['group'] . ':' . $id);
                } catch (Throwable $e) {
                    error_log('Lijstenbeheer: ' . $e->getMessage());
                    return $this->notice(500, 'Verwijderen mislukt', 'Verwijderen is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', $base, 'Terug naar de lijsten');
                }
                Session::set('flash_record', 'Het item is verwijderd.');
                return $this->redirect(303, $base);
            }
            return $notFound();
        }

        if ($method !== 'POST') {
            return $this->recordForm($admin, $item['group'], $item, [], [], '', 200);
        }
        $result = $admin->validate($post);
        if (!Csrf::valid($post[Csrf::FIELD] ?? null)) {
            return $this->recordForm($admin, $item['group'], $item, $result['old'], [], 'Het formulier is verlopen. Er is niets opgeslagen. Probeer het opnieuw.', 403);
        }
        if ($result['errors'] !== []) {
            return $this->recordForm($admin, $item['group'], $item, $result['old'], $result['errors'], 'Er is niets opgeslagen. Controleer de gemarkeerde velden (' . count($result['errors']) . ').', 422);
        }
        try {
            $changed = $admin->update($id, $result['values']);
            if ($changed) {
                $this->log($userId, 'record_saved', $item['group'] . ':' . $id);
            }
        } catch (Throwable $e) {
            error_log('Lijstenbeheer: ' . $e->getMessage());
            return $this->recordForm($admin, $item['group'], $item, $result['old'], [], 'Opslaan is mislukt. Er is niets gewijzigd. Probeer het later opnieuw.', 500);
        }
        Session::set('flash_record', $changed ? 'De wijzigingen zijn opgeslagen.' : 'Er waren geen wijzigingen om op te slaan.');
        return $this->redirect(303, $base);
    }

    /**
     * @param array<string, mixed>|null $item
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function recordForm(RecordAdmin $admin, string $group, ?array $item, array $old, array $errors, string $formError, int $status): array
    {
        return $this->page('record-edit', [
            'title' => $item === null ? 'Nieuw item: ' . RecordAdmin::GROUPS[$group][0] : 'Item bewerken',
            'group' => $group,
            'groupInfo' => RecordAdmin::GROUPS[$group],
            'item' => $item,
            'languages' => $admin->languages(),
            'old' => $old,
            'errors' => $errors,
            'formError' => $formError,
        ], $status);
    }


    private function mediaNotFound(): array
    {
        return $this->notice(404, 'Foto niet gevonden', 'Deze foto bestaat niet.', self::BASE . 'media/', 'Naar de media');
    }

    private function servicesNotFound(): array
    {
        return $this->notice(404, 'Dienst niet gevonden', 'Deze dienst bestaat niet.', self::BASE . 'diensten/', 'Naar de diensten');
    }

    private function pagesNotFound(): array
    {
        return $this->notice(404, 'Pagina niet gevonden', 'Deze pagina of taal bestaat niet.', self::BASE . 'paginas/', 'Naar de pagina\'s');
    }

    private function log(int $userId, string $event, string $detail): void
    {
        try {
            $insert = $this->pdo->prepare('INSERT INTO admin_log (user_id, event, detail, ip_hash, created_at) VALUES (?, ?, ?, ?, ?)');
            $insert->execute([$userId, $event, mb_substr($detail, 0, 255), Security::ipHash(), gmdate('Y-m-d H:i:s')]);
        } catch (Throwable) {
            // Het logboek mag het opslaan nooit blokkeren.
        }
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
        return ['status' => $status, 'headers' => $this->headers($data), 'body' => $body];
    }

    /**
     * Standaard beveiligingsheaders. Een pagina die een eigen script aanvraagt (data['scripts']) krijgt in de
     * Content-Security-Policy script-src voor de eigen site. connect-src voor de eigen site komt er alleen bij als de pagina
     * dat vraagt (data['connect'], nu alleen het mediaoverzicht voor het live zoeken). Inline scripts blijven geblokkeerd
     * en alle andere pagina's houden de strikte standaard. Scripts van de editor (pagina-editor, alleen bij rich-textvelden)
     * vragen geen connect-src.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function headers(array $data): array
    {
        if (empty($data['scripts'])) {
            return self::HEADERS;
        }
        $allow = "default-src 'none'; script-src 'self';" . (!empty($data['connect']) ? " connect-src 'self';" : '');
        return array_map(
            static fn(string $line): string => str_starts_with($line, 'Content-Security-Policy:')
                ? str_replace("default-src 'none';", $allow, $line)
                : $line,
            self::HEADERS
        );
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
