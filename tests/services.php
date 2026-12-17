<?php
declare(strict_types=1);

/**
 * Automatische controles voor mijlpaal 2c: volledig dynamisch dienstenbeheer en automatische dienstankers.
 * Gebruik: php tests/services.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * De vergelijking met de nulmeting van de oorspronkelijke site doe je apart met: php tests/baseline.php --check
 * Wat hier NIET getest wordt: de weergave in een echte browser (zie de handmatige controle in docs/CMS.md)
 * en MySQL (alleen SQLite; de SQL is standaard-SQL, zie de statische controles onderaan).
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\ServiceAdmin;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Router;
use App\Core\Session;
use App\Models\PlaceholderContent;
use App\Models\Services;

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
    foreach (['pages', 'page_translations', 'page_content', 'page_items', 'page_item_translations', 'page_item_slug_aliases'] as $table) {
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

$work = sys_get_temp_dir() . '/hansvos-services-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'services-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
(new Migrator(Database::connection(), 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4; // alleen in de tests: snel hashen

$good = 'Zomerwind-4471-boven';
$counter = 0;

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

$loggedIn = static function (PDO $pdo) use ($good): AdminController {
    AdminUsers::create($pdo, 'hans', $good, 'Hans Vos');
    $ctl = new AdminController($pdo);
    $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $good]);
    return $ctl;
};

$router = Router::fromConfig();
$pages = new PageController($router);
$show = static fn(string $page, string $lang): string => $pages->show($page, $lang);
$idOf = static fn(PDO $pdo, string $key): int => scalar($pdo, "SELECT id FROM page_items WHERE item_group = 'services' AND item_key = '" . $key . "'");
$lastId = static fn(PDO $pdo): int => scalar($pdo, 'SELECT MAX(id) FROM page_items');

/** Formulier voor een nieuwe dienst; $override wordt eroverheen gelegd. */
$newPost = static fn(array $override = []): array => array_replace_recursive([
    '_csrf' => Csrf::token(),
    'title' => ['nl' => 'Interieurfotografie', 'en' => 'Interior photography'],
    'body' => ['nl' => 'Foto\'s van interieurs.', 'en' => 'Photos of interiors.'],
    'published' => '1',
    'featured' => '',
    'regen' => [],
], $override);

/** Formulier voor een bestaande dienst met de huidige waarden. */
$editPost = static function (PDO $pdo, int $id, array $override = []): array {
    $service = (new ServiceAdmin($pdo))->find($id);
    $post = [
        '_csrf' => Csrf::token(),
        'title' => ['nl' => $service['langs']['nl']['title'], 'en' => $service['langs']['en']['title']],
        'body' => ['nl' => $service['langs']['nl']['body'], 'en' => $service['langs']['en']['body']],
        'published' => $service['published'] ? '1' : '',
        'featured' => $service['featured'] ? '1' : '',
        'regen' => [],
    ];
    return array_replace_recursive($post, $override);
};

$action = static fn(AdminController $ctl, int $id, string $name): array => $ctl->handle('POST', '/beheer/diensten/' . $id . '/actie/', [], ['_csrf' => Csrf::token(), 'action' => $name]);

/** Ankers van de dienstenpagina (article-ids) en alle aliasankers. @return list<string> */
$articleIds = static function (string $html): array {
    preg_match_all('/<article class="service" id="([^"]+)"/', $html, $m);
    return $m[1];
};
$aliasIds = static function (string $html): array {
    preg_match_all('/<span class="anchor-alias" id="([^"]+)"><\/span>/', $html, $m);
    return $m[1];
};
/** Ankers van de dienstenlinks in het submenu. */
$navAnchors = static function (string $html): array {
    preg_match_all('/<ul class="submenu">(.*?)<\/ul>/s', $html, $blocks);
    foreach ($blocks[1] as $block) {
        if (preg_match('#href="(?:/en)?/(?:diensten|services)/\##', $block) === 1) {
            preg_match_all('#href="(?:/en)?/(?:diensten|services)/\#([^"]+)"#', $block, $m);
            return $m[1];
        }
    }
    return [];
};
/** Ankers van de dienstkaarten op de homepage. */
$homeAnchors = static function (string $html): array {
    preg_match_all('#<a class="service-card" href="(?:/en)?/(?:diensten|services)/\#([^"]+)"#', $html, $m);
    return $m[1];
};

/** Alleen de inhoud van de pagina (het menu bevat op elke pagina de diensten, dus dat telt hier niet mee). */
$mainOf = static function (string $html): string {
    $a = strpos($html, '<main');
    $b = strpos($html, '</main>');
    return ($a === false || $b === false) ? $html : substr($html, $a, $b - $a);
};

$config = (array)require base_path('config/placeholder_content.php');
$titles = static fn(string $lang): array => array_map(static fn(array $s): string => $s['title'][$lang], $config['services']);

try {
    // ------------------------------------------------------------ sluggenerator
    echo "Sluggenerator\n";
    $cases = [
        'Architectuurfotografie' => 'architectuurfotografie',
        'Mensen aan het werk' => 'mensen-aan-het-werk',
        'Café & Crème brûlée' => 'cafe-en-creme-brulee',
        'Zoë' => 'zoe',
        'ÉÈË Ñandú Œuvre' => 'eee-nandu-oeuvre',
        'Straße' => 'strasse',
        'IJsselmeer' => 'ijsselmeer',
        'Hoogwerker (30 m)' => 'hoogwerker-30-m',
        "  --Drone!!  " => 'drone',
        'Hoogwerker & Kraan — Ñandú' => 'hoogwerker-en-kraan-nandu',
        "Regel\neinde\ten tab" => 'regel-einde-en-tab',
        '日本語' => 'dienst',
        '' => 'dienst',
        '!!!' => 'dienst',
    ];
    $all = true;
    $detail = '';
    foreach ($cases as $input => $expected) {
        if (Services::slugify((string)$input) !== $expected) {
            $all = false;
            $detail .= ' [' . $input . ' => ' . Services::slugify((string)$input) . ']';
        }
    }
    check('Titels worden betrouwbare ankers (Nederlandse tekens, accenten, speciale tekens)' . ($detail !== '' ? ': ' . $detail : ''), $all);
    $long = Services::slugify(str_repeat('abc def ', 30));
    check('Een anker is hooguit 60 tekens en eindigt niet op een streepje', strlen($long) <= 60 && !str_ends_with($long, '-') && preg_match('/^[a-z0-9-]+$/', $long) === 1);
    $stable = true;
    foreach (array_keys($cases) as $input) {
        $once = Services::slugify((string)$input);
        $stable = $stable && Services::slugify($once) === $once && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $once) === 1;
    }
    check('Een anker bevat alleen kleine letters, cijfers en losse streepjes en verandert niet bij nogmaals omzetten', $stable);
    $consistent = true;
    foreach ($config['services'] as $service) {
        foreach (['nl', 'en'] as $code) {
            $consistent = $consistent && Services::slugify($service['title'][$code]) === $service['slug'][$code];
        }
    }
    check('De bestaande ankers van de zes diensten zijn precies wat de generator van hun titel maakt', $consistent);

    // ------------------------------------------------------------ migratie en gegevensbehoud
    echo "\nMigratie 004 en gegevensbehoud\n";
    $oldDir = $work . '/mig3';
    mkdir($oldDir, 0755, true);
    foreach (['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql'] as $file) {
        copy(base_path('database/migrations/' . $file), $oldDir . '/' . $file);
    }
    $old = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/legacy.sqlite']]);
    (new Migrator($old, 'sqlite', $oldDir))->migrate();
    $old->exec("INSERT INTO pages (page_key, page_type, is_system, sort_order) VALUES ('services', 'services', 0, 40)");
    $servicesPage = (int)$old->lastInsertId();
    $legacyIds = [];
    foreach ($config['services'] as $n => $service) {
        $itemId = 41 + $n;
        $legacyIds[$service['key']] = $itemId;
        $visible = $service['key'] === 'people' ? 0 : 1;
        $old->exec('INSERT INTO page_items (id, page_id, item_group, item_key, sort_order, is_visible) VALUES (' . $itemId . ', ' . $servicesPage . ", 'services', '" . $service['key'] . "', " . (($n + 1) * 10) . ', ' . $visible . ')');
        foreach (['nl', 'en'] as $code) {
            $insert = $old->prepare('INSERT INTO page_item_translations (item_id, lang, slug, title, body, origin) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$itemId, $code, $service['slug'][$code], $service['title'][$code], 'Tekst ' . $service['key'] . ' ' . $code, 'edited']);
        }
    }
    $beforeTranslations = md5((string)json_encode($old->query('SELECT item_id, lang, slug, title, body, origin FROM page_item_translations ORDER BY item_id, lang')->fetchAll(PDO::FETCH_ASSOC)));
    $beforeItems = md5((string)json_encode($old->query('SELECT id, page_id, item_group, item_key, sort_order, is_visible, created_at FROM page_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));

    $migrator = new Migrator($old, 'sqlite', base_path('database/migrations'));
    check('Migratie 004, 005, 006 en 007 moeten nog draaien op een bestaande database van voor 2c', array_keys($migrator->pending()) === ['004_services_management', '005_media_library', '006_records', '007_portfolio_archive']);
    check('Migratie 004, 005, 006 en 007 worden uitgevoerd', $migrator->migrate() === ['004_services_management', '005_media_library', '006_records', '007_portfolio_archive']);
    check('Tweede keer uitvoeren doet niets (herhaalbaar)', $migrator->migrate() === [] && $migrator->pending() === [] && scalar($old, "SELECT COUNT(*) FROM schema_migrations WHERE version = '004_services_management'") === 1);
    check('Bestaande diensten, id\'s, volgorde en zichtbaarheid zijn onveranderd', md5((string)json_encode($old->query('SELECT id, page_id, item_group, item_key, sort_order, is_visible, created_at FROM page_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))) === $beforeItems);
    check('Bestaande vertalingen en ankers zijn onveranderd (ook de oorsprong)', md5((string)json_encode($old->query('SELECT item_id, lang, slug, title, body, origin FROM page_item_translations ORDER BY item_id, lang')->fetchAll(PDO::FETCH_ASSOC))) === $beforeTranslations);
    check('Er staan nog steeds zes diensten met twaalf vertalingen en de oude id\'s', scalar($old, 'SELECT COUNT(*) FROM page_items') === 6 && scalar($old, 'SELECT COUNT(*) FROM page_item_translations') === 12 && scalar($old, 'SELECT MIN(id) FROM page_items') === 41 && scalar($old, 'SELECT MAX(id) FROM page_items') === 46);
    check('De eerste vier diensten zijn uitgelicht, de overige twee niet', scalar($old, "SELECT COUNT(*) FROM page_items WHERE is_featured = 1 AND item_key IN ('architecture', 'corporate', 'construction', 'drone')") === 4 && scalar($old, 'SELECT COUNT(*) FROM page_items WHERE is_featured = 1') === 4);
    check('Niets is gearchiveerd en er zijn nog geen aliassen', scalar($old, 'SELECT COUNT(*) FROM page_items WHERE archived_at IS NOT NULL') === 0 && scalar($old, 'SELECT COUNT(*) FROM page_item_slug_aliases') === 0);
    check('Een niet-zichtbare dienst blijft niet zichtbaar', scalar($old, "SELECT is_visible FROM page_items WHERE item_key = 'people'") === 0);
    check('Verwijzingen kloppen (foreign key check)', $old->query('PRAGMA foreign_key_check')->fetchAll() === []);

    // Seeden na de migratie
    $pdo = $fresh();
    check('Seeden na de migratie: zes diensten, vier uitgelicht, geen gearchiveerd', scalar($pdo, 'SELECT COUNT(*) FROM page_items') === 6 && scalar($pdo, 'SELECT COUNT(*) FROM page_items WHERE is_featured = 1') === 4 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE is_featured = 1 AND item_key IN ('architecture', 'corporate', 'construction', 'drone')") === 4 && scalar($pdo, 'SELECT COUNT(*) FROM page_items WHERE archived_at IS NOT NULL') === 0);
    $ids = $pdo->query('SELECT id, item_key FROM page_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    (new ContentSeeder($pdo))->run();
    check('Opnieuw seeden verandert de id\'s niet en voegt niets toe', $ids === $pdo->query('SELECT id, item_key FROM page_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $ctl = $loggedIn($pdo);
    $drone = $idOf($pdo, 'drone');
    $action($ctl, $drone, 'archive');
    $created = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost());
    $nieuw = $lastId($pdo);
    (new ContentSeeder($pdo))->run();
    check('Opnieuw seeden brengt een gearchiveerde dienst niet terug en laat een eigen dienst staan', scalar($pdo, 'SELECT COUNT(*) FROM page_items') === 7 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE id = {$drone} AND archived_at IS NOT NULL") === 1 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE id = {$nieuw}") === 1);

    // ------------------------------------------------------------ toegang
    echo "\nToegang en CSRF\n";
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $before = snapshot($pdo);
    $drone = $idOf($pdo, 'drone');
    $unauth = [
        ['GET', '/beheer/diensten/'], ['GET', '/beheer/diensten/nieuw/'], ['GET', '/beheer/diensten/' . $drone . '/'],
        ['POST', '/beheer/diensten/nieuw/'], ['POST', '/beheer/diensten/' . $drone . '/'],
        ['POST', '/beheer/diensten/' . $drone . '/actie/'], ['GET', '/beheer/diensten/9999/'], ['GET', '/beheer/diensten/onzin/'],
    ];
    $allRedirect = true;
    foreach ($unauth as [$method, $url]) {
        $r = $ctl->handle($method, $url, [], $method === 'POST' ? $newPost(['published' => '1']) + ['action' => 'archive'] : []);
        $allRedirect = $allRedirect && $r['status'] === 302 && $r['location'] === '/beheer/inloggen/';
    }
    check('Zonder inloggen is geen enkele dienstenpagina of -actie bereikbaar (ook onbekende adressen niet)', $allRedirect);
    check('Zonder inloggen is er niets gewijzigd', snapshot($pdo) === $before);

    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);
    $post = $newPost();
    $noToken = $post;
    unset($noToken['_csrf']);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $noToken);
    check('Nieuwe dienst zonder CSRF-token: 403 en niets opgeslagen', $r['status'] === 403 && str_contains((string)$r['body'], 'Het formulier is verlopen') && snapshot($pdo) === $before);
    check('Na een CSRF-fout blijft het ingevulde formulier staan', str_contains((string)$r['body'], 'value="Interieurfotografie"'));
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], ['_csrf' => 'verkeerd'] + $post);
    check('Nieuwe dienst met een verkeerd token wordt geweigerd', $r['status'] === 403 && snapshot($pdo) === $before);
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], ['_csrf' => ['x']] + $editPost($pdo, $drone, ['title' => ['nl' => 'Gehackt']]));
    check('Bewerken met een lijst als token wordt geweigerd', $r['status'] === 403 && snapshot($pdo) === $before);
    foreach (['archive', 'restore', 'up', 'down'] as $name) {
        $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/actie/', [], ['action' => $name]);
        $r2 = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/actie/', [], ['_csrf' => 'verkeerd', 'action' => $name]);
        check('Actie ' . $name . ' zonder of met een verkeerd token wordt geweigerd', $r['status'] === 403 && $r2['status'] === 403 && snapshot($pdo) === $before);
    }
    $ctl->handle('GET', '/beheer/diensten/' . $drone . '/actie/', ['action' => 'archive'], []);
    $r = $ctl->handle('GET', '/beheer/diensten/' . $drone . '/actie/', [], []);
    check('Een actie via GET is niet toegestaan en wijzigt niets', $r['status'] === 405 && snapshot($pdo) === $before);
    $r = $ctl->handle('POST', '/beheer/diensten/', [], ['_csrf' => Csrf::token()]);
    check('POST naar het overzicht is niet toegestaan', $r['status'] === 405 && snapshot($pdo) === $before);
    $pdo->exec('UPDATE users SET is_active = 0');
    $r = (new AdminController($pdo))->handle('POST', '/beheer/diensten/' . $drone . '/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'archive']);
    check('Een beheerder die is uitgezet kan niets meer wijzigen', $r['status'] === 302 && snapshot($pdo) === $before);

    // ------------------------------------------------------------ overzicht
    echo "\nDienstenoverzicht\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $r = $ctl->handle('GET', '/beheer/diensten/', [], []);
    $body = (string)$r['body'];
    check('Het overzicht opent voor een ingelogde beheerder', $r['status'] === 200 && str_contains($body, '<h1>Diensten</h1>') && str_contains($body, 'href="/beheer/diensten/nieuw/"'));
    $order = [];
    foreach ($titles('nl') as $title) {
        $order[] = strpos($body, '>' . esc($title) . '</a>');
    }
    $sorted = $order;
    sort($sorted);
    check('De zes diensten staan in de oorspronkelijke volgorde', !in_array(false, $order, true) && $order === $sorted);
    check('Per dienst: Nederlands en Engels compleet, gepubliceerd', substr_count($body, 'Compleet') === 12 && substr_count($body, 'Gepubliceerd') === 6);
    check('Homepage-status: vier ja, twee nee', substr_count($body, '<td>Ja</td>') === 4 && substr_count($body, '<td>Nee</td>') === 2);
    check('Ankers per taal staan in het overzicht', str_contains($body, '<code>#architectuurfotografie</code>') && str_contains($body, '<code>#architectural-photography</code>') && str_contains($body, '<code>#mensen-aan-het-werk</code>'));
    check('Elke dienst heeft Bewerken en Archiveren; bovenaan kan niet omhoog, onderaan niet omlaag', substr_count($body, 'Bewerken<span') === 6 && substr_count($body, 'Archiveren<span') === 6 && substr_count($body, ' disabled') === 2);
    check('Het overzicht staat in de beheerbalk', str_contains($body, 'href="/beheer/diensten/">Diensten</a>'));
    $pdo->exec("UPDATE page_item_translations SET title = '<script>alert(1)</script>' WHERE lang = 'nl' AND item_id = " . $idOf($pdo, 'drone'));
    $body = (string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'];
    check('Diensttitels worden in het overzicht geëscaped (geen XSS)', !str_contains($body, '<script>alert(1)') && str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;'));
    $pdo = $fresh(false);
    $ctl = $loggedIn($pdo);
    $body = (string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'];
    check('Zonder seed-inhoud: uitleg in plaats van een knop voor nieuwe diensten', str_contains($body, 'php scripts/seed-content.php') && !str_contains($body, 'href="/beheer/diensten/nieuw/"'));
    $r = $ctl->handle('GET', '/beheer/diensten/nieuw/', [], []);
    check('Zonder seed-inhoud kan geen dienst worden toegevoegd (409)', $r['status'] === 409);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost());
    check('Opslaan zonder seed-inhoud schrijft niets', $r['status'] === 409 && scalar($pdo, 'SELECT COUNT(*) FROM page_items') === 0);

    // ------------------------------------------------------------ nieuwe dienst
    echo "\nNieuwe dienst\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $r = $ctl->handle('GET', '/beheer/diensten/nieuw/', [], []);
    $body = (string)$r['body'];
    check('Het formulier voor een nieuwe dienst heeft Nederlandse en Engelse velden, status en uitlichting', $r['status'] === 200 && str_contains($body, 'name="title[nl]"') && str_contains($body, 'name="title[en]"') && str_contains($body, 'name="body[nl]"') && str_contains($body, 'name="body[en]"') && str_contains($body, 'name="published"') && str_contains($body, 'name="featured"') && str_contains($body, 'name="_csrf" value="' . Csrf::token() . '"'));
    check('Geen uploadveld en geen losse afbeeldingsoplossing (komt met de mediamodule)', !str_contains($body, 'type="file"') && !str_contains($body, 'enctype') && str_contains($body, 'mediabibliotheek'));
    check('Bij een nieuwe dienst: geen anker-keuze (het anker wordt automatisch afgeleid)', !str_contains($body, 'name="regen[') && str_contains($body, 'automatisch afgeleid'));

    $initial = renderAll($pdo, $router);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['featured' => '1']));
    $id = $lastId($pdo);
    check('Nieuwe dienst toevoegen: doorsturen naar de bewerkpagina', $r['status'] === 303 && $r['location'] === '/beheer/diensten/' . $id . '/');
    check('De dienst staat in de database: achteraan, gepubliceerd, uitgelicht, niet gearchiveerd', scalar($pdo, 'SELECT COUNT(*) FROM page_items') === 7 && scalar($pdo, "SELECT sort_order FROM page_items WHERE id = {$id}") === 70 && scalar($pdo, "SELECT is_visible FROM page_items WHERE id = {$id}") === 1 && scalar($pdo, "SELECT is_featured FROM page_items WHERE id = {$id}") === 1 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE id = {$id} AND archived_at IS NULL") === 1 && text($pdo, "SELECT item_key FROM page_items WHERE id = {$id}") === 'interieurfotografie');
    check('Per taal een anker afgeleid van de titel in die taal', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$id} AND lang = 'nl'") === 'interieurfotografie' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$id} AND lang = 'en'") === 'interior-photography');
    check('Titels en beschrijvingen staan per taal in de database', text($pdo, "SELECT title FROM page_item_translations WHERE item_id = {$id} AND lang = 'en'") === 'Interior photography' && text($pdo, "SELECT body FROM page_item_translations WHERE item_id = {$id} AND lang = 'nl'") === "Foto's van interieurs.");
    $html = (string)$ctl->handle('GET', '/beheer/diensten/' . $id . '/', [], [])['body'];
    check('Bewerkpagina: succesmelding, waarden en ankers', str_contains($html, 'De dienst is toegevoegd.') && str_contains($html, 'value="Interieurfotografie"') && str_contains($html, '<code>#interieurfotografie</code>') && str_contains($html, '<code>#interior-photography</code>'));
    check('Logboek: de actie zonder inhoud', scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'service_created' AND detail = '{$id}'") === 1 && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE detail LIKE '%Interieur%'") === 0);

    $nl = $show('services', 'nl');
    $en = $show('services', 'en');
    check('Dienstenpagina (NL): zeven diensten, de nieuwe als laatste met zijn eigen anker', count($articleIds($nl)) === 7 && $articleIds($nl)[6] === 'interieurfotografie' && str_contains($nl, 'Interieurfotografie') && str_contains($nl, esc("Foto's van interieurs.")));
    check('Dienstenpagina (EN): Engelse titel, tekst en anker', count($articleIds($en)) === 7 && $articleIds($en)[6] === 'interior-photography' && str_contains($en, 'Interior photography') && str_contains($en, 'Photos of interiors.') && !str_contains($en, 'Interieurfotografie'));
    check('Menu: de nieuwe dienst staat in beide talen met het juiste anker', in_array('interieurfotografie', $navAnchors($show('about', 'nl')), true) && in_array('interior-photography', $navAnchors($show('about', 'en')), true) && count($navAnchors($show('contact', 'nl'))) === 7);
    check('Homepage: de nieuwe uitgelichte dienst verschijnt automatisch (vijf kaarten)', substr_count($show('home', 'nl'), 'class="service-card"') === 5 && in_array('interieurfotografie', $homeAnchors($show('home', 'nl')), true) && in_array('interior-photography', $homeAnchors($show('home', 'en')), true));
    $afterAdd = renderAll($pdo, $router);
    $unchanged = true;
    foreach (['portfolio', 'about', 'prints', 'workshops', 'contact'] as $page) {
        foreach (['nl', 'en'] as $code) {
            $unchanged = $unchanged && $mainOf($afterAdd[$page . '.' . $code]) === $mainOf($initial[$page . '.' . $code]);
        }
    }
    check('De inhoud van alle pagina\'s zonder diensten (portfolio, over Hans, prints, workshops, contact) is niet veranderd; alleen het menu bevat de nieuwe dienst', $unchanged);

    // Niet uitgelicht
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Productfotografie', 'en' => 'Product photography'], 'featured' => '']));
    check('Een gepubliceerde dienst die niet is uitgelicht staat niet op de homepage maar wel op de dienstenpagina', substr_count($show('home', 'nl'), 'class="service-card"') === 5 && count($articleIds($show('services', 'nl'))) === 8 && !in_array('productfotografie', $homeAnchors($show('home', 'nl')), true));

    // Concept
    $before = renderAll($pdo, $router);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Conceptdienst', 'en' => ''], 'body' => ['nl' => '', 'en' => ''], 'published' => '', 'featured' => '1']));
    $concept = $lastId($pdo);
    check('Een concept mag onvolledig zijn: alleen de Nederlandse titel is nodig', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM page_item_translations WHERE item_id = {$concept}") === 1 && scalar($pdo, "SELECT is_visible FROM page_items WHERE id = {$concept}") === 0);
    check('Een concept verschijnt nergens op de website (geen enkele pagina verandert, ook niet als het uitgelicht is)', renderAll($pdo, $router) === $before);
    $body = (string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'];
    check('In het overzicht staat een concept als Concept, de Engelse inhoud als Leeg', str_contains($body, 'Conceptdienst') && str_contains($body, '>Concept<') && str_contains($body, '>Leeg<') && str_contains($body, '>Onvolledig<'));

    // Publiceren vraagt volledige inhoud
    $snapshot = snapshot($pdo);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Halve dienst', 'en' => ''], 'body' => ['nl' => 'Tekst', 'en' => ''], 'published' => '1']));
    $body = (string)$r['body'];
    check('Publiceren zonder Engelse titel en tekst wordt geweigerd, met uitleg bij de velden', $r['status'] === 422 && str_contains($body, 'Vul de titel in om de dienst te kunnen publiceren.') && str_contains($body, 'Vul de tekst in om de dienst te kunnen publiceren.') && str_contains($body, 'Publiceren kan pas als') && snapshot($pdo) === $snapshot);
    check('Na een fout blijft het ingevulde formulier staan', str_contains($body, 'value="Halve dienst"') && str_contains($body, 'Tekst</textarea>'));
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['body' => ['nl' => '']]));
    check('Publiceren zonder Nederlandse tekst wordt geweigerd', $r['status'] === 422 && snapshot($pdo) === $snapshot);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => '  ']]));
    check('Zonder Nederlandse titel kan niets worden opgeslagen', $r['status'] === 422 && str_contains((string)$r['body'], 'De Nederlandse titel is verplicht.') && snapshot($pdo) === $snapshot);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Met tekst', 'en' => ''], 'body' => ['nl' => 'x', 'en' => 'Alleen een tekst'], 'published' => '']));
    check('Een tekst zonder titel in dezelfde taal wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'Vul een titel in: er staat al een tekst.') && snapshot($pdo) === $snapshot);

    // Ongeldige invoer
    $bad = [
        'te lange titel' => $newPost(['title' => ['nl' => str_repeat('a', 256)]]),
        'te lange tekst' => $newPost(['body' => ['en' => str_repeat('b', 4001)]]),
        'lijst als titel' => ['title' => ['nl' => ['x'], 'en' => 'Ok']] + $newPost(),
        'ongeldige UTF-8' => $newPost(['title' => ['en' => "Slecht \xC3\x28"]]),
        'titel is geen lijst' => ['title' => 'tekst'] + $newPost(),
        'tekst ontbreekt' => array_diff_key($newPost(), ['body' => 1]),
    ];
    $allBad = true;
    $detail = '';
    foreach ($bad as $name => $data) {
        $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $data);
        if ($r['status'] !== 422 || snapshot($pdo) !== $snapshot) {
            $allBad = false;
            $detail .= ' ' . $name . '=' . $r['status'];
        }
    }
    check('Ongeldige invoer geeft een nette fout zonder iets op te slaan' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $allBad);
    $r = $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Precies lang ' . str_repeat('c', 242), 'en' => 'Long ' . str_repeat('d', 250)]]));
    check('Een titel van precies 255 tekens is toegestaan', $r['status'] === 303);

    // Unieke ankers
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $two = ['title' => ['nl' => 'Dubbel', 'en' => 'Double']];
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost($two));
    $first = $lastId($pdo);
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost($two));
    $second = $lastId($pdo);
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost($two));
    $third = $lastId($pdo);
    check('Dubbele titels krijgen unieke ankers per taal (-2, -3)', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$first} AND lang = 'nl'") === 'dubbel' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$second} AND lang = 'nl'") === 'dubbel-2' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$third} AND lang = 'nl'") === 'dubbel-3' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$second} AND lang = 'en'") === 'double-2');
    check('Ook de interne sleutels zijn uniek', text($pdo, "SELECT item_key FROM page_items WHERE id = {$second}") === 'dubbel-2' && scalar($pdo, "SELECT COUNT(DISTINCT item_key) FROM page_items") === 9);
    $nl = $show('services', 'nl');
    check('Op de dienstenpagina is elk anker uniek', count($articleIds($nl)) === count(array_unique($articleIds($nl))) && substr_count($nl, 'id="dubbel"') === 1 && substr_count($nl, 'id="dubbel-2"') === 1);
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Bouwfotografie', 'en' => 'Construction photography']]));
    $same = $lastId($pdo);
    check('Een titel die al bestaat als dienst (ook van de oorspronkelijke zes) botst niet', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$same} AND lang = 'nl'") === 'bouwfotografie-2' && count($articleIds($show('services', 'nl'))) === count(array_unique($articleIds($show('services', 'nl')))));
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Hoogwerker & Kraan — Ñandú', 'en' => 'Café & Crème']]));
    $special = $lastId($pdo);
    check('Speciale tekens en Nederlandse karakters geven een bruikbaar anker', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$special} AND lang = 'nl'") === 'hoogwerker-en-kraan-nandu' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$special} AND lang = 'en'") === 'cafe-en-creme' && str_contains($show('services', 'nl'), 'id="hoogwerker-en-kraan-nandu"') && str_contains($show('services', 'nl'), esc('Hoogwerker & Kraan — Ñandú')));
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => '<b>Vet</b> & "mooi"', 'en' => '<script>alert(1)</script>'], 'body' => ['nl' => '<i>x</i>', 'en' => '<img src=x onerror=alert(1)>']]));
    $html = $show('services', 'en') . $show('services', 'nl') . $show('home', 'en');
    $edit = (string)$ctl->handle('GET', '/beheer/diensten/' . $lastId($pdo) . '/', [], [])['body'];
    check('HTML in titels en teksten wordt op de website en in het beheer geëscaped (geen XSS)', !str_contains($html, '<script>alert(1)') && !str_contains($html, '<img src=x') && !str_contains($html, '<b>Vet</b>') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($edit, '<script>alert(1)') && str_contains($edit, '&lt;img src=x onerror=alert(1)&gt;'));

    // ------------------------------------------------------------ bewerken
    echo "\nDienst bewerken\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $drone = $idOf($pdo, 'drone');
    $r = $ctl->handle('GET', '/beheer/diensten/' . $drone . '/', [], []);
    $body = (string)$r['body'];
    check('Bewerkpagina: huidige waarden, ankers en vinkjes', $r['status'] === 200 && str_contains($body, 'value="Dronefotografie"') && str_contains($body, 'value="Drone photography"') && str_contains($body, '<code>#dronefotografie</code>') && str_contains($body, '<code>#drone-photography</code>') && str_contains($body, 'name="published" type="checkbox" value="1" checked') && str_contains($body, 'name="featured" type="checkbox" value="1" checked'));
    check('Het anker verandert niet vanzelf: de aanpas-keuze staat uit en wordt uitgelegd', substr_count($body, 'name="regen[') === 2 && !str_contains($body, 'name="regen[nl]" type="checkbox" value="1" checked') && str_contains($body, 'verandert niet vanzelf'));

    $before = snapshot($pdo);
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone));
    $html = (string)$ctl->handle('GET', '/beheer/diensten/' . $drone . '/', [], [])['body'];
    check('Ongewijzigd opslaan: melding, niets gewijzigd', $r['status'] === 303 && str_contains($html, 'Er waren geen wijzigingen om op te slaan.') && snapshot($pdo) === $before);

    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['en' => 'Aerial photography'], 'body' => ['en' => 'New drone text.']]));
    check('Alleen de Engelse titel en tekst wijzigen: opgeslagen, anker en Nederlandse inhoud ongewijzigd', $r['status'] === 303 && text($pdo, "SELECT title FROM page_item_translations WHERE item_id = {$drone} AND lang = 'en'") === 'Aerial photography' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'en'") === 'drone-photography' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'dronefotografie' && text($pdo, "SELECT title FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'Dronefotografie');
    check('Alleen de gewijzigde vertaling is als bewerkt gemarkeerd; er is geen alias ontstaan', scalar($pdo, "SELECT COUNT(*) FROM page_item_translations WHERE origin = 'edited'") === 1 && scalar($pdo, 'SELECT COUNT(*) FROM page_item_slug_aliases') === 0);
    $en = $show('services', 'en');
    $homeEn = $show('home', 'en');
    check('Website (EN): nieuwe titel en tekst, dezelfde anker overal (dienstenpagina, homepage, menu)', str_contains($en, 'Aerial photography') && str_contains($en, 'New drone text.') && in_array('drone-photography', $articleIds($en), true) && in_array('drone-photography', $homeAnchors($homeEn), true) && in_array('drone-photography', $navAnchors($homeEn), true));
    check('Website (NL): ongewijzigd', in_array('dronefotografie', $articleIds($show('services', 'nl')), true) && str_contains($show('services', 'nl'), 'Dronefotografie'));

    // Nederlandse titel wijzigen zonder keuze
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Luchtfotografie met drone']]));
    check('Nederlandse titel wijzigen zonder de keuze: het anker blijft gelijk en er komt geen alias', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'dronefotografie' && scalar($pdo, 'SELECT COUNT(*) FROM page_item_slug_aliases') === 0 && str_contains($show('services', 'nl'), 'Luchtfotografie met drone') && in_array('dronefotografie', $articleIds($show('services', 'nl')), true));

    // Met de keuze
    $before = renderAll($pdo, $router);
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['regen' => ['nl' => '1']]));
    check('Met de keuze wordt het anker afgeleid van de huidige titel en het oude anker een alias', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'luchtfotografie-met-drone' && scalar($pdo, "SELECT COUNT(*) FROM page_item_slug_aliases WHERE item_id = {$drone} AND lang = 'nl' AND slug = 'dronefotografie'") === 1);
    check('De Engelse anker is niet veranderd, ook niet als alias', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'en'") === 'drone-photography' && scalar($pdo, "SELECT COUNT(*) FROM page_item_slug_aliases WHERE lang = 'en'") === 0);
    $nl = $show('services', 'nl');
    $homeNl = $show('home', 'nl');
    check('Website: het nieuwe anker overal, het oude anker als onzichtbaar compatibiliteitsanker', in_array('luchtfotografie-met-drone', $articleIds($nl), true) && !in_array('dronefotografie', $articleIds($nl), true) && $aliasIds($nl) === ['dronefotografie'] && in_array('luchtfotografie-met-drone', $homeAnchors($homeNl), true) && in_array('luchtfotografie-met-drone', $navAnchors($homeNl), true) && !in_array('dronefotografie', $navAnchors($homeNl), true));
    check('Een oude link blijft dus werken: het anker bestaat nog steeds in de pagina', str_contains($nl, 'id="dronefotografie"') && substr_count($nl, 'id="dronefotografie"') === 1);
    check('Alle ankers op de dienstenpagina zijn uniek (dienst- en aliasankers samen)', count(array_merge($articleIds($nl), $aliasIds($nl))) === count(array_unique(array_merge($articleIds($nl), $aliasIds($nl)))));
    $bodyEdit = (string)$ctl->handle('GET', '/beheer/diensten/' . $drone . '/', [], [])['body'];
    check('De bewerkpagina toont het actuele anker en het oude anker dat nog werkt', str_contains($bodyEdit, '<code>#luchtfotografie-met-drone</code>') && str_contains($bodyEdit, 'Oude ankers die nog werken: <code>#dronefotografie</code>'));
    $afterRename = renderAll($pdo, $router);
    check('De inhoud van de pagina\'s zonder diensten is onveranderd na het wijzigen van een dienst', $mainOf($afterRename['prints.nl']) === $mainOf($before['prints.nl']) && $mainOf($afterRename['about.en']) === $mainOf($before['about.en']) && $mainOf($afterRename['workshops.nl']) === $mainOf($before['workshops.nl']) && $mainOf($afterRename['contact.en']) === $mainOf($before['contact.en']));

    // Keuze zonder titelwijziging
    $before = snapshot($pdo);
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['regen' => ['nl' => '1']]));
    check('De keuze zonder titelwijziging verandert niets (geen alias voor hetzelfde anker)', snapshot($pdo) === $before);

    // Opnieuw hernoemen: aliassen stapelen
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Dronebeelden'], 'regen' => ['nl' => '1']]));
    check('Een tweede hernoeming bewaart ook het vorige anker (twee aliassen)', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'dronebeelden' && scalar($pdo, "SELECT COUNT(*) FROM page_item_slug_aliases WHERE item_id = {$drone} AND lang = 'nl'") === 2 && $aliasIds($show('services', 'nl')) === ['dronefotografie', 'luchtfotografie-met-drone']);
    // Terug naar een oud anker
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Dronefotografie'], 'regen' => ['nl' => '1']]));
    check('Terug naar een eerder anker maakt het weer het actuele anker (geen alias en anker tegelijk)', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'dronefotografie' && scalar($pdo, "SELECT COUNT(*) FROM page_item_slug_aliases WHERE item_id = {$drone} AND lang = 'nl' AND slug = 'dronefotografie'") === 0 && scalar($pdo, "SELECT COUNT(*) FROM page_item_slug_aliases WHERE item_id = {$drone} AND lang = 'nl'") === 2 && count(array_unique(array_merge($articleIds($show('services', 'nl')), $aliasIds($show('services', 'nl'))))) === count(array_merge($articleIds($show('services', 'nl')), $aliasIds($show('services', 'nl')))));

    // Botsing bij hernoemen
    $bouw = $idOf($pdo, 'construction');
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Bouwfotografie'], 'regen' => ['nl' => '1']]));
    check('Een nieuwe titel die al een anker van een andere dienst heeft, krijgt een uniek anker', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'nl'") === 'bouwfotografie-2' && text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$bouw} AND lang = 'nl'") === 'bouwfotografie');
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Luchtfotografie met drone', 'en' => 'Sky']]));
    $newer = $lastId($pdo);
    check('Een oud anker van een andere dienst (alias) wordt niet hergebruikt door een nieuwe dienst', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$newer} AND lang = 'nl'") === 'luchtfotografie-met-drone-2');

    // Vlaggen
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $drone = $idOf($pdo, 'drone');
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['featured' => '']));
    check('Homepage-uitlichting uitzetten: de dienst verdwijnt van de homepage maar blijft op de dienstenpagina en in het menu', substr_count($show('home', 'nl'), 'class="service-card"') === 3 && !in_array('dronefotografie', $homeAnchors($show('home', 'nl')), true) && in_array('dronefotografie', $articleIds($show('services', 'nl')), true) && in_array('dronefotografie', $navAnchors($show('contact', 'nl')), true));
    $ctl->handle('POST', '/beheer/diensten/' . $idOf($pdo, 'people') . '/', [], $editPost($pdo, $idOf($pdo, 'people'), ['featured' => '1']));
    $cards = $homeAnchors($show('home', 'nl'));
    check('Uitlichting aanzetten: de dienst staat op de homepage, in de volgorde van het CMS (na de andere uitgelichte)', count($cards) === 4 && $cards[3] === 'mensen-aan-het-werk');
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['featured' => '1', 'published' => '']));
    check('Verbergen (concept): nergens zichtbaar, ook niet als uitgelicht', !in_array('dronefotografie', $articleIds($show('services', 'nl')), true) && !in_array('dronefotografie', $homeAnchors($show('home', 'nl')), true) && !in_array('dronefotografie', $navAnchors($show('about', 'nl')), true) && !in_array('drone-photography', $navAnchors($show('about', 'en')), true) && !str_contains($show('services', 'nl'), 'Dronefotografie'));
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['published' => '1']));
    check('Weer publiceren: terug op alle plekken', in_array('dronefotografie', $articleIds($show('services', 'nl')), true) && in_array('dronefotografie', $homeAnchors($show('home', 'nl')), true) && in_array('dronefotografie', $navAnchors($show('about', 'nl')), true));
    $snapshot = snapshot($pdo);
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['en' => ''], 'body' => ['en' => '']]));
    check('Een gepubliceerde dienst kan niet worden leeggemaakt in een taal', $r['status'] === 422 && snapshot($pdo) === $snapshot);
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['en' => ''], 'body' => ['en' => ''], 'published' => '']));
    check('Als concept mag de Engelse inhoud wel leeg worden; de Nederlandse website blijft dan zonder deze dienst', $r['status'] === 303 && !in_array('dronefotografie', $articleIds($show('services', 'nl')), true));
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['en' => 'Drone work'], 'body' => ['en' => 'Aerial text.'], 'published' => '1']));
    check('Een concept aanvullen en publiceren: de Engelse vertaling blijft hetzelfde anker gebruiken', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$drone} AND lang = 'en'") === 'drone-photography' && in_array('drone-photography', $articleIds($show('services', 'en')), true));

    // Concept zonder Engelse vertaling: vertaling aanmaken bij eerste invulling
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Alleen Nederlands', 'en' => ''], 'body' => ['nl' => 'Tekst', 'en' => ''], 'published' => '']));
    $concept = $lastId($pdo);
    $ctl->handle('POST', '/beheer/diensten/' . $concept . '/', [], $editPost($pdo, $concept, ['title' => ['en' => 'Dutch only'], 'body' => ['en' => 'Text'], 'published' => '1']));
    check('Engelse inhoud later toevoegen maakt de vertaling en het anker aan en publiceren lukt', text($pdo, "SELECT slug FROM page_item_translations WHERE item_id = {$concept} AND lang = 'en'") === 'dutch-only' && in_array('dutch-only', $articleIds($show('services', 'en')), true) && in_array('alleen-nederlands', $articleIds($show('services', 'nl')), true));

    // Foutieve adressen
    $bad = ['/beheer/diensten/9999/', '/beheer/diensten/0/', '/beheer/diensten/-1/', '/beheer/diensten/1e3/', '/beheer/diensten/abc/', '/beheer/diensten/' . $drone . '/extra/', '/beheer/diensten/' . $drone . '/actie/extra/', '/beheer/diensten/nieuw/extra/', '/beheer/diensten/' . $drone . '/onzin/'];
    $allBad = true;
    foreach ($bad as $url) {
        $r = $ctl->handle('GET', $url, [], []);
        $allBad = $allBad && in_array($r['status'], [404, 405], true);
    }
    check('Onbekende of ongeldige adressen geven een 404 (of 405 voor een actie)', $allBad);
    $pdo->exec("INSERT INTO pages (page_key, page_type) VALUES ('anders', 'standard')");
    $otherPage = scalar($pdo, "SELECT id FROM pages WHERE page_key = 'anders'");
    $pdo->exec("INSERT INTO page_items (page_id, item_group, item_key) VALUES ({$otherPage}, 'iets', 'a')");
    $foreign = $lastId($pdo);
    $r = $ctl->handle('GET', '/beheer/diensten/' . $foreign . '/', [], []);
    $r2 = $action($ctl, $foreign, 'archive');
    check('Een onderdeel van een andere pagina is geen dienst: niet te bewerken of te archiveren', $r['status'] === 404 && $r2['status'] === 404 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE id = {$foreign} AND archived_at IS NULL") === 1);

    // Validatie bij bewerken: alles of niets
    $snapshot = snapshot($pdo);
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Wel geldig'], 'body' => ['nl' => str_repeat('x', 4001)]]));
    check('Bij een fout wordt niets opgeslagen, ook niet het geldige deel, en het formulier blijft ingevuld', $r['status'] === 422 && snapshot($pdo) === $snapshot && str_contains((string)$r['body'], 'value="Wel geldig"') && str_contains((string)$r['body'], 'hooguit 4000 tekens'));
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], ['_csrf' => Csrf::token(), 'title' => 'geen lijst', 'body' => 'geen lijst']);
    check('Velden die geen lijst zijn geven een nette fout, geen crash', $r['status'] === 422 && snapshot($pdo) === $snapshot);

    // Databasefout
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $drone = $idOf($pdo, 'drone');
    $pdo->exec("CREATE TRIGGER test_blokkeer BEFORE UPDATE ON page_item_translations WHEN NEW.lang = 'en' BEGIN SELECT RAISE(ABORT, 'test'); END");
    $snapshot = snapshot($pdo);
    $r = $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Nieuw', 'en' => 'New'], 'featured' => '']));
    check('Databasefout tijdens opslaan: melding en alles teruggedraaid (ook de vlaggen en de Nederlandse vertaling)', $r['status'] === 500 && str_contains((string)$r['body'], 'Opslaan is mislukt') && snapshot($pdo) === $snapshot);

    // ------------------------------------------------------------ archiveren, reactiveren, volgorde
    echo "\nArchiveren, reactiveren en volgorde\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $drone = $idOf($pdo, 'drone');
    $initial = renderAll($pdo, $router);
    $itemsBefore = scalar($pdo, 'SELECT COUNT(*) FROM page_items');
    $translationsBefore = scalar($pdo, 'SELECT COUNT(*) FROM page_item_translations');
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['title' => ['nl' => 'Luchtbeelden'], 'regen' => ['nl' => '1']]));
    $aliasesBefore = scalar($pdo, 'SELECT COUNT(*) FROM page_item_slug_aliases');
    $r = $action($ctl, $drone, 'archive');
    check('Archiveren: doorsturen naar het overzicht met melding dat er niets is verwijderd', $r['status'] === 303 && $r['location'] === '/beheer/diensten/' && str_contains((string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'], 'Er is niets verwijderd.'));
    check('Archiveren verwijdert niets: dienst, vertalingen en aliassen blijven bestaan', scalar($pdo, 'SELECT COUNT(*) FROM page_items') === $itemsBefore && scalar($pdo, 'SELECT COUNT(*) FROM page_item_translations') === $translationsBefore && scalar($pdo, 'SELECT COUNT(*) FROM page_item_slug_aliases') === $aliasesBefore && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE id = {$drone} AND archived_at IS NOT NULL") === 1 && scalar($pdo, "SELECT is_visible FROM page_items WHERE id = {$drone}") === 1);
    $nl = $show('services', 'nl');
    check('Een gearchiveerde dienst is nergens publiek: dienstenpagina, homepage, menu en aliasankers (beide talen)', count($articleIds($nl)) === 5 && $aliasIds($nl) === [] && !in_array('luchtbeelden', $articleIds($nl), true) && count($homeAnchors($show('home', 'nl'))) === 3 && count($navAnchors($show('about', 'nl'))) === 5 && count($navAnchors($show('about', 'en'))) === 5 && !str_contains($nl, 'Luchtbeelden') && !str_contains($show('services', 'en'), 'Drone photography'));
    $body = (string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'];
    check('In het overzicht: status Gearchiveerd en de actie Reactiveren', str_contains($body, '>Gearchiveerd<') && str_contains($body, 'Reactiveren<span') && substr_count($body, 'Archiveren<span') === 5);
    $edit = (string)$ctl->handle('GET', '/beheer/diensten/' . $drone . '/', [], [])['body'];
    check('Een gearchiveerde dienst blijft bewerkbaar, met een duidelijke melding', str_contains($edit, 'Deze dienst is gearchiveerd en staat niet op de website.') && str_contains($edit, 'value="Luchtbeelden"'));
    $r = $action($ctl, $drone, 'archive');
    check('Twee keer archiveren: melding dat er niets is gewijzigd', $r['status'] === 303 && str_contains((string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'], 'Er is niets gewijzigd.'));
    $r = $action($ctl, $drone, 'restore');
    $nl = $show('services', 'nl');
    check('Reactiveren: de dienst is terug met titel, anker en aliasanker op de oude plek', $r['status'] === 303 && count($articleIds($nl)) === 6 && $articleIds($nl)[3] === 'luchtbeelden' && $aliasIds($nl) === ['dronefotografie'] && count($homeAnchors($show('home', 'nl'))) === 4 && count($navAnchors($show('about', 'nl'))) === 6);
    $r = $action($ctl, $drone, 'restore');
    check('Reactiveren van een dienst die niet gearchiveerd is: niets gewijzigd', $r['status'] === 303 && str_contains((string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'], 'Er is niets gewijzigd.'));
    // Concept blijft concept na archiveren en reactiveren
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['published' => '']));
    $action($ctl, $drone, 'archive');
    $action($ctl, $drone, 'restore');
    check('Archiveren en reactiveren behoudt de vorige status (een concept blijft een concept)', scalar($pdo, "SELECT is_visible FROM page_items WHERE id = {$drone}") === 0 && !in_array('luchtbeelden', $articleIds($show('services', 'nl')), true));
    $ctl->handle('POST', '/beheer/diensten/' . $drone . '/', [], $editPost($pdo, $drone, ['published' => '1']));

    $r = $action($ctl, $drone, 'onzin');
    check('Een onbekende actie wordt geweigerd', $r['status'] === 422);

    // Alles archiveren
    $keys = ['architecture', 'corporate', 'construction', 'drone', 'people', 'realestate'];
    foreach ($keys as $key) {
        $action($ctl, $idOf($pdo, $key), 'archive');
    }
    $nl = $show('services', 'nl');
    $en = $show('services', 'en');
    check('Alle diensten gearchiveerd: de website toont er geen en valt niet terug op de standaardlijst', $articleIds($nl) === [] && $articleIds($en) === [] && $homeAnchors($show('home', 'nl')) === [] && $navAnchors($show('about', 'nl')) === [] && Services::seeded() && PlaceholderContent::services('nl') === []);
    check('Alle pagina\'s blijven werken zonder diensten', str_contains($nl, 'class="service-grid"') && str_contains($show('home', 'en'), 'id="diensten"'));
    foreach ($keys as $key) {
        $action($ctl, $idOf($pdo, $key), 'restore');
    }
    $nl = $show('services', 'nl');
    check('Alles weer terugzetten: alle zes diensten zijn terug, ook de hernoemde met zijn nieuwe anker en alias', count($articleIds($nl)) === 6 && in_array('luchtbeelden', $articleIds($nl), true) && $aliasIds($nl) === ['dronefotografie'] && $mainOf($show('prints', 'nl')) === $mainOf($initial['prints.nl']));

    // Volgorde
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $initial = renderAll($pdo, $router);
    $idsBefore = $pdo->query('SELECT id, item_key FROM page_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $first = $idOf($pdo, 'architecture');
    $r = $action($ctl, $first, 'up');
    check('Bovenste dienst omhoog: niets gewijzigd en dat wordt gemeld', $r['status'] === 303 && str_contains((string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'], 'Er is niets gewijzigd.') && renderAll($pdo, $router) === $initial);
    $r = $action($ctl, $idOf($pdo, 'realestate'), 'down');
    check('Onderste dienst omlaag: niets gewijzigd', $r['status'] === 303 && renderAll($pdo, $router) === $initial);
    $r = $action($ctl, $first, 'down');
    $nl = $show('services', 'nl');
    check('Omlaag: de volgorde op de website verandert (Bedrijfsfotografie eerst)', $r['status'] === 303 && array_slice($articleIds($nl), 0, 2) === ['bedrijfsfotografie', 'architectuurfotografie'] && array_slice($articleIds($show('services', 'en')), 0, 2) === ['corporate-photography', 'architectural-photography']);
    check('De volgorde geldt ook voor het menu en de homepage', array_slice($navAnchors($show('about', 'nl')), 0, 2) === ['bedrijfsfotografie', 'architectuurfotografie'] && array_slice($homeAnchors($show('home', 'nl')), 0, 2) === ['bedrijfsfotografie', 'architectuurfotografie']);
    check('De volgorde is hergenummerd in tientallen, zonder dubbele nummers; id\'s en inhoud zijn gelijk', scalar($pdo, 'SELECT COUNT(DISTINCT sort_order) FROM page_items') === 6 && scalar($pdo, 'SELECT MIN(sort_order) FROM page_items') === 10 && scalar($pdo, 'SELECT MAX(sort_order) FROM page_items') === 60 && $idsBefore === $pdo->query('SELECT id, item_key FROM page_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $action($ctl, $first, 'up');
    check('Omhoog maakt het weer ongedaan: de website is weer gelijk aan het begin', renderAll($pdo, $router) === $initial);
    $action($ctl, $idOf($pdo, 'realestate'), 'up');
    $action($ctl, $idOf($pdo, 'realestate'), 'up');
    check('Meerdere keren verplaatsen werkt', array_slice($articleIds($show('services', 'nl')), 2, 4) === ['vastgoedfotografie', 'bouwfotografie', 'dronefotografie', 'mensen-aan-het-werk']);
    $body = (string)$ctl->handle('GET', '/beheer/diensten/', [], [])['body'];
    check('Het overzicht toont de nieuwe volgorde met nummers', strpos($body, '>Vastgoedfotografie</a>') < strpos($body, '>Bouwfotografie</a>') && str_contains($body, '<span class="order">6</span>'));

    // Nieuwe dienst komt achteraan, ook na verplaatsen
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost());
    $listed = $articleIds($show('services', 'nl'));
    check('Een nieuwe dienst komt altijd achteraan', $listed[count($listed) - 1] === 'interieurfotografie');

    // ------------------------------------------------------------ ankers: een centrale bron
    echo "\nAnkers en links\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['featured' => '1']));
    $ctl->handle('POST', '/beheer/diensten/' . $idOf($pdo, 'drone') . '/', [], $editPost($pdo, $idOf($pdo, 'drone'), ['title' => ['nl' => 'Dronebeelden', 'en' => 'Drone images'], 'regen' => ['nl' => '1', 'en' => '1']]));
    $action($ctl, $idOf($pdo, 'people'), 'archive');
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['title' => ['nl' => 'Concept', 'en' => 'Draft'], 'published' => '']));
    $consistent = true;
    $detail = '';
    foreach (['nl' => ['/diensten/', 'diensten'], 'en' => ['/en/services/', 'services']] as $code => [$base, $name]) {
        $servicesHtml = $show('services', $code);
        $ids = array_merge($articleIds($servicesHtml), $aliasIds($servicesHtml));
        foreach (['home', 'about', 'contact', 'portfolio', 'prints', 'workshops'] as $page) {
            $html = $show($page, $code);
            foreach ($navAnchors($html) as $anchor) {
                if (!in_array($anchor, $ids, true)) {
                    $consistent = false;
                    $detail .= ' ' . $page . '/' . $code . ':' . $anchor;
                }
            }
        }
        foreach ($homeAnchors($show('home', $code)) as $anchor) {
            if (!in_array($anchor, $ids, true)) {
                $consistent = false;
                $detail .= ' home-kaart/' . $code . ':' . $anchor;
            }
        }
        $all = [];
        preg_match_all('/\sid="([^"]+)"/', $servicesHtml, $m);
        $all = $m[1];
        if (count($all) !== count(array_unique($all))) {
            $consistent = false;
            $detail .= ' dubbele-id/' . $code;
        }
    }
    check('Elke link naar een dienst (menu op elke pagina, homepagekaarten) verwijst naar een anker dat op de dienstenpagina bestaat, in beide talen' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $consistent);
    check('Het menu en de dienstenpagina tonen dezelfde diensten in dezelfde volgorde', $navAnchors($show('about', 'nl')) === $articleIds($show('services', 'nl')) && $navAnchors($show('about', 'en')) === $articleIds($show('services', 'en')));
    check('Een gearchiveerd concept en een concept staan nergens; een uitgelichte nieuwe dienst staat op de homepage', !in_array('mensen-aan-het-werk', $navAnchors($show('about', 'nl')), true) && !in_array('concept', $articleIds($show('services', 'nl')), true) && in_array('interieurfotografie', $homeAnchors($show('home', 'nl')), true));
    $leak = false;
    foreach (array_merge(glob(base_path('app/Views/pages/*.php')) ?: [], glob(base_path('app/Views/partials/*.php')) ?: [], [base_path('app/Controllers/PageController.php')]) as $file) {
        $source = (string)file_get_contents($file);
        foreach (['architectuurfotografie', 'architectural-photography', 'dronefotografie', 'mensen-aan-het-werk#'] as $needle) {
            $leak = $leak || str_contains($source, $needle);
        }
    }
    check('Geen vaste ankers of dienstenlijsten in templates of de controller (alles via App\\Models\\Services)', !$leak);

    // Dezelfde website als voorheen
    echo "\nPublieke website ongewijzigd\n";
    $seeded = $fresh();
    $renderSeeded = renderAll($seeded, $router);
    $unseeded = $fresh(false);
    $renderConfig = renderAll($unseeded, $router);
    $same = true;
    $detail = '';
    foreach ($renderConfig as $name => $html) {
        if (preg_match('/^(prints|workshops|portfolio|about|contact)\./', $name) !== 1 && str_starts_with($name, 'home') === false && !str_starts_with($name, 'services')) {
            continue;
        }
        if ($renderSeeded[$name] !== $html) {
            $same = false;
            $detail .= ' ' . $name;
        }
    }
    check('De seed-inhoud geeft dezelfde publieke pagina\'s als de standaardlijst uit de configuratie (home, diensten en alle andere pagina\'s, NL en EN)' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $same);
    check('Zonder diensten in de database geldt de standaardlijst, met vier uitgelichte diensten op de homepage', substr_count($renderConfig['home.nl'], 'class="service-card"') === 4 && substr_count($renderConfig['services.nl'], 'class="service"') === 6);
    check('Met seed-inhoud: zes diensten en vier op de homepage', substr_count($renderSeeded['home.nl'], 'class="service-card"') === 4 && substr_count($renderSeeded['services.en'], 'class="service"') === 6 && !str_contains($renderSeeded['services.nl'], 'anchor-alias'));
    $ctl = $loggedIn($seeded);
    $drone = $idOf($seeded, 'drone');
    $action($ctl, $drone, 'archive');
    $action($ctl, $drone, 'restore');
    $ctl->handle('POST', '/beheer/diensten/nieuw/', [], $newPost(['published' => '']));
    $after = renderAll($seeded, $router);
    check('Archiveren en terugzetten plus een concept toevoegen laten alle 14 publieke pagina\'s byte voor byte gelijk', $after === $renderSeeded);

    // ------------------------------------------------------------ structuur
    echo "\nStructuur en techniek\n";
    $sources = [
        'ServiceAdmin' => (string)file_get_contents(base_path('app/Admin/ServiceAdmin.php')),
        'Services' => (string)file_get_contents(base_path('app/Models/Services.php')),
        'AdminController' => (string)file_get_contents(base_path('app/Admin/AdminController.php')),
        'PageAdmin' => (string)file_get_contents(base_path('app/Admin/PageAdmin.php')),
    ];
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
    foreach (['INSERT OR', 'ON CONFLICT', 'REPLACE INTO', 'ON DUPLICATE', 'GROUP_CONCAT', 'IFNULL', 'strftime', 'PRAGMA', 'AUTOINCREMENT', 'RANDOM()'] as $needle) {
        foreach (['ServiceAdmin', 'Services'] as $name) {
            $mysqlSafe = $mysqlSafe && !str_contains($sources[$name], $needle);
        }
    }
    check('De diensten gebruiken alleen standaard-SQL (SQLite en MySQL)', $mysqlSafe);
    $migration = (string)file_get_contents(base_path('database/migrations/004_services_management.sql'));
    check('Migratie 004 gebruikt alleen de gedocumenteerde plaatshouders en standaard-SQL, en verwijdert niets', str_contains($migration, '{{PK}}') && str_contains($migration, '{{FK}}') && str_contains($migration, '{{ENGINE}}') && !preg_match('/\b(DROP|DELETE|TRUNCATE)\b/i', (string)preg_replace('/^--.*$/m', '', $migration)) && !str_contains($migration, 'PRAGMA') && !str_contains($migration, 'AUTOINCREMENT'));
    $noUpload = true;
    foreach (['app/Admin/ServiceAdmin.php', 'app/Models/Services.php', 'app/Views/admin/services.php', 'app/Views/admin/service-edit.php'] as $file) {
        $source = (string)file_get_contents(base_path($file));
        foreach (['$_FILES', 'move_uploaded_file', 'type="file"', 'imagecreatefrom', 'enctype'] as $needle) {
            $noUpload = $noUpload && !str_contains($source, $needle);
        }
    }
    check('Geen uploadfunctionaliteit en geen tijdelijke afbeeldingsoplossing (de mediamodule volgt)', $noUpload);
    $noScripts = true;
    foreach (['app/Views/admin/services.php', 'app/Views/admin/service-edit.php'] as $file) {
        $source = (string)file_get_contents(base_path($file));
        $noScripts = $noScripts && !str_contains($source, '<script') && !str_contains($source, 'style="');
    }
    check('De nieuwe beheerviews gebruiken geen scripts en geen inline stijlen (past bij de Content-Security-Policy)', $noScripts);
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    $js = (string)file_get_contents(base_path('public/assets/js/site.js'));
    check('CSS en JavaScript van de publieke site zijn niet aangeraakt', !str_contains($css, 'anchor-alias') && !str_contains($css, 'inline-form') && !str_contains($js, 'beheer'));
    $dashboard = (string)$loggedIn($fresh())->handle('GET', '/beheer/', [], [])['body'];
    check('Het dashboard en de beheerbalk verwijzen naar Diensten', str_contains($dashboard, 'href="/beheer/diensten/"') && str_contains($dashboard, 'Welkom, Hans Vos'));
    check('De generieke kern is niet overgegeneraliseerd: eigen klasse en eigen formulier voor diensten', class_exists(ServiceAdmin::class) && class_exists(Services::class) && !str_contains($sources['ServiceAdmin'], 'workshop') && !str_contains($sources['ServiceAdmin'], 'portfolio'));
    check('De Content-klasse heeft geen eigen dienstenlijst meer (een bron)', !method_exists(Content::class, 'items'));
    check('De nulmeting van de publieke site is aanwezig (php tests/baseline.php --check)', is_file(base_path('tests/baseline/manifest.json')) && count(glob(base_path('tests/baseline/*.html')) ?: []) >= 22);
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
