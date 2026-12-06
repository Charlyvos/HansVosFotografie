<?php
declare(strict_types=1);

/**
 * Automatische controles voor mijlpaal 2b: centraal paginabeheer (overzicht, editor, validatie, opslaan,
 * toegang, CSRF) en het behoud van de bestaande inhoud en de publieke website.
 * Gebruik: php tests/pages.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * De vergelijking met de nulmeting van de oorspronkelijke site doe je apart met: php tests/baseline.php --check
 * Wat hier NIET getest wordt: de weergave in een echte browser (zie de handmatige controle in docs/CMS.md).
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\PageAdmin;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Router;
use App\Core\Session;

$failures = 0;
$total = 0;

function check(string $name, bool $ok): void
{
    global $failures, $total;
    $total++;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? '  ok      ' : '  MISLUKT ') . $name . "\n";
}

function rrmdir(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    foreach (scandir($directory) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $directory . '/' . $item;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($directory);
}

function scalar(PDO $pdo, string $sql): int
{
    return (int)$pdo->query($sql)->fetchColumn();
}

function text(PDO $pdo, string $sql): string
{
    $value = $pdo->query($sql)->fetchColumn();
    return $value === false || $value === null ? '' : (string)$value;
}

/** Hele inhoud van de paginatabellen als een vergelijkbare tekst. */
function snapshot(PDO $pdo): string
{
    $all = [];
    foreach (['pages', 'page_translations', 'page_content', 'page_items', 'page_item_translations'] as $table) {
        $rows = array_map(static fn(array $row): string => (string)json_encode($row), $pdo->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $all[$table] = $rows;
    }
    return md5((string)json_encode($all));
}

/** Een gedeelte van de paginatabellen: alleen de inhoud van een taal bij page_content. */
function contentSnapshot(PDO $pdo, string $where): string
{
    $rows = array_map(static fn(array $row): string => (string)json_encode($row), $pdo->query('SELECT * FROM page_content WHERE ' . $where)->fetchAll(PDO::FETCH_ASSOC));
    sort($rows);
    return md5((string)json_encode($rows));
}

function esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalizeHtml(string $html): string
{
    $html = (string)preg_replace('/(name="ft" value=")[^"]*(")/', '$1TOKEN$2', $html);
    return (string)preg_replace('/\?v=\d+/', '?v=0', $html);
}

/** @return array<string, string> */
function renderAll(PDO $pdo, Router $router): array
{
    Content::useConnection($pdo);
    $pages = new PageController($router);
    $out = [];
    foreach (array_keys((array)require base_path('config/routes.php')) as $key) {
        foreach (['nl', 'en'] as $lang) {
            $out[$key . '.' . $lang] = normalizeHtml($pages->show((string)$key, $lang));
        }
    }
    return $out;
}

$work = sys_get_temp_dir() . '/hansvos-pages-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'pages-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
(new Migrator(Database::connection(), 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4; // alleen in de tests: snel hashen

$good = 'Zomerwind-4471-boven';
$counter = 0;

/** Nieuwe database met migraties, optioneel met de beginwaarden uit het seed-script. */
$fresh = static function (bool $seed = true) use ($work, &$counter): PDO {
    $counter++;
    Session::useMemory();
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/t' . $counter . '.sqlite']]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    if ($seed) {
        (new ContentSeeder($pdo))->run();
    }
    Content::useConnection($pdo);
    return $pdo;
};

/** Maakt een beheerder aan en logt in. */
$loggedIn = static function (PDO $pdo) use ($good): AdminController {
    AdminUsers::create($pdo, 'hans', $good, 'Hans Vos');
    $ctl = new AdminController($pdo);
    $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $good]);
    return $ctl;
};

/** Het formulier zoals de browser het zou versturen, met de huidige waarden uit de editor. */
$form = static function (PDO $pdo, string $page, string $lang): array {
    $editor = (new PageAdmin($pdo))->editor($page, $lang);
    $post = [
        '_csrf' => Csrf::token(),
        'title' => $editor['meta']['title'],
        'seo_title' => $editor['meta']['seo_title'],
        'seo_description' => $editor['meta']['seo_description'],
        'f' => [],
        'i' => [],
    ];
    foreach ($editor['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            $post['f'][$field['key']] = $field['value'];
        }
    }
    foreach ($editor['items'] as $group => $items) {
        foreach ($items as $item) {
            $post['i'][$group][$item['key']] = ['title' => $item['title'], 'body' => $item['body']];
        }
    }
    return $post;
};

$lang = [
    'nl' => (array)require base_path('lang/nl.php'),
    'en' => (array)require base_path('lang/en.php'),
];
$schema = Content::schema();
$router = Router::fromConfig();
$pageId = static fn(PDO $pdo, string $key): int => scalar($pdo, "SELECT id FROM pages WHERE page_key = '" . $key . "'");

try {
    // ------------------------------------------------------------ toegang
    echo "Toegang\n";
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $before = snapshot($pdo);

    $r = $ctl->handle('GET', '/beheer/paginas/', [], []);
    check('Paginaoverzicht zonder inloggen stuurt naar het inlogformulier', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('GET', '/beheer/paginas/about/nl/', [], []);
    check('Editor zonder inloggen stuurt naar het inlogformulier', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('GET', '/beheer/paginas/about/', [], []);
    check('Pagina zonder taal en zonder inloggen stuurt naar het inlogformulier', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('GET', '/beheer/paginas/bestaat-niet/nl/', [], []);
    check('Onbekende pagina zonder inloggen geeft niets prijs (ook een doorverwijzing)', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');

    $attack = ['_csrf' => Csrf::token(), 'title' => 'GEHACKT', 'seo_title' => '', 'seo_description' => '', 'f' => ['about.intro_1' => 'GEHACKT'], 'i' => []];
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $attack);
    check('Opslaan zonder ingelogd te zijn wordt geweigerd, ook met een geldig token', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/' && snapshot($pdo) === $before);

    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);
    $pdo->exec('UPDATE users SET is_active = 0');
    $ctl2 = new AdminController($pdo);
    $r = $ctl2->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => Csrf::token(), 'title' => 'X', 'f' => ['about.intro_1' => 'X']]);
    check('Een beheerder die is uitgezet kan niets meer opslaan', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/' && snapshot($pdo) === $before);

    // ------------------------------------------------------------ overzicht
    echo "\nPaginaoverzicht\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $r = $ctl->handle('GET', '/beheer/paginas/', [], []);
    $body = (string)$r['body'];
    check('Het overzicht opent voor een ingelogde beheerder', $r['status'] === 200 && str_contains($body, '<h1>Pagina\'s</h1>'));
    $headers = implode("\n", $r['headers']);
    check('Beheerpagina\'s: geen cache, noindex, geen inkaderen', str_contains($headers, 'Cache-Control: no-store') && str_contains($headers, 'X-Robots-Tag: noindex, nofollow') && str_contains($headers, 'X-Frame-Options: DENY'));

    $namesOk = true;
    foreach (array_keys($schema) as $key) {
        $namesOk = $namesOk && str_contains($body, esc((string)$lang['nl']['nav'][$key]));
    }
    check('Alle zeven pagina\'s staan in het overzicht, met hun naam', $namesOk && substr_count($body, 'btn btn--small') === 7 && count($schema) === 7);
    check('De 404-pagina staat niet in het overzicht en is niet bewerkbaar', !str_contains($body, '/beheer/paginas/404/'));
    check('Elke pagina heeft een bewerkactie naar de editor', str_contains($body, 'href="/beheer/paginas/home/"') && str_contains($body, 'href="/beheer/paginas/services/"') && str_contains($body, 'href="/beheer/paginas/workshops/"'));
    check('Paginatypen worden getoond', str_contains($body, 'Homepage') && str_contains($body, 'Diensten (zes onderdelen)') && str_contains($body, 'Contact (formulier)'));
    check('Nederlands en Engels: alles aanwezig bij elke pagina (14 keer)', substr_count($body, 'Aanwezig') === 14 && !str_contains($body, 'Onvolledig'));
    check('Status: zeven pagina\'s gepubliceerd', substr_count($body, 'Gepubliceerd') === 7);
    check('Home en Contact zijn als systeempagina herkenbaar', substr_count($body, 'Systeempagina') === 2);
    check('Het overzicht heeft een link vanuit de beheerbalk en het dashboard', str_contains($body, 'class="admin-bar__nav"') && str_contains((string)$ctl->handle('GET', '/beheer/', [], [])['body'], 'href="/beheer/paginas/"'));
    $r = $ctl->handle('POST', '/beheer/paginas/', [], ['_csrf' => Csrf::token()]);
    check('POST naar het overzicht is niet toegestaan', $r['status'] === 405);
    $r = $ctl->handle('DELETE', '/beheer/paginas/', [], []);
    check('Andere methoden geven 405', $r['status'] === 405);

    $overview = (new PageAdmin($pdo))->overview();
    check('Het overzicht volgt de volgorde van het schema', array_column($overview, 'key') === ['home', 'portfolio', 'about', 'services', 'prints', 'workshops', 'contact']);
    $homeFields = count($schema['home']['fields']);
    check('Aantal velden per pagina klopt met het schema', $overview[0]['langs']['nl']['total'] === $homeFields && $overview[0]['langs']['nl']['filled'] === $homeFields && $overview[3]['langs']['en']['total'] === count($schema['services']['fields']) + 6);

    // Ontbrekende Engelse inhoud
    $pdo->exec("DELETE FROM page_content WHERE lang = 'en' AND field_key = 'home.hero.cta'");
    $body = (string)$ctl->handle('GET', '/beheer/paginas/', [], [])['body'];
    check('Ontbrekende Engelse inhoud wordt als onvolledig getoond, Nederlands blijft aanwezig', substr_count($body, 'Onvolledig') === 1 && str_contains($body, ($homeFields - 1) . ' van ' . $homeFields) && substr_count($body, 'Aanwezig') === 13);

    // Veilige weergave
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $pdo->exec("UPDATE page_translations SET title = '<script>alert(1)</script>' WHERE lang = 'nl' AND page_id = " . $pageId($pdo, 'about'));
    $pdo->exec("UPDATE pages SET page_type = '<b>vreemd</b>' WHERE page_key = 'prints'");
    $body = (string)$ctl->handle('GET', '/beheer/paginas/', [], [])['body'];
    check('Paginanaam en paginatype worden veilig weergegeven (geen XSS)', !str_contains($body, '<script>alert(1)') && str_contains($body, '&lt;script&gt;alert(1)') && !str_contains($body, '<b>vreemd</b>') && str_contains($body, '&lt;b&gt;vreemd&lt;/b&gt;'));

    // Pagina's zonder paginatype
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $pdo->exec("INSERT INTO pages (page_key, page_type) VALUES ('privacy', 'standard')");
    $body = (string)$ctl->handle('GET', '/beheer/paginas/', [], [])['body'];
    check('Een pagina in de database zonder paginatype wordt getoond maar is niet bewerkbaar', str_contains($body, 'privacy') && str_contains($body, 'Geen paginatype') && str_contains($body, 'Niet bewerkbaar') && !str_contains($body, '/beheer/paginas/privacy/'));
    $r = $ctl->handle('GET', '/beheer/paginas/privacy/nl/', [], []);
    check('Een onbekend paginatype kan niet worden bewerkt (404)', $r['status'] === 404);
    $r = $ctl->handle('POST', '/beheer/paginas/privacy/nl/', [], ['_csrf' => Csrf::token(), 'title' => 'X', 'f' => ['x' => 'y']]);
    check('Opslaan voor een onbekend paginatype geeft 404 en schrijft niets', $r['status'] === 404 && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_key = 'x'") === 0);

    // Nog niet geseed
    $pdo = $fresh(false);
    $ctl = $loggedIn($pdo);
    $body = (string)$ctl->handle('GET', '/beheer/paginas/', [], [])['body'];
    check('Zonder seed-inhoud: alle pagina\'s als \'niet in de database\' met uitleg', substr_count($body, 'Niet in de database') === 14 && str_contains($body, 'php scripts/seed-content.php'));
    $r = $ctl->handle('GET', '/beheer/paginas/about/nl/', [], []);
    check('Editor voor een pagina die nog niet is geseed: duidelijke melding (409)', $r['status'] === 409 && str_contains((string)$r['body'], 'seed-content.php'));
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => Csrf::token(), 'title' => 'X', 'f' => ['about.intro_1' => 'X']]);
    check('Opslaan voor een pagina die nog niet is geseed schrijft niets', $r['status'] === 409 && scalar($pdo, 'SELECT COUNT(*) FROM pages') === 0 && scalar($pdo, 'SELECT COUNT(*) FROM page_content') === 0);

    // ------------------------------------------------------------ editor
    echo "\nPagina-editor\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);

    $r = $ctl->handle('GET', '/beheer/paginas/about/', [], []);
    check('Pagina zonder taal gaat naar de Nederlandse editor', $r['status'] === 302 && $r['location'] === '/beheer/paginas/about/nl/');
    foreach (['/beheer/paginas/bestaat-niet/nl/', '/beheer/paginas/404/nl/', '/beheer/paginas/about/fr/', '/beheer/paginas/about/nl/extra/', '/beheer/paginas/../nl/', '/beheer/paginas/ABOUT/nl/'] as $url) {
        $r = $ctl->handle('GET', $url, [], []);
        check('Ongeldig adres geeft 404: ' . $url, $r['status'] === 404);
    }
    check('PageAdmin kent geen 404-pagina en geen onbekende sleutels', !(new PageAdmin($pdo))->isPage('404') && !(new PageAdmin($pdo))->isPage('home/../x') && (new PageAdmin($pdo))->isPage('home'));

    $r = $ctl->handle('GET', '/beheer/paginas/home/nl/', [], []);
    $body = (string)$r['body'];
    check('Editor opent met formulier, actie en CSRF-token', $r['status'] === 200 && str_contains($body, 'action="/beheer/paginas/home/nl/"') && str_contains($body, 'method="post"') && str_contains($body, 'name="_csrf" value="' . Csrf::token() . '"'));
    check('Elk veld heeft een duidelijk label', str_contains($body, '<label for="f-field-home-hero-line1">Titel, regel 1</label>') && str_contains($body, 'Knoptekst'));
    check('Alleen de velden van de homepage: niet die van Over Hans', str_contains($body, 'name="f[home.hero.line1]"') && !str_contains($body, 'name="f[about.intro_1]"') && !str_contains($body, 'name="i['));
    check('Korte tekst is een invoerveld, lange tekst een tekstvak', str_contains($body, 'type="text" maxlength="255" value="' . esc((string)$lang['nl']['home']['hero']['line1']) . '"') && str_contains($body, '<textarea id="f-field-home-hero-text" name="f[home.hero.text]"'));
    check('Huidige waarden uit de database staan in het formulier', str_contains($body, esc((string)$lang['nl']['home']['hero']['text'])) && str_contains($body, esc((string)$lang['nl']['nav']['home'])));
    check('Taalkeuze met Nederlands als huidige taal', str_contains($body, 'class="lang-tabs"') && str_contains($body, '<a href="/beheer/paginas/home/nl/" aria-current="page">Nederlands</a>') && str_contains($body, 'href="/beheer/paginas/home/en/">Engels</a>'));
    check('Homepage is een systeempagina', str_contains($body, 'Systeempagina'));

    $r = $ctl->handle('GET', '/beheer/paginas/home/en/', [], []);
    $bodyEn = (string)$r['body'];
    check('Engelse editor toont de Engelse inhoud, niet de Nederlandse', str_contains($bodyEn, esc((string)$lang['en']['home']['hero']['text'])) && !str_contains($bodyEn, esc((string)$lang['nl']['home']['hero']['text'])) && str_contains($bodyEn, 'action="/beheer/paginas/home/en/"'));

    $allPages = true;
    $detail = '';
    foreach ($schema as $key => $page) {
        foreach (['nl', 'en'] as $code) {
            $html = (string)$ctl->handle('GET', '/beheer/paginas/' . $key . '/' . $code . '/', [], [])['body'];
            $fieldCount = substr_count($html, 'name="f[');
            $ok = $fieldCount === count($page['fields']) && str_contains($html, 'action="/beheer/paginas/' . $key . '/' . $code . '/"');
            foreach ($schema as $otherKey => $other) {
                if ($otherKey !== $key) {
                    $first = array_key_first($other['fields']);
                    $ok = $ok && !str_contains($html, 'name="f[' . $first . ']"');
                }
            }
            if (!$ok) {
                $allPages = false;
                $detail .= ' ' . $key . '/' . $code;
            }
        }
    }
    check('Alle pagina\'s in NL en EN: precies de velden van dat paginatype' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $allPages);

    $html = (string)$ctl->handle('GET', '/beheer/paginas/services/nl/', [], [])['body'];
    check('Diensten: zes onderdelen met titel en tekst, anker vast', substr_count($html, '][title]"') === 6 && substr_count($html, '][body]"') === 6 && str_contains($html, 'name="i[services][drone][title]"') && str_contains($html, '<code>#dronefotografie</code>') && str_contains($html, 'name="f[services.intro]"'));
    $html = (string)$ctl->handle('GET', '/beheer/paginas/services/en/', [], [])['body'];
    check('Diensten (Engels): Engelse titels en ankers', str_contains($html, '<code>#drone-photography</code>') && str_contains($html, 'value="Drone photography"'));
    check('Alleen de dienstenpagina heeft onderdelen', !str_contains((string)$ctl->handle('GET', '/beheer/paginas/portfolio/nl/', [], [])['body'], 'name="i[') && !str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'name="i['));
    check('Over Hans heet nog steeds Stijl, niet Visie', str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], '<legend>Stijl</legend>') && !str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'Visie'));
    check('Portfolio: alleen de tekstvelden, geen beheer van categorieën of foto\'s', substr_count((string)$ctl->handle('GET', '/beheer/paginas/portfolio/nl/', [], [])['body'], 'name="f[') === 2);
    check('Publieke pagina is te openen vanuit de editor', str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'href="/over-hans/" target="_blank" rel="noopener"') && str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/en/', [], [])['body'], 'href="/en/about/"'));

    $pdo->exec("DELETE FROM page_content WHERE lang = 'nl' AND field_key = 'home.hero.cta'");
    $html = (string)$ctl->handle('GET', '/beheer/paginas/home/nl/', [], [])['body'];
    check('Een veld zonder waarde in de database toont de standaardtekst (zoals de site)', str_contains($html, 'name="f[home.hero.cta]" type="text" maxlength="255" value="' . esc((string)$lang['nl']['home']['hero']['cta']) . '"'));

    // ------------------------------------------------------------ opslaan en teruglezen
    echo "\nOpslaan en teruglezen\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $aboutId = $pageId($pdo, 'about');
    $enBefore = contentSnapshot($pdo, "lang = 'en'");
    $otherBefore = contentSnapshot($pdo, 'page_id <> ' . $aboutId);
    $totalNl = count($schema['about']['fields']);

    $post = $form($pdo, 'about', 'nl');
    $post['title'] = 'Over mij';
    $post['seo_title'] = 'Over mij | SEO';
    $post['seo_description'] = 'Nieuwe beschrijving voor zoekmachines.';
    $post['f']['about.intro_1'] = 'Nieuwe eerste alinea.';
    $post['f']['about.style_title'] = 'Eigen stijl';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Opslaan: doorsturen naar de editor (geen dubbele verzending bij vernieuwen)', $r['status'] === 303 && $r['location'] === '/beheer/paginas/about/nl/');
    check('Velden staan in de database', text($pdo, "SELECT field_value FROM page_content WHERE page_id = {$aboutId} AND lang = 'nl' AND field_key = 'about.intro_1'") === 'Nieuwe eerste alinea.' && text($pdo, "SELECT field_value FROM page_content WHERE page_id = {$aboutId} AND lang = 'nl' AND field_key = 'about.style_title'") === 'Eigen stijl');
    check('Paginatitel, SEO-titel en beschrijving staan in de database', text($pdo, "SELECT title FROM page_translations WHERE page_id = {$aboutId} AND lang = 'nl'") === 'Over mij' && text($pdo, "SELECT seo_title FROM page_translations WHERE page_id = {$aboutId} AND lang = 'nl'") === 'Over mij | SEO' && text($pdo, "SELECT seo_description FROM page_translations WHERE page_id = {$aboutId} AND lang = 'nl'") === 'Nieuwe beschrijving voor zoekmachines.');
    check('Alleen gewijzigde velden zijn als bewerkt gemarkeerd, de rest blijft seed', scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE page_id = {$aboutId} AND lang = 'nl' AND origin = 'edited'") === 2 && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE page_id = {$aboutId} AND lang = 'nl' AND origin = 'seed'") === $totalNl - 2);
    check('De Engelse inhoud is onaangeroerd', contentSnapshot($pdo, "lang = 'en'") === $enBefore);
    check('Andere pagina\'s zijn onaangeroerd', contentSnapshot($pdo, 'page_id <> ' . $aboutId) === $otherBefore);
    check('Het aantal velden is gelijk gebleven (geen dubbele rijen)', scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE page_id = {$aboutId} AND lang = 'nl'") === $totalNl);

    $r = $ctl->handle('GET', '/beheer/paginas/about/nl/', [], []);
    $html = (string)$r['body'];
    check('Teruglezen: de editor toont de nieuwe waarden en een succesmelding', str_contains($html, 'De wijzigingen zijn opgeslagen.') && str_contains($html, 'Nieuwe eerste alinea.') && str_contains($html, 'value="Over mij | SEO"') && str_contains($html, 'value="Eigen stijl"'));
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('De succesmelding verschijnt maar een keer', !str_contains($html, 'De wijzigingen zijn opgeslagen.'));
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/en/', [], [])['body'];
    check('Engelse editor toont nog de oorspronkelijke Engelse tekst', str_contains($html, esc((string)$lang['en']['about']['intro_1'])) && !str_contains($html, 'Nieuwe eerste alinea.'));

    $pages = new PageController($router);
    $aboutNl = $pages->show('about', 'nl');
    $aboutEn = $pages->show('about', 'en');
    check('Publieke site (NL): nieuwe tekst, SEO-titel en beschrijving', str_contains($aboutNl, 'Nieuwe eerste alinea.') && str_contains($aboutNl, '<title>Over mij | SEO</title>') && str_contains($aboutNl, 'name="description" content="Nieuwe beschrijving voor zoekmachines."'));
    check('Publieke site (NL): nieuwe paginatitel in het menu en de kop', str_contains($aboutNl, '>Over mij<') && str_contains($pages->show('home', 'nl'), '>Over mij<'));
    check('Publieke site (EN): ongewijzigd', str_contains($aboutEn, esc((string)$lang['en']['about']['intro_1'])) && !str_contains($aboutEn, 'Nieuwe eerste alinea.') && str_contains($aboutEn, '<title>' . esc((string)$lang['en']['nav']['about']) . ' | Hans Vos Fotografie</title>'));
    check('Publieke site: de rest van de pagina is ongewijzigd (Stijl-kopje)', str_contains($aboutNl, 'Eigen stijl'));

    check('Logboek: pagina en taal, nooit de inhoud', scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'page_saved' AND detail = 'about:nl'") === 1 && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE detail LIKE '%Nieuwe%' OR detail LIKE '%Over mij%'") === 0);

    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $form($pdo, 'about', 'nl'));
    $logCount = scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'page_saved'");
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Opnieuw opslaan zonder wijzigingen: melding, geen extra bewerkingen', $r['status'] === 303 && str_contains($html, 'Er waren geen wijzigingen om op te slaan.') && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE page_id = {$aboutId} AND lang = 'nl' AND origin = 'edited'") === 2);

    $post = $form($pdo, 'about', 'nl');
    $post['seo_title'] = '';
    $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Een leeg gemaakte SEO-titel wordt weer de standaardtitel', text($pdo, "SELECT seo_title FROM page_translations WHERE page_id = {$aboutId} AND lang = 'nl'") === '' && scalar($pdo, "SELECT COUNT(*) FROM page_translations WHERE page_id = {$aboutId} AND lang = 'nl' AND seo_title IS NULL") === 1 && str_contains($pages->show('about', 'nl'), '<title>Over mij | Hans Vos Fotografie</title>'));

    // Engels apart bewerken
    $post = $form($pdo, 'about', 'en');
    $post['f']['about.intro_1'] = 'New English paragraph.';
    $ctl->handle('POST', '/beheer/paginas/about/en/', [], $post);
    check('Engelse inhoud wordt apart opgeslagen zonder de Nederlandse te raken', str_contains($pages->show('about', 'en'), 'New English paragraph.') && str_contains($pages->show('about', 'nl'), 'Nieuwe eerste alinea.') && !str_contains($pages->show('about', 'nl'), 'New English paragraph.'));

    // Diensten
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $post = $form($pdo, 'services', 'en');
    $post['i']['services']['drone'] = ['title' => 'Aerial photography', 'body' => 'New drone text.'];
    $post['f']['services.intro_title'] = 'Commissions';
    $r = $ctl->handle('POST', '/beheer/paginas/services/en/', [], $post);
    $droneId = scalar($pdo, "SELECT id FROM page_items WHERE item_key = 'drone'");
    check('Dienst bewerken: opgeslagen in de database, anker ongewijzigd', $r['status'] === 303 && text($pdo, "SELECT title FROM page_item_translations WHERE item_id = {$droneId} AND lang = 'en'") === 'Aerial photography' && text($pdo, "SELECT body FROM page_item_translations WHERE item_id = {$droneId} AND lang = 'en'") === 'New drone text.' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$droneId} AND lang = 'en'") === 'drone-photography');
    check('Alleen die ene dienst is als bewerkt gemarkeerd', scalar($pdo, "SELECT COUNT(*) FROM page_item_translations WHERE origin = 'edited'") === 1 && text($pdo, "SELECT title FROM page_item_translations WHERE item_id = {$droneId} AND lang = 'nl'") === 'Dronefotografie');
    $servicesEn = (new PageController($router))->show('services', 'en');
    $homeEn = (new PageController($router))->show('home', 'en');
    check('Publieke site: nieuwe dienst op de dienstenpagina, in de homepage en in het menu', str_contains($servicesEn, 'Aerial photography') && str_contains($servicesEn, 'New drone text.') && str_contains($servicesEn, 'id="drone-photography"') && str_contains($homeEn, 'Aerial photography') && str_contains($servicesEn, 'href="/en/services/#drone-photography">Aerial photography<'));
    check('Publieke site: Nederlandse diensten ongewijzigd', str_contains((new PageController($router))->show('services', 'nl'), 'Dronefotografie') && str_contains($servicesEn, 'Commissions'));

    // Alle pagina's ongewijzigd opslaan verandert niets
    echo "\nOngewijzigd opslaan\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $renderBefore = renderAll($pdo, $router);
    $before = snapshot($pdo);
    $allSaved = true;
    $detail = '';
    foreach (array_keys($schema) as $key) {
        foreach (['nl', 'en'] as $code) {
            $r = $ctl->handle('POST', '/beheer/paginas/' . $key . '/' . $code . '/', [], $form($pdo, (string)$key, $code));
            if ($r['status'] !== 303) {
                $allSaved = false;
                $detail .= ' ' . $key . '/' . $code . '=' . $r['status'];
            }
        }
    }
    check('Alle pagina\'s in NL en EN worden ongewijzigd zonder fout opgeslagen' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $allSaved);
    check('Ongewijzigd opslaan wijzigt niets in de database (ook niet de oorsprong of datum)', snapshot($pdo) === $before);
    check('Ongewijzigd opslaan wijzigt de publieke pagina\'s niet (alle 14, byte voor byte)', renderAll($pdo, $router) === $renderBefore);

    // Seed verandert niets aan bewerkte inhoud
    $post = $form($pdo, 'workshops', 'nl');
    $post['f']['workshops.cta_button'] = 'Boek nu';
    $ctl->handle('POST', '/beheer/paginas/workshops/nl/', [], $post);
    $seedAgain = (new ContentSeeder($pdo))->run();
    check('Bewerkte inhoud blijft bestaan als het seed-script opnieuw draait', array_sum($seedAgain['created']) === 0 && text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'workshops.cta_button' AND lang = 'nl'") === 'Boek nu');

    // ------------------------------------------------------------ normalisatie
    echo "\nTekstnormalisatie\n";
    check('Een regel: regeleinden en stuurtekens worden een spatie', PageAdmin::normalize("Titel\nmet\r\nregeleinde\x07", false) === 'Titel met regeleinde' && PageAdmin::normalize("  spaties  ", false) === 'spaties');
    check('Meerdere regels: alinea\'s blijven, maximaal een lege regel, geen stuurtekens', PageAdmin::normalize("Een.\r\n\r\n\r\n\r\nTwee.  \r\n\x07Drie.", true) === "Een.\n\nTwee.\nDrie.");
    check('Geen tekst of ongeldige UTF-8 geeft null', PageAdmin::normalize(['x'], false) === null && PageAdmin::normalize(null, true) === null && PageAdmin::normalize("\xC3\x28", false) === null && PageAdmin::normalize(12, false) === null);
    check('Accenten en aanhalingstekens blijven intact', PageAdmin::normalize('Hahnemühle "mooi" & \'goed\' – Zoë', false) === 'Hahnemühle "mooi" & \'goed\' – Zoë');

    // ------------------------------------------------------------ validatie
    echo "\nValidatie\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);

    $post = $form($pdo, 'about', 'nl');
    $post['title'] = 'Zou niet mogen opslaan';
    $post['f']['about.intro_1'] = '';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    $body = (string)$r['body'];
    check('Leeg verplicht veld: geweigerd met foutmelding bij het veld', $r['status'] === 422 && str_contains($body, 'Dit veld mag niet leeg zijn.') && str_contains($body, 'aria-invalid="true"') && str_contains($body, 'Er is niets opgeslagen.'));
    check('Bij een fout blijft alles wat is ingevuld staan', str_contains($body, 'value="Zou niet mogen opslaan"') && str_contains($body, esc((string)$lang['nl']['about']['intro_2'])));
    check('Bij een fout wordt niets opgeslagen (ook niet de geldige velden)', snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.style_title'] = "   \n  ";
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Een veld met alleen spaties telt als leeg', $r['status'] === 422 && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.style_title'] = str_repeat('a', 256);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Te lange korte tekst (256 tekens) wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'hooguit 255 tekens') && snapshot($pdo) === $before);
    $post['f']['about.style_title'] = str_repeat('a', 255);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Precies 255 tekens is toegestaan', $r['status'] === 303);

    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);
    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.intro_1'] = str_repeat('b', 4001);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Te lange lange tekst (4001 tekens) wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'hooguit 4000 tekens') && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['seo_description'] = str_repeat('c', 301);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Te lange beschrijving voor zoekmachines wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'hooguit 300 tekens') && snapshot($pdo) === $before);
    $post = $form($pdo, 'about', 'nl');
    $post['seo_title'] = str_repeat('d', 256);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Te lange SEO-titel wordt geweigerd', $r['status'] === 422 && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['title'] = '  ';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Een lege paginatitel wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'De paginatitel mag niet leeg zijn.') && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    unset($post['f']['about.intro_1']);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Een ontbrekend veld in het formulier wordt een fout (nooit stilzwijgend gewist)', $r['status'] === 422 && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['f'] = 'geen lijst';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Velden die geen lijst zijn geven een nette fout, geen crash', $r['status'] === 422 && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.intro_1'] = ['array', 'in', 'plaats', 'van', 'tekst'];
    $post['title'] = ['x'];
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Een lijst in plaats van tekst geeft een nette fout, geen crash', $r['status'] === 422 && str_contains((string)$r['body'], 'Vul een geldige tekst in.') && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.intro_1'] = "Ongeldig \xC3\x28 teken";
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Ongeldige UTF-8 wordt geweigerd en de pagina blijft werken', $r['status'] === 422 && str_contains((string)$r['body'], 'Vul een geldige tekst in.') && snapshot($pdo) === $before);

    $post = $form($pdo, 'about', 'nl');
    $post['title'] = 'Geldige wijziging';
    $post['f']['about.style_title'] = 'Ook geldig';
    $post['f']['about.drone_title'] = '';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Alles of niets: een fout verhindert ook het opslaan van de geldige velden', $r['status'] === 422 && snapshot($pdo) === $before && str_contains((string)$r['body'], 'value="Ook geldig"'));

    // Fouten bij onderdelen
    $post = $form($pdo, 'services', 'nl');
    $post['i']['services']['bouw'] = ['title' => 'x'];
    $post['i']['services']['construction']['title'] = '';
    unset($post['i']['services']['drone']['body']);
    $r = $ctl->handle('POST', '/beheer/paginas/services/nl/', [], $post);
    $body = (string)$r['body'];
    check('Dienst zonder titel of zonder tekst wordt geweigerd', $r['status'] === 422 && str_contains($body, 'De titel mag niet leeg zijn.') && str_contains($body, 'De tekst mag niet leeg zijn.') && snapshot($pdo) === $before);

    // Onbekende velden
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $homeHero = text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'home.hero.line1' AND lang = 'nl'");
    $rowsBefore = scalar($pdo, 'SELECT COUNT(*) FROM page_content');
    $post = $form($pdo, 'about', 'nl');
    $post['f']['evil.key'] = 'ongewenst';
    $post['f']['home.hero.line1'] = 'GEHACKT';
    $post['i']['services']['drone'] = ['title' => 'GEHACKT', 'body' => 'GEHACKT'];
    $post['i']['onbekend']['x'] = ['title' => 'GEHACKT', 'body' => 'GEHACKT'];
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Onbekende velden en velden van andere pagina\'s worden genegeerd', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_key = 'evil.key'") === 0 && text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'home.hero.line1' AND lang = 'nl'") === $homeHero && scalar($pdo, 'SELECT COUNT(*) FROM page_content') === $rowsBefore && scalar($pdo, "SELECT COUNT(*) FROM page_item_translations WHERE title = 'GEHACKT'") === 0);

    // Een fout in de database draait alles terug
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $pdo->exec("CREATE TRIGGER test_blokkeer BEFORE UPDATE ON page_item_translations BEGIN SELECT RAISE(ABORT, 'test'); END");
    $before = snapshot($pdo);
    $post = $form($pdo, 'services', 'nl');
    $post['f']['services.intro_title'] = 'Nieuwe titel';
    $post['i']['services']['drone']['title'] = 'Nieuwe dienst';
    $r = $ctl->handle('POST', '/beheer/paginas/services/nl/', [], $post);
    check('Databasefout tijdens opslaan: melding en alles teruggedraaid', $r['status'] === 500 && str_contains((string)$r['body'], 'Opslaan is mislukt') && snapshot($pdo) === $before);

    // Speciale tekens en XSS
    echo "\nVeiligheid\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.style_title'] = '<script>alert(1)</script>';
    $post['f']['about.style_text'] = 'Hij zei "hallo" en \'dag\' & <b>vet</b>';
    $post['title'] = '"><img src=x onerror=alert(1)>';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    $stored = text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'about.style_title' AND lang = 'nl'");
    check('Tekst met HTML wordt als gewone tekst opgeslagen (niet uitgevoerd, niet verminkt)', $r['status'] === 303 && $stored === '<script>alert(1)</script>');
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Editor: HTML in waarden wordt geëscaped (geen XSS)', !str_contains($html, '<script>alert(1)') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html, '<img src=x') && str_contains($html, '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;'));
    check('Editor: aanhalingstekens en &-tekens overleven het formulier', str_contains($html, 'Hij zei &quot;hallo&quot; en &#039;dag&#039; &amp; &lt;b&gt;vet&lt;/b&gt;'));
    $public = (new PageController($router))->show('about', 'nl');
    check('Publieke site: HTML uit het CMS wordt geëscaped', !str_contains($public, '<script>alert(1)') && str_contains($public, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($public, '<b>vet</b>'));
    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.style_text'] = "Alinea een.\r\n\r\n\r\nAlinea twee.  \r\n\x07";
    $post['f']['about.style_title'] = "Titel\nmet regeleinde";
    $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Alinea\'s blijven bewaard, regeleinden in korte tekst worden spaties, stuurtekens verdwijnen', text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'about.style_text' AND lang = 'nl'") === "Alinea een.\n\nAlinea twee." && text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'about.style_title' AND lang = 'nl'") === 'Titel met regeleinde');

    // ------------------------------------------------------------ CSRF
    echo "\nCSRF-bescherming\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);
    $post = $form($pdo, 'about', 'nl');
    $post['title'] = 'Via een vervalst formulier';
    $post['f']['about.intro_1'] = 'Vervalste tekst';

    $noToken = $post;
    unset($noToken['_csrf']);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $noToken);
    check('Opslaan zonder CSRF-token wordt geweigerd (403), niets opgeslagen', $r['status'] === 403 && str_contains((string)$r['body'], 'Het formulier is verlopen') && snapshot($pdo) === $before);
    check('Na een CSRF-fout blijft het ingevulde formulier staan', str_contains((string)$r['body'], 'value="Via een vervalst formulier"') && str_contains((string)$r['body'], 'Vervalste tekst'));
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => 'verkeerd'] + $post);
    check('Opslaan met een verkeerd CSRF-token wordt geweigerd', $r['status'] === 403 && snapshot($pdo) === $before);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => [Csrf::token()]] + $post);
    check('Een lijst als CSRF-token wordt geweigerd', $r['status'] === 403 && snapshot($pdo) === $before);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => ''] + $post);
    check('Een leeg CSRF-token wordt geweigerd', $r['status'] === 403 && snapshot($pdo) === $before);
    $old = Csrf::token();
    Csrf::rotate();
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => $old] + $post);
    check('Een oud CSRF-token (na vernieuwen) wordt geweigerd', $r['status'] === 403 && snapshot($pdo) === $before);
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], ['_csrf' => Csrf::token()] + $post);
    check('Met het juiste token lukt hetzelfde formulier wel', $r['status'] === 303 && text($pdo, "SELECT field_value FROM page_content WHERE field_key = 'about.intro_1' AND lang = 'nl'") === 'Vervalste tekst');
    $before = snapshot($pdo);
    $ctl->handle('GET', '/beheer/paginas/about/nl/', ['title' => 'x'], []);
    $ctl->handle('GET', '/beheer/paginas/', ['f' => ['a' => 'b']], []);
    check('Een GET-verzoek wijzigt nooit iets', snapshot($pdo) === $before);

    // ------------------------------------------------------------ bestaande inhoud en structuur
    echo "\nBestaande inhoud en structuur\n";
    check('Er is geen nieuwe databasemigratie nodig (nog steeds 001, 002 en 003)', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql']);
    $views = true;
    foreach (['pages', 'page-edit'] as $view) {
        $views = $views && is_file(base_path('app/Views/admin/' . $view . '.php'));
    }
    check('De nieuwe beheerviews bestaan', $views && is_file(base_path('app/Admin/PageAdmin.php')));

    $sources = ['PageAdmin' => (string)file_get_contents(base_path('app/Admin/PageAdmin.php')), 'AdminController' => (string)file_get_contents(base_path('app/Admin/AdminController.php'))];
    $unsafe = [];
    foreach ($sources as $name => $source) {
        preg_match_all('/->(?:prepare|query|exec)\(([^;]*)\);/', $source, $calls);
        foreach ($calls[1] as $call) {
            if (str_contains($call, '$')) {
                $unsafe[] = $name . ': ' . trim($call);
            }
        }
    }
    check('Alle SQL is vaste tekst met prepared statements (geen variabelen in de query)' . ($unsafe !== [] ? ': ' . implode(' | ', $unsafe) : ''), $unsafe === []);
    $mysqlSafe = true;
    foreach (['INSERT OR', 'ON CONFLICT', 'REPLACE INTO', 'ON DUPLICATE', 'GROUP_CONCAT', 'IFNULL', 'strftime', 'PRAGMA', 'AUTOINCREMENT'] as $needle) {
        $mysqlSafe = $mysqlSafe && !str_contains($sources['PageAdmin'], $needle);
    }
    check('PageAdmin gebruikt alleen standaard-SQL (SQLite en MySQL)', $mysqlSafe);
    check('PageAdmin gebruikt transacties zonder database-specifieke instructies', str_contains($sources['PageAdmin'], 'beginTransaction()') && str_contains($sources['PageAdmin'], 'rollBack()') && str_contains($sources['PageAdmin'], 'commit()'));

    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    $js = (string)file_get_contents(base_path('public/assets/js/site.js'));
    check('CSS en JavaScript van de publieke site zijn niet aangeraakt (geen beheerklassen)', !str_contains($css, 'lang-tabs') && !str_contains($css, 'status--ok') && !str_contains($css, '.editor') && !str_contains($js, 'beheer'));
    $usesAdmin = false;
    foreach (glob(base_path('app/Views/pages/*.php')) ?: [] as $file) {
        $usesAdmin = $usesAdmin || str_contains((string)file_get_contents($file), 'PageAdmin');
    }
    foreach (['app/Controllers/PageController.php', 'app/Core/Lang.php', 'app/Core/Content.php', 'app/Core/ContentSeeder.php', 'config/page_types.php'] as $file) {
        $usesAdmin = $usesAdmin || str_contains((string)file_get_contents(base_path($file)), 'PageAdmin');
    }
    check('De publieke website en de seed-klassen kennen het paginabeheer niet', !$usesAdmin);
    check('Het beheer gebruikt geen scripts en geen inline stijlen (past bij de Content-Security-Policy)', !str_contains((string)file_get_contents(base_path('app/Views/admin/page-edit.php')), '<script') && !str_contains((string)file_get_contents(base_path('app/Views/admin/page-edit.php')), 'style="') && !str_contains((string)file_get_contents(base_path('app/Views/admin/pages.php')), 'style="'));
    check('De nulmeting van de publieke site is aanwezig (php tests/baseline.php --check)', is_file(base_path('tests/baseline/manifest.json')) && count(glob(base_path('tests/baseline/*.html')) ?: []) >= 22);
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
