<?php
declare(strict_types=1);

/**
 * Automatische controles: router, vertalingen, portfolio (placeholders, database, import, bento-indeling),
 * alle pagina's in NL en EN, oude URL's, contactformulier, SEO en databaseschema.
 * Gebruik: php tests/smoke.php   (of: bash scripts/dev.sh test)
 * Draait volledig los van de echte database en de echte mailinstellingen: alles gebeurt in een tijdelijke map.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\ContactController;
use App\Controllers\PageController;
use App\Core\Bento;
use App\Core\Config;
use App\Core\Database;
use App\Core\Lang;
use App\Core\Mailer;
use App\Core\Migrator;
use App\Core\PhotoImporter;
use App\Core\Router;
use App\Core\Security;
use App\Core\Seo;
use App\Core\View;
use App\Models\PlaceholderContent;
use App\Models\Portfolio;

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

/** Elke cel van het 12-koloms raster is precies een keer gevuld, zonder lege rijen. */
function bentoOk(array $tiles): bool
{
    $cells = [];
    $maxRow = 0;
    foreach ($tiles as $t) {
        if ($t['c'] < 1 || $t['c'] + $t['w'] - 1 > 12 || $t['r'] < 1) {
            return false;
        }
        $maxRow = max($maxRow, $t['r'] + $t['h'] - 1);
        for ($r = $t['r']; $r < $t['r'] + $t['h']; $r++) {
            for ($c = $t['c']; $c < $t['c'] + $t['w']; $c++) {
                $cells[$r . ':' . $c] = ($cells[$r . ':' . $c] ?? 0) + 1;
            }
        }
    }
    if (count($cells) !== 12 * $maxRow) {
        return false;
    }
    foreach ($cells as $count) {
        if ($count !== 1) {
            return false;
        }
    }
    return true;
}

/** Twee kolommen op mobiel: geen halve rijen midden in het raster. */
function mobileOk(array $tiles): bool
{
    $fill = 0;
    foreach ($tiles as $t) {
        $span = ($t['feature'] || $t['mobileWide']) ? 2 : 1;
        if ($span === 2 && $fill === 1) {
            return false;
        }
        $fill += $span;
        if ($fill === 2) {
            $fill = 0;
        }
    }
    return $fill === 0;
}

function newDatabase(string $path): PDO
{
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $path]]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    return $pdo;
}

// Tijdelijke omgeving: eigen database, eigen maildirectory, vaste instellingen.
$work = sys_get_temp_dir() . '/hansvos-smoke-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'local',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'smoke-test-secret-0123456789'],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
    'mail' => ['transport' => 'log', 'to' => 'hans@example.invalid', 'from' => 'site@example.invalid', 'log_dir' => $work . '/mail'],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
]);
$main = Database::connection();
(new Migrator($main, 'sqlite', base_path('database/migrations')))->migrate();

try {
    // ------------------------------------------------------------ router
    echo "Router\n";
    $router = Router::fromConfig();
    $routes = require base_path('config/routes.php');

    $m = $router->match('/');
    check('/ is de Nederlandse homepage', $m['status'] === 200 && $m['route'] === 'home' && $m['lang'] === 'nl');
    $m = $router->match('/en/');
    check('/en/ is de Engelse homepage', $m['status'] === 200 && $m['route'] === 'home' && $m['lang'] === 'en');
    $m = $router->match('/over-hans/');
    check('/over-hans/ is About in het Nederlands', $m['status'] === 200 && $m['route'] === 'about' && $m['lang'] === 'nl');
    $m = $router->match('/en/about/');
    check('/en/about/ is About in het Engels', $m['status'] === 200 && $m['route'] === 'about' && $m['lang'] === 'en');
    $m = $router->match('/portfolio');
    check('/portfolio zonder slash gaat naar /portfolio/', $m['status'] === 301 && $m['location'] === '/portfolio/');
    $m = $router->match('/en');
    check('/en gaat naar /en/', $m['status'] === 301 && $m['location'] === '/en/');
    $m = $router->match('/Over-Hans/');
    check('Hoofdletters gaan naar de kleine-lettersvariant', $m['status'] === 301 && $m['location'] === '/over-hans/');
    $m = $router->match('/afdrukken/');
    check('Oude URL /afdrukken/ gaat naar /fotoprints/', $m['status'] === 301 && $m['location'] === '/fotoprints/');
    $m = $router->match('/bestaat-niet/');
    check('Onbekend pad geeft 404 (nl)', $m['status'] === 404 && $m['lang'] === 'nl');
    $m = $router->match('/en/nope/');
    check('Onbekend pad geeft 404 (en)', $m['status'] === 404 && $m['lang'] === 'en');
    check('url(about, en) is /en/about/', $router->url('about', 'en') === '/en/about/');
    check('url(home, nl) is /', $router->url('home', 'nl') === '/');
    check('alternates(contact) geeft beide talen', $router->alternates('contact') === ['nl' => '/contact/', 'en' => '/en/contact/']);
    check('Er zijn zeven vaste pagina\'s en geen aparte categorieroutes', count($routes) === 7);

    $allOk = true;
    foreach (['/portfolio/', '/workshops/', '/contact/', '/en/portfolio/', '/en/prints/', '/en/workshops/', '/en/contact/'] as $oldUrl) {
        if ($router->match($oldUrl)['status'] !== 200) {
            $allOk = false;
        }
    }
    check('Bestaande WordPress-URL\'s blijven ongewijzigd bereikbaar', $allOk);

    // ------------------------------------------------------------ vertalingen
    echo "\nVertalingen\n";
    $allOk = true;
    foreach (array_keys($routes) as $key) {
        foreach (['nl', 'en'] as $lang) {
            if (Lang::get('nav.' . $key, $lang) === 'nav.' . $key || Lang::get('meta.' . $key, $lang) === 'meta.' . $key) {
                $allOk = false;
            }
        }
    }
    check('Elke pagina heeft een menulabel en een beschrijving in NL en EN', $allOk);

    // ------------------------------------------------------------ bento
    echo "\nBento-indeling\n";
    $holeFree = true;
    $mobileFree = true;
    $shapes = ['landscape', 'portrait', 'square', ''];
    for ($n = 1; $n <= 60; $n++) {
        $orientations = [];
        for ($i = 0; $i < $n; $i++) {
            $orientations[] = $shapes[($i * 7 + $n) % 4];
        }
        $tiles = Bento::layout($orientations);
        if (count($tiles) !== $n || !bentoOk($tiles)) {
            $holeFree = false;
        }
        if (!mobileOk($tiles)) {
            $mobileFree = false;
        }
        $unknown = Bento::layout(array_fill(0, $n, ''));
        if (!bentoOk($unknown) || !mobileOk($unknown)) {
            $holeFree = false;
        }
    }
    check('Desktop: 1 tot 60 foto\'s vullen het raster zonder gaten of overlap', $holeFree);
    check('Mobiel: 1 tot 60 foto\'s geven geen halve rijen', $mobileFree);

    $tiles = Bento::layout(['portrait', 'portrait', 'landscape', 'landscape', 'landscape', 'landscape', 'landscape', 'landscape']);
    check('Staande foto\'s krijgen hoge tegels', $tiles[0]['w'] === 4 && $tiles[0]['h'] === 4 && $tiles[3]['w'] === 4 && $tiles[3]['h'] === 4);
    $sizes = array_unique(array_map(static fn(array $t): string => $t['w'] . 'x' . $t['h'], Bento::layout(array_fill(0, 16, ''))));
    check('Het raster heeft meerdere tegelformaten (geen standaardraster)', count($sizes) >= 5);
    check('Een lege categorie geeft een lege indeling', Bento::layout([]) === []);

    // ------------------------------------------------------------ portfolio: placeholders
    echo "\nPortfolio (placeholders)\n";
    $expectedCount = array_sum(array_map(static fn(array $c): int => $c['count'], PlaceholderContent::categories('nl')));
    $tabsNl = Portfolio::tabs('nl');
    $tabsEn = Portfolio::tabs('en');
    check('Vier tabs, in de volgorde van de categorieen', count($tabsNl) === 4 && $tabsNl[0]['slug'] === 'architectuur-industrie' && $tabsNl[3]['slug'] === 'vrij-werk');
    check('Engelse tabs hebben Engelse slugs en titels', $tabsEn[0]['slug'] === 'architecture-industry' && $tabsEn[0]['title'] === 'Architecture & Industry');
    check('Elke tab kent de slug in beide talen', $tabsNl[2]['slugs'] === ['nl' => 'luchtfotografie', 'en' => 'aerial-photography']);
    check('Per tab alleen de bijbehorende foto\'s', array_sum(array_map(static fn(array $t): int => count($t['photos']), $tabsNl)) === $expectedCount && count($tabsNl[1]['photos']) === 14);

    // ------------------------------------------------------------ portfolio: database
    echo "\nPortfolio (database)\n";
    $db2 = newDatabase($work . '/portfolio.sqlite');
    $db2->exec('INSERT INTO categories (sort_order) VALUES (1)');
    $db2->exec("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (1, 'nl', 'Testcategorie', 'testcategorie'), (1, 'en', 'Test category', 'test-category')");
    $variants = json_encode([['w' => 640, 'f' => 'a-640.webp'], ['w' => 1280, 'f' => 'a-1280.webp']]);
    for ($i = 1; $i <= 3; $i++) {
        $insert = $db2->prepare('INSERT INTO photos (file_key, width, height, variants, photo_year, is_featured) VALUES (?, 1280, 853, ?, 2020, ?)');
        $insert->execute(['foto-' . $i, $variants, $i === 2 ? 1 : 0]);
        $id = (int)$db2->lastInsertId();
        $db2->prepare("INSERT INTO photo_translations (photo_id, lang, title) VALUES (?, 'nl', ?)")->execute([$id, 'Foto ' . $i]);
        $db2->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, 1, ?)')->execute([$id, $i * 10]);
    }
    $dbTabs = Portfolio::tabs('en', $db2);
    check('Categorieen uit de database vervangen de placeholders', count($dbTabs) === 1 && $dbTabs[0]['slug'] === 'test-category' && $dbTabs[0]['title'] === 'Test category');
    check('Foto\'s komen in de opgegeven volgorde', count($dbTabs[0]['photos']) === 3 && $dbTabs[0]['photos'][0]['title'] === 'Foto 1' && $dbTabs[0]['photos'][2]['title'] === 'Foto 3');
    $image = $dbTabs[0]['photos'][0]['image'];
    check('Foto\'s hebben een srcset met formaten', is_array($image) && str_contains($image['srcset'], '640w') && str_contains($image['srcset'], '1280w') && str_starts_with($image['src'], '/media/photos/'));
    check('Afmetingen bepalen de liggende of staande indeling', $dbTabs[0]['photos'][0]['orientation'] === 'landscape');
    // Ronde 2: de homepage toont alleen de handmatig gekozen foto's (settings home.photo.N), op volgorde van de positie.
    check('Zonder keuze toont de homepage geen foto\'s (geen automatische selectie meer)', Portfolio::selection('nl', 4, $db2) === []);
    $db2->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('home.photo.1', '2'), ('home.photo.3', '1')");
    $selection = Portfolio::selection('nl', 4, $db2);
    check('Homepage-selectie volgt de gekozen posities (een lege positie wordt overgeslagen)', count($selection) === 2 && $selection[0]['title'] === 'Foto 2' && $selection[1]['title'] === 'Foto 1');

    // Staande foto: de beeldverhouding komt uit de afmetingen, zodat het masonry-raster niet bijsnijdt
    $portrait = $db2->prepare('INSERT INTO photos (file_key, width, height, variants, photo_year) VALUES (?, 800, 1200, ?, 2021)');
    $portrait->execute(['foto-staand', json_encode([['w' => 640, 'f' => 'p-640.webp']])]);
    $portraitId = (int)$db2->lastInsertId();
    $db2->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, 1, 40)')->execute([$portraitId]);
    $withPortrait = Portfolio::tabs('nl', $db2)[0]['photos'];
    check('Beeldverhouding komt uit de afmetingen van de foto', $withPortrait[0]['ratio'] === '1280 / 853' && $withPortrait[3]['ratio'] === '800 / 1200' && $withPortrait[3]['orientation'] === 'portrait');
    $tile = partial('photo', ['image' => $withPortrait[3]['image'], 'ratio' => $withPortrait[3]['ratio'], 'alt' => 'Staand', 'class' => '']);
    check('Een foto wordt weergegeven met haar eigen beeldverhouding en srcset', str_contains($tile, 'style="aspect-ratio: 800 / 1200"') && str_contains($tile, 'src="/media/photos/p-640.webp"'));
    check('Placeholders krijgen wisselende beeldverhoudingen', count(array_unique(array_map(static fn(array $p): string => (string)$p['ratio'], $tabsNl[0]['photos']))) >= 4);

    // ------------------------------------------------------------ oude categorie-URL's
    echo "\nOude URL's\n";
    check('/portfolio/architectuur-industrie/ gaat naar het tabblad', Portfolio::legacyRedirect('/portfolio/architectuur-industrie/') === '/portfolio/#architectuur-industrie');
    check('Zonder slash werkt ook', Portfolio::legacyRedirect('/portfolio/luchtfotografie') === '/portfolio/#luchtfotografie');
    check('Engelse categorie-URL gaat naar het Engelse portfolio', Portfolio::legacyRedirect('/en/portfolio/architecture-industry/') === '/en/portfolio/#architecture-industry');
    check('Nederlandse slug onder /en/ gaat naar de Engelse tab', Portfolio::legacyRedirect('/en/portfolio/architectuur-industrie/') === '/en/portfolio/#architecture-industry');
    check('Onbekende categorie geeft geen redirect', Portfolio::legacyRedirect('/portfolio/bestaat-niet/') === null);
    check('/portfolio/ zelf is geen oude URL', Portfolio::legacyRedirect('/portfolio/') === null && Portfolio::legacyRedirect('/over-hans/') === null);
    check('Oude URL\'s werken ook met categorieen uit de database', Portfolio::legacyRedirect('/en/portfolio/test-category/', $db2) === '/en/portfolio/#test-category');

    // ------------------------------------------------------------ foto-import
    echo "\nFoto-import\n";
    $requirements = PhotoImporter::missingRequirements();
    check('Importvereisten aanwezig (GD met WebP en JPEG, mbstring)' . ($requirements !== [] ? ': ' . implode(' ', $requirements) : ''), $requirements === []);
    check('Pad van de import komt overeen met de URL in het portfolio', rtrim(PhotoImporter::defaultMediaDir(), '/') . '/' === base_path('public') . Portfolio::MEDIA_URL);

    if ($requirements === []) {
        // Stap voor stap: maken, lezen, verkleinen, WebP schrijven, terug lezen, mediamap, tabellen.
        $probe = new PhotoImporter(newDatabase($work . '/check.sqlite'), $work . '/check-media', ['nl', 'en']);
        foreach ($probe->selfCheck() as $step) {
            check('Importomgeving: ' . $step['name'] . ($step['ok'] ? '' : ' - ' . $step['detail']), $step['ok']);
        }

        $make = static function (int $w, int $h): string {
            $im = imagecreatetruecolor($w, $h);
            imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 40, 40, 40));
            imagefilledrectangle($im, intdiv($w, 4), intdiv($h, 4), intdiv($w * 3, 4), intdiv($h * 3, 4), imagecolorallocate($im, 200, 200, 200));
            ob_start();
            imagejpeg($im, null, 85);
            return (string)ob_get_clean();
        };
        $landscape = $make(800, 500);
        check('Testafbeeldingen zijn echte JPEG-bestanden', $landscape !== '' && str_starts_with($landscape, "\xFF\xD8"));

        $source = $work . '/raw';
        foreach (['architectuur-industrie', 'luchtfotografie', 'vrij-werk', 'onbekend'] as $folder) {
            mkdir($source . '/' . $folder, 0755, true);
        }
        file_put_contents($source . '/architectuur-industrie/Zalmtoren.jpg', $landscape);
        file_put_contents($source . '/luchtfotografie/Zalmtoren.jpg', $landscape);
        file_put_contents($source . '/vrij-werk/IMG_1234.jpg', $make(400, 600));
        file_put_contents($source . '/onbekend/x.jpg', $landscape);

        // Proefrun: niets schrijven
        $dryDb = newDatabase($work . '/dry.sqlite');
        (new PhotoImporter($dryDb, $work . '/media-dry', ['nl', 'en']))->import($source, null, true);
        check('Proefrun schrijft niets (geen rijen, geen mediamap)', (int)$dryDb->query('SELECT COUNT(*) FROM photos')->fetchColumn() === 0 && (int)$dryDb->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 0 && !is_dir($work . '/media-dry'));

        // Echte import
        $db3 = newDatabase($work . '/import.sqlite');
        $importer = new PhotoImporter($db3, $work . '/media', ['nl', 'en']);
        $importLog = [];
        $log = static function (string $line) use (&$importLog): void {
            $importLog[] = $line;
        };
        $result = $importer->import($source, null, false, $log);
        check('Import: twee foto\'s verwerkt, dubbele foto herkend', $result['imported'] === 2 && $result['skipped'] === 1 && $result['failed'] === 0);
        check('Import: een foto in twee categorieen is een keer opgeslagen', (int)$db3->query('SELECT COUNT(*) FROM photos')->fetchColumn() === 2 && (int)$db3->query('SELECT COUNT(*) FROM photo_category')->fetchColumn() === 3);
        check('Import: WebP-formaten zonder vergroten (640 en 800 voor 800 breed, 400 voor 400 breed)', count(glob($work . '/media/*.webp') ?: []) === 3);
        check('Import: titel uit bestandsnaam, camerabestandsnaam krijgt geen titel', (int)$db3->query('SELECT COUNT(*) FROM photo_translations')->fetchColumn() === 2);
        if ($result['failed'] > 0 || $result['imported'] !== 2) {
            echo "    Importlog (alleen ter diagnose):\n";
            foreach ($importLog as $line) {
                echo "      {$line}\n";
            }
            foreach ($result['errors'] as $error) {
                echo "      FOUT: {$error}\n";
            }
        }

        $filesOk = true;
        foreach ($db3->query('SELECT width, variants FROM photos')->fetchAll() as $row) {
            $list = json_decode((string)$row['variants'], true) ?: [];
            $largest = 0;
            foreach ($list as $variant) {
                $path = $work . '/media/' . $variant['f'];
                $info = is_file($path) ? @getimagesize($path) : false;
                if ($info === false || $info[2] !== IMAGETYPE_WEBP || $info[0] !== $variant['w'] || filesize($path) === 0) {
                    $filesOk = false;
                }
                $largest = max($largest, (int)$variant['w']);
            }
            if ($list === [] || $largest !== (int)$row['width']) {
                $filesOk = false;
            }
        }
        check('Import: elk geregistreerd formaat bestaat als echt WebP-bestand met de juiste breedte', $filesOk);

        $again = $importer->import($source);
        check('Import: opnieuw draaien voegt niets dubbel toe', $again['imported'] === 0 && $again['linked'] === 0 && $again['skipped'] === 3);
        $imported = Portfolio::tabs('nl', $db3);
        $urlsOk = count($imported) === 4 && count($imported[0]['photos']) === 1;
        if ($urlsOk) {
            $srcset = (string)$imported[0]['photos'][0]['image']['srcset'];
            preg_match_all('#(/media/photos/[^ ,]+) \d+w#', $srcset, $found);
            $urlsOk = str_contains($srcset, '640w') && $found[1] !== [];
            foreach ($found[1] as $url) {
                $urlsOk = $urlsOk && is_file($work . '/media/' . basename($url));
            }
        }
        check('Geimporteerde foto\'s verschijnen in het portfolio, met URL\'s naar bestaande bestanden', $urlsOk);
        check('Import: de originelen blijven ongewijzigd', md5_file($source . '/architectuur-industrie/Zalmtoren.jpg') === md5($landscape));

        // Fouten: duidelijke melding, geen halve gegevens
        $badSource = $work . '/raw-bad';
        mkdir($badSource . '/vrij-werk', 0755, true);
        file_put_contents($badSource . '/vrij-werk/kapot.jpg', 'dit is geen afbeelding');
        file_put_contents($badSource . '/vrij-werk/goed.jpg', $make(300, 200));
        $badDb = newDatabase($work . '/bad.sqlite');
        $bad = (new PhotoImporter($badDb, $work . '/media-bad', ['nl', 'en']))->import($badSource);
        check('Beschadigd bestand: duidelijke melding, de rest wordt wel verwerkt', $bad['failed'] === 1 && $bad['imported'] === 1 && isset($bad['errors'][0]) && str_contains($bad['errors'][0], 'kapot.jpg') && str_contains($bad['errors'][0], 'afbeeldingsbestand'));
        check('Beschadigd bestand laat geen halve gegevens achter', (int)$badDb->query('SELECT COUNT(*) FROM photos')->fetchColumn() === 1 && (glob($work . '/media-bad/kapot*') ?: []) === []);

        try {
            $importer->import($work . '/bestaat-niet');
            $message = '';
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }
        check('Ontbrekende bronmap: duidelijke melding', str_contains($message, 'Bronmap'));

        $emptyDb = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/leeg.sqlite']]);
        try {
            (new PhotoImporter($emptyDb, $work . '/media-leeg', ['nl', 'en']))->import($source);
            $message = '';
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }
        check('Ontbrekende databasetabellen: melding met de oplossing', str_contains($message, 'bash scripts/dev.sh migrate'));
    } else {
        echo "  rest van de importtests overgeslagen: de vereisten ontbreken (zie hierboven)\n";
    }

    // ------------------------------------------------------------ pagina's
    echo "\nPagina's\n";
    $pages = new PageController($router);
    $allOk = true;
    $detail = '';
    foreach (['nl', 'en'] as $lang) {
        foreach (array_keys($routes) as $key) {
            $html = $pages->show($key, $lang);
            $ok = str_contains($html, '<h1')
                && str_contains($html, 'rel="canonical"')
                && str_contains($html, 'hreflang="x-default"')
                && str_contains($html, 'name="description"')
                && str_contains($html, 'property="og:title"')
                && str_contains($html, 'class="site-header"')
                && str_contains($html, 'class="site-footer"')
                && substr_count($html, '<main') === 1
                && str_contains($html, '<html lang="' . $lang . '"');
            if (!$ok) {
                $allOk = false;
                $detail .= " {$key}/{$lang}";
            }
        }
    }
    check('Alle zeven pagina\'s bouwen op in NL en EN met metadata' . ($detail !== '' ? " (mis:{$detail})" : ''), $allOk);
    $notFound = $pages->notFound('en');
    check('404-pagina met header en footer', str_contains($notFound, '<h1') && str_contains($notFound, 'class="site-footer"'));
    check('Canonical gebruikt de ingestelde site_url', str_contains($pages->show('about', 'nl'), 'rel="canonical" href="https://example.test/over-hans/"'));

    $nl = $pages->show('about', 'nl');
    $en = $pages->show('about', 'en');
    check('Taalwisselaar wijst naar de vertaalde pagina', str_contains($nl, 'href="/en/about/"') && str_contains($en, 'href="/over-hans/"'));
    check('Menu bevat submenu\'s voor Portfolio en Diensten', substr_count($nl, 'class="submenu"') === 2);

    $home = $pages->show('home', 'nl');
    $between = static function (string $html, string $startId, string $endId): string {
        $a = strpos($html, 'id="' . $startId . '"');
        $b = strpos($html, 'id="' . $endId . '"');
        return ($a === false || $b === false || $b < $a) ? '' : substr($html, $a, $b - $a);
    };
    $positions = array_map(static fn(string $needle) => strpos($home, $needle), ['class="hero"', 'id="over-hans"', 'id="diensten"', 'id="selectie"', 'id="contact"']);
    $sortedPositions = $positions;
    sort($sortedPositions);
    check('Homepage: volgorde hero, over Hans, diensten, portfolioselectie, contact', !in_array(false, $positions, true) && $positions === $sortedPositions);
    check('Homepage: donker, licht, donker, licht, donker', str_contains($home, '<section class="hero"') && str_contains($home, '<section class="section section--light" id="over-hans">') && str_contains($home, '<section class="section section--dark" id="diensten">') && str_contains($home, '<section class="section section--light" id="selectie">') && str_contains($home, '<section class="section section--dark contact" id="contact">'));
    check('Homepage: hero-titel, over Hans en formulier', str_contains($home, 'is about seeing.') && str_contains($home, 'Een leven in fotografie') && str_contains($home, 'name="ft"'));
    $homeServices = $between($home, 'diensten', 'selectie');
    $servicesPage = $pages->show('services', 'nl');
    $sameTexts = true;
    foreach (['architecture', 'corporate', 'construction', 'drone'] as $key) {
        $text = htmlspecialchars(Lang::get('services.items.' . $key . '.text', 'nl'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $sameTexts = $sameTexts && str_contains($homeServices, $text) && str_contains($servicesPage, $text);
    }
    check('Homepage: vier uitgelichte diensten, geen portfolio-categorieen', substr_count($homeServices, 'class="service-card"') === 4 && str_contains($homeServices, 'Architectuurfotografie') && str_contains($homeServices, 'Bedrijfsfotografie') && str_contains($homeServices, 'Bouwfotografie') && str_contains($homeServices, 'Dronefotografie') && !str_contains($homeServices, 'Vastgoedfotografie') && !str_contains($homeServices, 'Mensen aan het werk') && !str_contains($homeServices, 'Luchtfotografie') && substr_count($home, 'class="tile"') === 0);
    check('Homepage: teksten van de diensten komen overeen met de dienstenpagina', $sameTexts);
    check('Homepage: diensten verwijzen naar de dienstenpagina', str_contains($homeServices, 'href="/diensten/"') && str_contains($homeServices, 'href="/diensten/#architectuurfotografie"') && str_contains($pages->show('home', 'en'), 'href="/en/services/#architectural-photography"'));
    $homeSelection = $between($home, 'selectie', 'contact');
    preg_match_all('/--w: (\d+)/', $homeSelection, $widths);
    check('Homepage: zonder gekozen foto\'s geen tegels en geen placeholders, de link naar het portfolio blijft', substr_count($homeSelection, 'class="bento__item') === 0 && !str_contains($homeSelection, 'class="tile"') && !str_contains($homeSelection, 'Placeholder') && str_contains($homeSelection, 'href="/portfolio/"'));
    check('Homepage-tegels verwijzen naar de tabs van het portfolio', str_contains($home, 'href="/portfolio/#luchtfotografie"') && str_contains($pages->show('home', 'en'), 'href="/en/portfolio/#aerial-photography"'));
    check('Homepage-formulier verstuurt naar de contactpagina', str_contains($home, 'action="/contact/"'));

    $portfolio = $pages->show('portfolio', 'nl');
    check('Portfolio: vier tabs en vier panelen', substr_count($portfolio, 'role="tab"') === 4 && substr_count($portfolio, 'role="tabpanel"') === 4);
    check('Portfolio: een masonry-raster per categorie, geen bento', substr_count($portfolio, 'class="masonry"') === 4 && !str_contains($portfolio, 'bento'));
    check('Portfolio: alle foto\'s, zonder paginering', substr_count($portfolio, 'class="masonry__item"') === $expectedCount && !str_contains($portfolio, 'class="pagination"'));
    preg_match_all('/aspect-ratio: (\d+ \/ \d+)/', $portfolio, $ratios);
    check('Portfolio: elke foto heeft een eigen beeldverhouding (geen vaste hoogte)', count($ratios[1]) >= $expectedCount && count(array_unique($ratios[1])) >= 4);
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    check('Masonry met kolommen: een, twee of drie kolommen per schermbreedte', str_contains($css, '.masonry { column-count: 1') && str_contains($css, '.masonry { column-count: 2') && str_contains($css, '.masonry { column-count: 3') && str_contains($css, 'break-inside: avoid'));
    check('Portfolio: tabs verwijzen naar #slug op dezelfde pagina', str_contains($portfolio, 'href="#architectuur-industrie"') && str_contains($pages->show('portfolio', 'en'), 'href="#architecture-industry"'));
    check('Portfolio: slugs van beide talen voor de taalwisselaar', str_contains($portfolio, 'data-slugs=') && str_contains($portfolio, 'aerial-photography'));
    check('Portfolio: geen vaste raster-posities meer', !str_contains($portfolio, '--w: '));

    $services = $pages->show('services', 'nl');
    check('Diensten: zes diensten met ankers', substr_count($services, 'class="service"') === 6 && str_contains($services, 'id="dronefotografie"') && str_contains($pages->show('services', 'en'), 'id="drone-photography"'));
    $ctaStart = strpos($services, 'class="container cta"');
    $ctaHtml = $ctaStart === false ? '' : substr($services, $ctaStart);
    check('Diensten: geen knop per dienst naar het portfolio', !str_contains($services, 'Bekijk werk in het portfolio') && !str_contains($pages->show('services', 'en'), 'See work in the portfolio') && !str_contains($services, 'service__link'));
    check('Diensten: contact en prints, en een algemene portfoliolink onderaan', str_contains($services, 'href="/contact/?onderwerp=assignment"') && str_contains($services, 'href="/fotoprints/"') && str_contains($ctaHtml, 'href="/portfolio/"'));

    check('Over Hans: bevestigde feiten', str_contains($nl, 'Nijmegen') && str_contains($nl, '1977') && str_contains($nl, 'Fotovakschool'));
    check('Over Hans: kopje Stijl in plaats van Visie (NL en EN)', str_contains($nl, '>Stijl<') && !str_contains($nl, '>Visie<') && str_contains($en, '>Style<') && !str_contains($en, '>Vision<'));
    check('Over Hans: het blok Inspiratie is verdwenen', !str_contains($nl, 'Inspiratie') && !str_contains($en, 'Inspiration') && !str_contains($nl, 'Anton Corbijn'));
    check('Over Hans: boeken, publicaties, prijzen en exposities blijven', str_contains($nl, '>Boeken<') && str_contains($nl, '>Publicaties<') && str_contains($nl, '>Prijzen<') && str_contains($nl, '>Exposities<') && str_contains($nl, 'Overzicht volgt.') && str_contains($en, '>Awards<') && str_contains($en, 'Overview to follow.'));
    Lang::setCurrent('nl');
    $filled = View::render('pages/about', [
        'portfolioUrl' => '/portfolio/',
        'contactUrl' => '/contact/',
        'publications' => ['books' => [['year' => '2020', 'title' => 'Testboek', 'detail' => 'Uitgever X']], 'publications' => [], 'awards' => [], 'exhibitions' => []],
    ], null);
    check('Over Hans: ingevulde lijsten verschijnen typografisch, zonder kaarten', str_contains($filled, 'Testboek') && str_contains($filled, 'record-list__year') && str_contains($filled, '2020') && !str_contains($filled, 'class="card'));
    check('Over Hans: gestructureerde gegevens', str_contains($nl, 'application/ld+json') && str_contains($nl, '"@type":"Person"'));

    $prints = $pages->show('prints', 'nl');
    check('Fotoprints: papier, verpakking en verzending', str_contains($prints, 'Hahnemühle') && str_contains($prints, 'kartonnen verpakking') && str_contains($prints, 'meerprijs'));
    check('Fotoprints: geen videosectie meer (NL en EN)', !str_contains($prints, 'Lijnen lijnen lijnen') && !str_contains($prints, 'video-grid') && !str_contains($pages->show('prints', 'en'), 'video-grid'));
    check('Fotoprints: aanvragen via contact', str_contains($prints, 'href="/contact/?onderwerp=print"') && str_contains($pages->show('prints', 'en'), 'href="/en/contact/?subject=print"'));
    check('Homepage: geen losse "Meer informatie"-links onder de diensten', !str_contains($home, 'service-card__more') && !str_contains($pages->show('home', 'en'), 'service-card__more') && str_contains($home, 'Bekijk alle diensten'));
    check('Fotoprints: geen verzonnen prijzen of formaten', !preg_match('/€|\bEUR\b|\$\s?\d|\d+\s?x\s?\d+\s?cm/', $prints));

    $workshops = $pages->show('workshops', 'nl');
    check('Workshops: inhoud en praktische gegevens', str_contains($workshops, 'donkere kamer') && str_contains($workshops, 'Prijzen op aanvraag') && str_contains($workshops, 'één of twee personen') && str_contains($workshops, 'href="/contact/?onderwerp=workshop"'));

    $contact = $pages->show('contact', 'nl');
    check('Contact: formulier met token, onderwerp en verborgen veld', str_contains($contact, 'action="/contact/#bericht"') && str_contains($contact, 'name="ft"') && str_contains($contact, 'name="subject"') && str_contains($contact, 'name="website"'));
    check('Contact: geen contactgegevens zonder bevestiging', !str_contains($contact, 'mailto:') && !str_contains($contact, 'tel:'));
    $r = $pages->handle('contact', 'nl', ['onderwerp' => 'print']);
    check('Contact: onderwerp uit de link is voorgeselecteerd', $r['status'] === 200 && str_contains($r['body'], '<option value="print" selected>'));
    $r = $pages->handle('contact', 'en', ['sent' => '1']);
    check('Contact: bevestiging na verzenden', str_contains($r['body'], 'notice--success') && !str_contains($r['body'], 'name="ft"'));

    // ------------------------------------------------------------ contactformulier
    echo "\nContactformulier\n";
    $token = static function (int $age): string {
        $time = (string)(time() - $age);
        return $time . '.' . hash_hmac('sha256', 'form|' . $time, Security::secret());
    };
    $flip = static fn(string $t): string => substr($t, 0, -1) . (substr($t, -1) === 'f' ? '0' : 'f');

    check('Een vers token is nog niet geldig (te snel)', !Security::validToken(Security::formToken()));
    check('Een token van 10 seconden oud is geldig', Security::validToken($token(10)));
    check('Een verlopen token is ongeldig', !Security::validToken($token(20000)));
    check('Een aangepast token is ongeldig', !Security::validToken($flip($token(10))));

    $contactController = new ContactController($router, $pages);
    $mailDir = $work . '/mail';
    $mails = static fn(): int => count(glob($mailDir . '/*.eml') ?: []);
    $valid = static fn(array $extra = []): array => $extra + [
        'name' => 'Test Persoon', 'email' => 'persoon@example.com', 'subject' => 'print',
        'message' => 'Dit is een testbericht voor het formulier.', 'ft' => $token(10), 'website' => '',
    ];

    $r = $contactController->submit('nl', $valid());
    check('Geldig bericht: doorsturen naar de bevestiging', $r['status'] === 303 && $r['location'] === '/contact/?verzonden=1' && $mails() === 1);
    $files = glob($mailDir . '/*.eml') ?: [];
    $eml = (string)file_get_contents($files[0] ?? '');
    $parts = explode("\r\n\r\n", $eml, 2);
    $decoded = base64_decode(str_replace(["\r", "\n"], '', $parts[1] ?? ''));
    check('Bericht: ontvanger, afzender en reply-to kloppen', str_contains($parts[0], 'To: hans@example.invalid') && str_contains($parts[0], 'From: "Website Hans Vos Fotografie" <site@example.invalid>') && str_contains($parts[0], 'Reply-To: "Test Persoon" <persoon@example.com>'));
    check('Bericht: inhoud bevat naam, onderwerp en tekst', str_contains((string)$decoded, 'Test Persoon') && str_contains((string)$decoded, 'Fotoprint') && str_contains((string)$decoded, 'testbericht'));

    $r = $contactController->submit('en', $valid(['ft' => $token(10)]));
    check('Engels formulier gaat naar de Engelse bevestiging', $r['status'] === 303 && $r['location'] === '/en/contact/?sent=1' && $mails() === 2);

    $r = $contactController->submit('nl', $valid(['email' => 'geen-adres']));
    check('Ongeldig e-mailadres: foutmelding en ingevulde waarden blijven', $r['status'] === 422 && str_contains((string)$r['body'], 'Vul een geldig e-mailadres in.') && str_contains((string)$r['body'], 'value="Test Persoon"'));
    $r = $contactController->submit('nl', $valid(['message' => 'kort']));
    check('Te kort bericht wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'minimaal 10 tekens'));
    $r = $contactController->submit('nl', $valid(['ft' => $flip($token(10))]));
    check('Ongeldig token wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'verlopen'));
    $before = $mails();
    $r = $contactController->submit('nl', $valid(['website' => 'http://spam.example']));
    check('Verborgen veld ingevuld: geen mail verstuurd', $r['status'] === 303 && $mails() === $before);
    check('Geweigerde berichten verstuurden geen mail', $mails() === 2);

    for ($i = 0; $i < 3; $i++) {
        $contactController->submit('nl', $valid(['ft' => $token(10 + $i)]));
    }
    check('Vijf berichten per uur zijn toegestaan', $mails() === 5);
    $r = $contactController->submit('nl', $valid());
    check('Het zesde bericht binnen een uur wordt geweigerd', $r['status'] === 422 && str_contains((string)$r['body'], 'meerdere berichten') && $mails() === 5);

    $composed = Mailer::compose([
        'to' => 'a@example.com', 'from' => 'b@example.com',
        'from_name' => "Evil\r\nBcc: x@example.com", 'subject' => "Hallo\r\nBcc: y@example.com", 'body' => 'x',
    ]);
    $headerBlock = implode("\r\n", $composed['headers']);
    check('Regeleinden in naam en onderwerp kunnen geen headers toevoegen', !str_contains($headerBlock, "\r\nBcc:") && !str_starts_with($headerBlock, 'Bcc:'));
    $composed = Mailer::compose(['to' => 'a@example.com', 'from' => 'b@example.com', 'subject' => 'Bericht van Zoë', 'body' => 'x']);
    check('Speciale tekens in het onderwerp worden gecodeerd', str_contains($composed['subject'], '=?UTF-8?B?'));

    // ------------------------------------------------------------ SEO
    echo "\nSEO\n";
    check('robots.txt blokkeert alles zolang noindex aan staat', str_contains(Seo::robots(), 'Disallow: /') && !str_contains(Seo::robots(), 'Sitemap:'));
    Config::merge(['noindex' => false]);
    check('robots.txt verwijst naar de sitemap bij livegang', str_contains(Seo::robots(), 'Sitemap: https://example.test/sitemap.xml') && !str_contains(Seo::robots(), 'Disallow'));
    check('Zonder noindex geen robots-meta op de pagina', !str_contains($pages->show('home', 'nl'), 'name="robots"'));
    Config::merge(['noindex' => true]);
    check('Met noindex wel een robots-meta op de pagina', str_contains($pages->show('home', 'nl'), 'name="robots" content="noindex, nofollow"'));

    $xml = Seo::sitemap($router, base_path('config/routes.php'));
    check('Sitemap: alle pagina\'s in beide talen', substr_count($xml, '<loc>') === 14);
    check('Sitemap: hreflang-verwijzingen', str_contains($xml, 'hreflang="en" href="https://example.test/en/about/"') && str_contains($xml, 'hreflang="x-default" href="https://example.test/over-hans/"'));
    check('Sitemap is geldige XML', !function_exists('simplexml_load_string') || simplexml_load_string($xml) !== false);
    check('Open Graph: titel, url en taal', str_contains($pages->show('contact', 'en'), 'property="og:url" content="https://example.test/en/contact/"') && str_contains($pages->show('contact', 'en'), 'property="og:locale" content="en_GB"'));

    // ------------------------------------------------------------ database
    echo "\nDatabase\n";
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/schema.sqlite']]);
    $migrator = new Migrator($pdo, 'sqlite', base_path('database/migrations'));
    check('Migraties 001 tot en met 007 worden uitgevoerd', $migrator->migrate() === ['001_initial', '002_cms_foundation', '003_page_content', '004_services_management', '005_media_library', '006_records', '007_portfolio_archive']);
    check('Tweede keer uitvoeren doet niets', $migrator->migrate() === []);

    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    $expected = [
        'users', 'photos', 'photo_translations', 'categories', 'category_translations', 'projects', 'project_translations',
        'photo_category', 'photo_project', 'pages', 'page_translations', 'settings', 'redirects', 'login_attempts', 'schema_migrations',
    ];
    check('Alle tabellen bestaan', array_diff($expected, $tables) === []);
    check('Foreign keys staan aan', (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1);

    $pdo->exec("INSERT INTO photos (file_key) VALUES ('test-foto')");
    $photoId = (int)$pdo->lastInsertId();
    foreach ([1, 2] as $n) {
        $pdo->exec("INSERT INTO categories (sort_order) VALUES ({$n})");
        $pdo->exec("INSERT INTO projects (sort_order) VALUES ({$n})");
    }
    $pdo->exec("INSERT INTO photo_category (photo_id, category_id) VALUES ({$photoId}, 1), ({$photoId}, 2)");
    $pdo->exec("INSERT INTO photo_project (photo_id, project_id) VALUES ({$photoId}, 1), ({$photoId}, 2)");
    check('Een foto kan in meerdere categorieen en projecten zitten', (int)$pdo->query("SELECT COUNT(*) FROM photo_category WHERE photo_id = {$photoId}")->fetchColumn() === 2 && (int)$pdo->query("SELECT COUNT(*) FROM photo_project WHERE photo_id = {$photoId}")->fetchColumn() === 2);

    try {
        $pdo->exec('INSERT INTO photo_category (photo_id, category_id) VALUES (9999, 1)');
        $blocked = false;
    } catch (PDOException) {
        $blocked = true;
    }
    check('Verwijzing naar onbestaande foto wordt geweigerd', $blocked);

    $pdo->exec("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (1, 'nl', 'A', 'zelfde')");
    try {
        $pdo->exec("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (2, 'nl', 'B', 'zelfde')");
        $duplicateBlocked = false;
    } catch (PDOException) {
        $duplicateBlocked = true;
    }
    check('Slug is uniek per taal', $duplicateBlocked);

    $pdo->exec("DELETE FROM photos WHERE id = {$photoId}");
    $left = (int)$pdo->query('SELECT COUNT(*) FROM photo_category')->fetchColumn() + (int)$pdo->query('SELECT COUNT(*) FROM photo_project')->fetchColumn();
    check('Foto verwijderen verwijdert ook de koppelingen', $left === 0);
    $pdo = null;
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    $main = null;
    $db2 = null;
    $db3 = null;
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
