<?php
declare(strict_types=1);

/**
 * Automatische controles voor de uitbreiding "gebruiksgemak van de mediabibliotheek":
 *   1. live zoeken (markup, CSP, geen-JavaScript-terugval, bestaand filtergedrag),
 *   2. de verborgen importcategorie websitebeelden (PhotoImporter, publieke site, mediafilter, controlescript),
 *   3. 48 foto's per pagina (paginering, lazy loading, kleine varianten, aantal queries).
 * Gebruik: php tests/media-ux.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database en mediamap: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * Het gedrag van admin-media.js zelf test je met tests/js/admin-media.test.js (Node + jsdom, optioneel).
 * Wat hier NIET getest wordt: de weergave en het typen in een echte browser, en MySQL (alleen SQLite; de SQL is standaard-SQL).
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\MediaAdmin;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\PhotoImporter;
use App\Core\Session;
use App\Models\Portfolio;

/** Telt hoe vaak een statement wordt uitgevoerd (om te laten zien dat het aantal queries niet met het aantal foto's groeit). */
final class CountingStatement extends PDOStatement
{
    public static int $executes = 0;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        self::$executes++;
        return parent::execute($params);
    }
}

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
        is_dir($path) && !is_link($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($directory);
}

function scalar(PDO $pdo, string $sql): int
{
    return (int)$pdo->query($sql)->fetchColumn();
}

function cards(string $html): int
{
    return substr_count($html, '<li class="media-card');
}

$work = sys_get_temp_dir() . '/hansvos-media-ux-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
$mediaDir = $work . '/media';
mkdir($mediaDir, 0755, true);

// Zonder media.per_page in de configuratie: de standaard moet gelden (eerste controle hieronder).
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'media-ux-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
$pdo = Database::connection();
(new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4; // alleen in de tests: snel hashen
$good = 'Zomerwind-4471-boven';

$counter = 0;
$fresh = static function () use ($work, &$counter): PDO {
    $counter++;
    $connection = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/t' . $counter . '.sqlite']]);
    (new Migrator($connection, 'sqlite', base_path('database/migrations')))->migrate();
    return $connection;
};

try {
    // ------------------------------------------------------------ instelling
    echo "Aantal foto's per pagina (instelling)\n";
    check('Standaard 48 in het overzicht, 24 in listing() zelf (paginakiezer voor pagina-afbeeldingen)', MediaAdmin::overviewPerPage() === 48 && MediaAdmin::OVERVIEW_PER_PAGE === 48 && MediaAdmin::PER_PAGE === 24);
    $cases = [[60, 60], ['60', 60], [12, 12], [100, 100], [11, 48], [101, 48], [0, 48], [-5, 48], ['abc', 48], ['6x', 48], ['', 48], [4.5, 48], [true, 48], [[60], 48]];
    $allOk = true;
    $detail = '';
    foreach ($cases as [$input, $expected]) {
        Config::merge(['media' => ['per_page' => $input]]);
        if (MediaAdmin::overviewPerPage() !== $expected) {
            $allOk = false;
            $detail .= ' [' . json_encode($input) . ']';
        }
    }
    check('media.per_page: 12 tot en met 100 geldt, alles anders valt terug op 48' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $allOk);
    Config::merge(['media' => ['per_page' => null]]);
    check('Een lege instelling valt terug op 48', MediaAdmin::overviewPerPage() === 48);

    // ------------------------------------------------------------ fixture
    // 4 zichtbare categorieen en 1 verborgen (websitebeelden). 130 actieve foto's: foto i staat in categorie ((i-1) % 4) + 1.
    // Foto 121 t/m 130 staan ook in de verborgen categorie.
    $categoryDefs = [
        1 => ['Architectuur & Industrie', 'architectuur-industrie', 'architecture-industry', 1],
        2 => ['Mensen aan het werk', 'mensen-aan-het-werk', 'people-at-work', 1],
        3 => ['Luchtfotografie', 'luchtfotografie', 'aerial-photography', 1],
        4 => ['Vrij werk', 'vrij-werk', 'personal-work', 1],
        5 => ['Websitebeelden', 'websitebeelden', 'website-images', 0],
    ];
    foreach ($categoryDefs as $n => [$title, $slugNl, $slugEn, $visible]) {
        $pdo->prepare('INSERT INTO categories (sort_order, is_visible) VALUES (?, ?)')->execute([$n * 10, $visible]);
        $categoryId = (int)$pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)');
        $insert->execute([$categoryId, 'nl', $title, $slugNl]);
        $insert->execute([$categoryId, 'en', $title, $slugEn]);
    }
    $key = static fn(int $i): string => sprintf('foto-%03d-abcdef123456', $i);
    for ($i = 1; $i <= 130; $i++) {
        $variants = json_encode([['w' => 640, 'f' => $key($i) . '-640.webp'], ['w' => 1280, 'f' => $key($i) . '-1280.webp'], ['w' => 2000, 'f' => $key($i) . '-2000.webp']]);
        $pdo->prepare(
            'INSERT INTO photos (file_key, width, height, variants, sha256, original_filename, original_width, original_height, original_bytes) '
            . 'VALUES (?, 2000, 1333, ?, ?, ?, 4000, 2667, ?)'
        )->execute([$key($i), $variants, hash('sha256', (string)$i), sprintf('IMG_%03d.jpg', $i), 4000000 + $i]);
        $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute([$i, ($i - 1) % 4 + 1, $i * 10]);
        if ($i >= 121) {
            $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, 5, ?)')->execute([$i, $i * 10]);
        }
    }

    Session::useMemory();
    AdminUsers::create($pdo, 'hans', $good, 'Hans Vos');
    $ctl = new AdminController($pdo);
    $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $good]);
    $overview = static fn(array $get = []): array => $ctl->handle('GET', '/beheer/media/', $get, []);

    // ------------------------------------------------------------ 48 per pagina
    echo "\n48 foto's per pagina\n";
    Config::merge(['media' => ['per_page' => 48]]);
    $r = $overview();
    $body = (string)$r['body'];
    check('Pagina 1 toont 48 foto\'s, de nieuwste eerst', $r['status'] === 200 && cards($body) === 48 && str_contains($body, 'href="/beheer/media/130/"') && str_contains($body, 'href="/beheer/media/83/"') && !str_contains($body, 'href="/beheer/media/82/"'));
    check('Telling en paginering: Foto 1 tot en met 48 van 130, pagina 1 van 3', str_contains($body, 'Foto 1 tot en met 48 van 130.') && str_contains($body, 'Pagina 1 van 3') && str_contains($body, 'pagina=2'));
    $body2 = (string)$overview(['pagina' => '2'])['body'];
    $body3 = (string)$overview(['pagina' => '3'])['body'];
    check('Pagina 2: 48 foto\'s, pagina 3: de laatste 34', cards($body2) === 48 && str_contains($body2, 'Foto 49 tot en met 96 van 130.') && cards($body3) === 34 && str_contains($body3, 'Foto 97 tot en met 130 van 130.') && str_contains($body3, 'rel="prev"') && !str_contains($body3, 'rel="next"'));
    $seen = [];
    foreach ([$body, $body2, $body3] as $html) {
        preg_match_all('#href="/beheer/media/(\d+)/"#', $html, $m);
        $seen = array_merge($seen, $m[1]);
    }
    check('Alle 130 foto\'s komen precies een keer voor over de drie pagina\'s (geen gaten, geen dubbelen)', count($seen) === 130 && count(array_unique($seen)) === 130);
    $body4 = (string)$overview(['pagina' => '99'])['body'];
    check('Een te hoog paginanummer valt terug op de laatste pagina', str_contains($body4, 'Pagina 3 van 3'));

    Config::merge(['media' => ['per_page' => 60]]);
    $b60 = (string)$overview()['body'];
    $b60c = (string)$overview(['pagina' => '3'])['body'];
    check('Met media.per_page = 60: 60 foto\'s per pagina en 3 pagina\'s (60, 60, 10)', cards($b60) === 60 && str_contains($b60, 'Pagina 1 van 3') && cards($b60c) === 10);
    Config::merge(['media' => ['per_page' => 48]]);

    $admin = new MediaAdmin($pdo);
    $default = $admin->listing([]);
    check('listing() zonder tweede argument blijft 24 per pagina (paginakiezer voor pagina-afbeeldingen ongewijzigd)', count($default['rows']) === 24 && $default['perPage'] === 24 && $default['pages'] === 6);
    $large = $admin->listing([], 1000);
    check('Een te groot aantal per pagina wordt begrensd op 100', count($large['rows']) === 100 && $large['perPage'] === 100);
    $controller = (string)file_get_contents(base_path('app/Admin/AdminController.php'));
    check('Mediaoverzicht, portfolio en de paginakiezer gebruiken dezelfde paginagrootte', substr_count($controller, '->listing(') === 3 && substr_count($controller, 'MediaAdmin::overviewPerPage()') === 3);

    // ------------------------------------------------------------ lazy loading en kleine varianten
    echo "\nThumbnails\n";
    preg_match_all('#<img class="media-card__thumb" src="([^"]+)"([^>]*)>#', $body, $imgs);
    $allSmall = count($imgs[1]) === 48;
    foreach ($imgs[1] as $src) {
        $allSmall = $allSmall && preg_match('#^/media/photos/foto-\d{3}-abcdef123456-640\.webp$#', $src) === 1;
    }
    check('Alle 48 thumbnails gebruiken de kleinste bestaande WebP-variant (640 px)', $allSmall);
    check('Geen grote varianten en geen originelen als afbeelding in het overzicht', !str_contains($body, '-1280.webp') && !str_contains($body, '-2000.webp') && preg_match('#<img[^>]+src="[^"]*\.(jpe?g|png)"#i', $body) !== 1);
    $lazy = 0;
    foreach ($imgs[2] as $attributes) {
        $lazy += (str_contains($attributes, 'loading="lazy"') && str_contains($attributes, 'decoding="async"')) ? 1 : 0;
    }
    check('Alle thumbnails laden uitgesteld (loading="lazy") en decoderen asynchroon', $lazy === 48);

    // ------------------------------------------------------------ queries
    echo "\nDatabasequeries\n";
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountingStatement::class]);
    $measure = static function (int $perPage) use ($pdo): int {
        CountingStatement::$executes = 0;
        (new MediaAdmin($pdo))->listing(['pagina' => '1'], $perPage);
        return CountingStatement::$executes;
    };
    $small = $measure(12);
    $medium = $measure(48);
    $big = $measure(100);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    check('Het aantal queries is gelijk bij 12, 48 en 100 foto\'s per pagina (geen N+1): ' . $small . ', ' . $medium . ', ' . $big, $small === $medium && $medium === $big);
    check('Per overzicht hooguit 4 queries (aantal, categorieen, foto\'s, categorieen per foto)', $medium <= 4);
    $source = (string)file_get_contents(base_path('app/Admin/MediaAdmin.php'));
    check('categoriesFor() krijgt de al geladen categorieen mee (geen tweede categoriequery)', str_contains($source, '$this->categoriesFor($ids, $categories)') && str_contains($source, '$categories ??= $this->categories();'));
    $heavy = memory_get_peak_usage(true);
    (new MediaAdmin($pdo))->listing([], 100);
    check('Geheugen: een pagina van 100 foto\'s kost geen merkbaar extra geheugen (minder dan 2 MB boven de piek)', memory_get_peak_usage(true) - $heavy < 2 * 1024 * 1024);

    // ------------------------------------------------------------ live zoeken: markup, terugval, CSP
    echo "\nLive zoeken\n";
    check('Het GET-formulier werkt zonder JavaScript: method get, action, zoekveld en knop Filteren', str_contains($body, '<form method="get" action="/beheer/media/" class="filters" data-live-search>') && str_contains($body, 'name="zoek"') && str_contains($body, 'type="submit">Filteren</button>') && str_contains($body, 'name="categorie"') && str_contains($body, 'name="status"'));
    check('Het formulier heeft geen paginaveld: elke nieuwe zoekopdracht begint op pagina 1', !str_contains($body, 'name="pagina"'));
    check('Het resultatengebied is herkenbaar voor het script en bevat foto\'s en paginering', str_contains($body, '<div data-media-results>') && substr_count($body, '<nav class="pager"') === 1 && strpos($body, '<div data-media-results>') < strpos($body, 'class="media-grid"') && strpos($body, 'class="media-grid"') < strpos($body, '<nav class="pager"'));
    check('Alleen de eigen scriptbestanden worden geladen, met defer, en er is geen inline script', preg_match('#<script src="/assets/js/admin-media\.js\?v=\d+" defer></script>#', $body) === 1 && preg_match('#<script src="/assets/js/admin-upload\.js\?v=\d+" defer></script>#', $body) === 1 && substr_count($body, '<script') === 2 && preg_match('/<script(?![^>]*\bsrc=)/i', $body) !== 1 && !str_contains($body, 'onclick') && !str_contains($body, 'style="'));
    check('Het scriptbestand bestaat en is niet leeg', is_file(base_path('public/assets/js/admin-media.js')) && filesize(base_path('public/assets/js/admin-media.js')) > 500);
    $js = (string)file_get_contents(base_path('public/assets/js/admin-media.js'));
    check('Het script gebruikt 300 ms debounce, breekt oude verzoeken af en vervangt geen HTML via innerHTML', str_contains($js, 'DELAY = 300') && str_contains($js, 'AbortController') && !str_contains($js, 'innerHTML') && !str_contains($js, 'eval('));

    $headers = implode("\n", $r['headers']);
    check('CSP van het mediaoverzicht: script en fetch alleen naar de eigen site, de rest blijft dicht', str_contains($headers, "default-src 'none'; script-src 'self'; connect-src 'self';") && str_contains($headers, "style-src 'self'") && str_contains($headers, "frame-ancestors 'none'") && !str_contains($headers, 'unsafe-inline') && !str_contains($headers, 'unsafe-eval'));
    check('De overige beheerheaders van het overzicht zijn ongewijzigd', str_contains($headers, 'Cache-Control: no-store') && str_contains($headers, 'X-Robots-Tag: noindex, nofollow') && str_contains($headers, 'X-Frame-Options: DENY'));
    $strict = true;
    foreach (['/beheer/', '/beheer/media/1/', '/beheer/paginas/', '/beheer/diensten/'] as $url) {
        $other = $ctl->handle('GET', $url, [], []);
        $strict = $strict && !str_contains(implode("\n", $other['headers']), 'script-src') && !str_contains(implode("\n", $other['headers']), 'connect-src') && !str_contains((string)($other['body'] ?? ''), '<script');
    }
    check('Alle andere beheerpagina\'s houden de strikte CSP zonder script-src en laden geen script (dashboard, detail, pagina\'s, diensten)', $strict);
    $redirect = $ctl->handle('GET', '/beheer/uitloggen/', [], []);
    check('Een omleiding krijgt de strikte standaardheaders', !str_contains(implode("\n", $redirect['headers']), 'script-src'));

    // Zoeken: logica ongewijzigd en filters blijven staan
    $kept = (string)$overview(['zoek' => 'IMG_01', 'categorie' => '2', 'status' => 'alle', 'pagina' => '2'])['body'];
    check('Zoekterm, categorie en status blijven in het formulier staan', str_contains($kept, 'value="IMG_01"') && str_contains($kept, '<option value="2" selected>') && str_contains($kept, '<option value="alle" selected>'));
    $urlKept = MediaAdmin::url(['q' => 'IMG_01', 'status' => 'alle', 'category' => 2, 'page' => 1], 2);
    check('Paginalinks nemen zoekterm, categorie en status mee; een nieuw filter heeft geen paginaparameter', str_contains($urlKept, 'zoek=IMG_01') && str_contains($urlKept, 'categorie=2') && str_contains($urlKept, 'status=alle') && str_contains($urlKept, 'pagina=2') && !str_contains(MediaAdmin::url(['q' => 'IMG_01', 'status' => 'actief', 'category' => 0, 'page' => 1]), 'pagina'));
    $a = array_column($admin->listing(['zoek' => 'IMG_0'], 24)['rows'], 'id');
    $b = array_column($admin->listing(['zoek' => 'IMG_0'], 48)['rows'], 'id');
    check('De zoekresultaten zijn onafhankelijk van de paginagrootte (zelfde volgorde, zelfde totaal)', $a === array_slice($b, 0, 24) && $admin->listing(['zoek' => 'IMG_0'], 24)['total'] === $admin->listing(['zoek' => 'IMG_0'], 48)['total'] && count($b) === 48);
    $inject = $admin->listing(['zoek' => "x' OR 1=1 --"], 48);
    $wild = $admin->listing(['zoek' => '%'], 48);
    check('Veilige parameterbinding: SQL-tekens in de zoekterm geven niets terug, % en _ zijn gewone tekens', $inject['total'] === 0 && $wild['total'] === 0 && scalar($pdo, 'SELECT COUNT(*) FROM photos') === 130);
    $cat2 = $admin->listing(['categorie' => '2', 'zoek' => 'IMG_'], 48);
    check('Zoeken binnen een categorie blijft binnen die categorie', $cat2['total'] === 33 && count($cat2['rows']) === 33);

    // ------------------------------------------------------------ bestaand gedrag
    echo "\nBestaand gedrag blijft werken\n";
    $noToken = $ctl->handle('POST', '/beheer/media/5/actie/', [], ['action' => 'archive']);
    check('Archiveren zonder CSRF-token wordt nog steeds geweigerd', $noToken['status'] === 403 && scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE archived_at IS NOT NULL') === 0);
    $done = $ctl->handle('POST', '/beheer/media/5/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'archive']);
    $active = (string)$overview(['pagina' => '3'])['body'];
    $archivedList = (string)$overview(['status' => 'gearchiveerd'])['body'];
    check('Archiveren werkt: weg uit het actieve overzicht (129 foto\'s), zichtbaar onder Gearchiveerd', $done['status'] === 303 && str_contains($active, 'van 129.') && cards($archivedList) === 1 && str_contains($archivedList, 'href="/beheer/media/5/"'));
    $back = $ctl->handle('POST', '/beheer/media/5/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'restore']);
    check('Terugzetten werkt: weer 130 actieve foto\'s', $back['status'] === 303 && str_contains((string)$overview(['pagina' => '3'])['body'], 'van 130.'));
    $detail = $ctl->handle('GET', '/beheer/media/5/', [], []);
    check('De detailpagina werkt en laadt geen script', $detail['status'] === 200 && str_contains((string)$detail['body'], 'name="_csrf"') && !str_contains((string)$detail['body'], '<script'));
    $anon = (new AdminController($pdo));
    Session::useMemory();
    $guest = $anon->handle('GET', '/beheer/media/', [], []);
    check('Zonder inloggen is het overzicht niet bereikbaar (toegangscontrole)', $guest['status'] === 302 && $guest['location'] === '/beheer/inloggen/');
    Session::useMemory();
    $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $good]);

    // ------------------------------------------------------------ categorie websitebeelden
    echo "\nVerborgen categorie websitebeelden\n";
    check('Er is geen nieuwe databasemigratie: alleen 001 tot en met 007', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql', '006_records.sql', '007_portfolio_archive.sql']);
    check('De catalogusmapping neemt websitebeelden mee, naar dezelfde mapnaam als de importer verwacht', str_contains((string)file_get_contents(base_path('scripts/build-catalog-import.php')), "'websitebeelden' => 'websitebeelden'") && array_keys(PhotoImporter::HIDDEN_CATEGORIES) === ['websitebeelden']);
    check('De categorie staat niet in de publieke placeholderlijst (geen publieke tab)', !str_contains((string)file_get_contents(base_path('config/placeholder_content.php')), 'websitebeelden'));

    $adminList = $admin->listing([]);
    $titles = array_column($adminList['categories'], 'title');
    check('Het categoriefilter van de mediabibliotheek toont de verborgen categorie naast de vier andere', in_array('Websitebeelden', $titles, true) && count($adminList['categories']) === 5);
    $filterHtml = (string)$overview()['body'];
    check('Het filter in het overzicht bevat de optie Websitebeelden', str_contains($filterHtml, '>Websitebeelden</option>'));
    $hiddenFilter = $admin->listing(['categorie' => '5'], 48);
    check('Filteren op de verborgen categorie geeft precies de gekoppelde foto\'s (10)', $hiddenFilter['total'] === 10 && count($hiddenFilter['rows']) === 10);
    $tabs = Portfolio::tabs('nl', $pdo);
    $slugs = array_column($tabs, 'slug');
    check('Publieke site: de verborgen categorie is geen tab, geen menu-item en geen oude URL', count($tabs) === 4 && !in_array('websitebeelden', $slugs, true) && count(Portfolio::categories('nl', false, $pdo)) === 4 && Portfolio::legacyRedirect('/portfolio/websitebeelden/', $pdo) === null);

    $requirements = PhotoImporter::missingRequirements();
    if ($requirements !== []) {
        echo '  overgeslagen (importer): ' . implode(' ', $requirements) . "\n";
    } else {
        $make = static function (int $shade): string {
            $im = imagecreatetruecolor(800, 500);
            imagefilledrectangle($im, 0, 0, 800, 500, imagecolorallocate($im, $shade, 40, 40));
            imagefilledrectangle($im, 200, 125, 600, 375, imagecolorallocate($im, 200, 200, $shade));
            ob_start();
            imagejpeg($im, null, 85);
            return (string)ob_get_clean();
        };
        $source = $work . '/raw';
        foreach (['architectuur-industrie', 'websitebeelden'] as $folder) {
            mkdir($source . '/' . $folder, 0755, true);
        }
        file_put_contents($source . '/architectuur-industrie/Gebouw.jpg', $make(60));
        file_put_contents($source . '/websitebeelden/huiskamer-1-.jpg', $make(90));
        file_put_contents($source . '/websitebeelden/kantoor-1-.jpg', $make(120));
        $originalsBefore = md5((string)json_encode([md5_file($source . '/architectuur-industrie/Gebouw.jpg'), md5_file($source . '/websitebeelden/huiskamer-1-.jpg'), md5_file($source . '/websitebeelden/kantoor-1-.jpg')]));

        // Proefrun schrijft niets
        $dry = $fresh();
        (new PhotoImporter($dry, $work . '/media-dry', ['nl', 'en']))->import($source, null, true);
        check('Proefrun maakt geen categorie en schrijft niets', scalar($dry, 'SELECT COUNT(*) FROM categories') === 0 && !is_dir($work . '/media-dry'));

        // Eerste import
        $db = $fresh();
        $logLines = [];
        $importer = new PhotoImporter($db, $work . '/media-i', ['nl', 'en']);
        $first = $importer->import($source, null, false, static function (string $line) use (&$logLines): void {
            $logLines[] = $line;
        });
        check('Import: drie foto\'s, geen fouten', $first['imported'] === 3 && $first['failed'] === 0 && $first['errors'] === []);
        check('Import: vijf categorieen, waarvan een verborgen, met NL- en EN-vertaling', scalar($db, 'SELECT COUNT(*) FROM categories') === 5 && scalar($db, 'SELECT COUNT(*) FROM categories WHERE is_visible = 0') === 1 && scalar($db, 'SELECT COUNT(*) FROM categories WHERE is_visible = 1') === 4);
        $hidden = $db->query("SELECT c.id, c.sort_order, t.lang, t.title, t.slug FROM categories c JOIN category_translations t ON t.category_id = c.id WHERE c.is_visible = 0 ORDER BY t.lang")->fetchAll(PDO::FETCH_ASSOC);
        check('De verborgen categorie heet Websitebeelden / Website images en staat achteraan', count($hidden) === 2 && $hidden[0]['lang'] === 'en' && $hidden[0]['slug'] === 'website-images' && $hidden[0]['title'] === 'Website images' && $hidden[1]['lang'] === 'nl' && $hidden[1]['slug'] === 'websitebeelden' && $hidden[1]['title'] === 'Websitebeelden' && (int)$hidden[1]['sort_order'] === (int)$db->query('SELECT MAX(sort_order) FROM categories')->fetchColumn());
        $hiddenId = (int)$hidden[0]['id'];
        check('De twee websitebeelden zijn aan de verborgen categorie gekoppeld, de gebouwfoto niet', scalar($db, "SELECT COUNT(*) FROM photo_category WHERE category_id = {$hiddenId}") === 2 && scalar($db, 'SELECT COUNT(*) FROM photo_category') === 3);
        check('De import meldt dat de verborgen categorie is aangemaakt', count(array_filter($logLines, static fn(string $l): bool => str_contains($l, 'verborgen categorie'))) === 1);
        check('Publieke site na de import: nog vier tabs, geen websitebeelden', count(Portfolio::tabs('nl', $db)) === 4 && !in_array('websitebeelden', array_column(Portfolio::tabs('nl', $db), 'slug'), true));
        check('Mediabibliotheek na de import: filter toont de categorie en de twee foto\'s', (new MediaAdmin($db))->listing(['categorie' => (string)$hiddenId], 48)['total'] === 2);
        check('De originelen zijn ongewijzigd', $originalsBefore === md5((string)json_encode([md5_file($source . '/architectuur-industrie/Gebouw.jpg'), md5_file($source . '/websitebeelden/huiskamer-1-.jpg'), md5_file($source . '/websitebeelden/kantoor-1-.jpg')])));

        // Tweede import: geen dubbelen
        $filesBefore = count(glob($work . '/media-i/*.webp') ?: []);
        $second = $importer->import($source);
        check('Opnieuw importeren: niets nieuw, geen tweede categorie, geen dubbele koppelingen of bestanden', $second['imported'] === 0 && $second['skipped'] === 3 && $second['linked'] === 0 && scalar($db, 'SELECT COUNT(*) FROM categories') === 5 && scalar($db, 'SELECT COUNT(*) FROM category_translations') === 10 && scalar($db, 'SELECT COUNT(*) FROM photo_category') === 3 && scalar($db, 'SELECT COUNT(*) FROM photos') === 3 && count(glob($work . '/media-i/*.webp') ?: []) === $filesBefore);

        // Nieuwe importer-instantie op dezelfde database (een latere run)
        $third = (new PhotoImporter($db, $work . '/media-i', ['nl', 'en']))->import($source);
        check('Een latere run met een nieuwe importer geeft ook geen dubbele categorie', $third['imported'] === 0 && scalar($db, 'SELECT COUNT(*) FROM categories') === 5);

        // Bestaande categorie wordt hergebruikt en niet aangepast
        $existing = $fresh();
        $existing->exec("INSERT INTO categories (sort_order, is_visible) VALUES (77, 1)");
        $existingId = (int)$existing->lastInsertId();
        $existing->prepare("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, 'nl', 'Mijn websitebeelden', 'websitebeelden')")->execute([$existingId]);
        $existing->prepare("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, 'en', 'My site images', 'website-images')")->execute([$existingId]);
        $r = (new PhotoImporter($existing, $work . '/media-e', ['nl', 'en']))->import($source);
        check('Bestaat de categorie al (op slug), dan wordt hij hergebruikt: geen tweede, niet gewijzigd', $r['failed'] === 0 && scalar($existing, "SELECT COUNT(*) FROM categories WHERE id = {$existingId} AND is_visible = 1 AND sort_order = 77") === 1 && scalar($existing, "SELECT COUNT(*) FROM category_translations WHERE slug IN ('websitebeelden', 'website-images')") === 2 && scalar($existing, "SELECT COUNT(*) FROM photo_category WHERE category_id = {$existingId}") === 2 && scalar($existing, 'SELECT COUNT(*) FROM categories') === 5);

        // Zonder map of met een lege map: geen verborgen categorie
        $plainSource = $work . '/raw-plain';
        mkdir($plainSource . '/architectuur-industrie', 0755, true);
        file_put_contents($plainSource . '/architectuur-industrie/Gebouw.jpg', $make(60));
        $plain = $fresh();
        (new PhotoImporter($plain, $work . '/media-p', ['nl', 'en']))->import($plainSource);
        check('Zonder map websitebeelden maakt de import de verborgen categorie niet aan (gedrag van voor deze uitbreiding)', scalar($plain, 'SELECT COUNT(*) FROM categories') === 4 && scalar($plain, 'SELECT COUNT(*) FROM categories WHERE is_visible = 0') === 0);
        mkdir($plainSource . '/websitebeelden', 0755, true);
        $emptyFolder = $fresh();
        (new PhotoImporter($emptyFolder, $work . '/media-q', ['nl', 'en']))->import($plainSource);
        check('Een lege map websitebeelden maakt ook geen categorie aan', scalar($emptyFolder, 'SELECT COUNT(*) FROM categories') === 4);

        // Bestaande foto in een andere categorie: geen koppeling of rij gewijzigd door een latere import met websitebeelden
        $reuse = $fresh();
        $sourceTwo = $work . '/raw-two';
        mkdir($sourceTwo . '/architectuur-industrie', 0755, true);
        file_put_contents($sourceTwo . '/architectuur-industrie/Gebouw.jpg', $make(60));
        $importerTwo = new PhotoImporter($reuse, $work . '/media-r', ['nl', 'en']);
        $importerTwo->import($sourceTwo);
        $photoBefore = md5((string)json_encode($reuse->query('SELECT * FROM photos WHERE id = 1')->fetchAll(PDO::FETCH_ASSOC)));
        $linksBefore = md5((string)json_encode($reuse->query('SELECT * FROM photo_category WHERE photo_id = 1')->fetchAll(PDO::FETCH_ASSOC)));
        $importerTwo->import($source);
        check('Een latere import met websitebeelden laat een bestaande foto en haar koppelingen onaangeroerd', md5((string)json_encode($reuse->query('SELECT * FROM photos WHERE id = 1')->fetchAll(PDO::FETCH_ASSOC))) === $photoBefore && md5((string)json_encode($reuse->query('SELECT * FROM photo_category WHERE photo_id = 1')->fetchAll(PDO::FETCH_ASSOC))) === $linksBefore && scalar($reuse, 'SELECT COUNT(*) FROM photos') === 3 && scalar($reuse, 'SELECT COUNT(*) FROM photo_category') === 3);

        // ------------------------------------------------------------ controlescript
        echo "\nControlescript check-website-images.php (alleen lezen)\n";
        $photosDir = $work . '/photos-clean';
        $names = ['2024/09/landscapes.jpg' => 70, '2025/08/olijfboom.jpg' => 100, '2025/08/treurwilg-.jpg' => 130, '2024/10/kantoor-1-.jpg' => 160];
        foreach ($names as $relative => $shade) {
            @mkdir(dirname($photosDir . '/' . $relative), 0755, true);
            file_put_contents($photosDir . '/' . $relative, $make($shade));
        }
        $scriptDb = $work . '/script.sqlite';
        $sdb = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $scriptDb]]);
        (new Migrator($sdb, 'sqlite', base_path('database/migrations')))->migrate();
        $landscapes = $make(70);
        $existingKey = PhotoImporter::slug('landscapes') . '-' . substr(md5($landscapes), 0, 12);
        $sdb->prepare('INSERT INTO photos (file_key, sha256) VALUES (?, ?)')->execute([$existingKey, hash('sha256', $landscapes)]);
        $sdb->prepare('INSERT INTO photos (file_key, sha256) VALUES (?, ?)')->execute(['andere-naam-123456789abc', hash('sha256', $make(100))]);
        $sdb = null;
        $stagingEmpty = $work . '/staging-leeg';
        mkdir($stagingEmpty, 0755, true);
        $fingerprint = static fn(string $path): string => md5_file($path) . '|' . filesize($path) . '|' . filemtime($path);
        clearstatcache();
        $dbBefore = $fingerprint($scriptDb);
        $filesBefore = md5((string)json_encode(array_map('md5_file', glob($photosDir . '/*/*/*.jpg') ?: [])));
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(base_path('scripts/check-website-images.php'))
            . ' --photos=' . escapeshellarg($photosDir) . ' --staging=' . escapeshellarg($stagingEmpty) . ' --database=' . escapeshellarg($scriptDb) . ' 2>&1';
        $lines = [];
        $code = 0;
        exec($command, $lines, $code);
        $out = implode("\n", $lines);
        clearstatcache();
        check('Het script lijst alle 22 websitebeelden uit de catalogus en slaagt', $code === 0 && str_contains($out, 'Websitebeelden in de catalogus: 22'));
        check('Herkent een foto die al in de database staat (op bestandssleutel)', preg_match('/BESTAAT AL\s+2024\/09\/landscapes\.jpg/', $out) === 1);
        check('Herkent dezelfde inhoud onder een andere naam (op SHA-256) en meldt dat het geen dubbel wordt overgeslagen maar apart blijft', preg_match('/ZELFDE INHOUD, ANDERE NAAM\s+2025\/08\/olijfboom\.jpg.*andere-naam-123456789abc/', $out) === 1);
        check('Herkent nieuwe foto\'s en ontbrekende bestanden (18 niet in de fotomap)', preg_match('/NIEUW\s+2025\/08\/treurwilg-\.jpg/', $out) === 1 && preg_match('/ONTBREEKT in fotomap\s+2024\/08\/aan-de-muur-1-1536x864-1\.jpg/', $out) === 1 && preg_match('/ontbreekt in fotomap\s+18/', $out) === 1);
        check('De samenvatting klopt (1 bestaat al, 1 andere naam, 2 nieuw) en de categorie wordt als ontbrekend gemeld', preg_match('/bestaat al\s+1\b/', $out) === 1 && preg_match('/zelfde inhoud, andere naam\s+1\b/', $out) === 1 && preg_match('/nieuw\s+2\b/', $out) === 1 && str_contains($out, "nee (de import maakt hem verborgen aan)"));
        check('Het script wijzigt niets: databasebestand en foto\'s zijn ongewijzigd', $fingerprint($scriptDb) === $dbBefore && md5((string)json_encode(array_map('md5_file', glob($photosDir . '/*/*/*.jpg') ?: []))) === $filesBefore && str_contains($out, 'Alleen gelezen'));
        $fail = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(base_path('scripts/check-website-images.php')) . ' --database=relatief.sqlite 2>&1', $fail, $failCode);
        check('--database vraagt om een absoluut pad', $failCode === 1 && str_contains(implode("\n", $fail), 'absoluut pad'));
    }
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    $pdo = null;
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
