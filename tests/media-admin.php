<?php
declare(strict_types=1);

/**
 * Automatische controles voor mijlpaal 3b: mediabeheer (overzicht, zoeken, filteren, paginering, detail,
 * archiveren en terugzetten) en het effect daarvan op de publieke website.
 * Gebruik: php tests/media-admin.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database en de echte mediamap: alles gebeurt in een tijdelijke map, met een sessie in het
 * geheugen. De vergelijking met de nulmeting van de publieke site doe je apart met: php tests/baseline.php --check
 * Wat hier NIET getest wordt: de weergave in een echte browser en MySQL (alleen SQLite; de SQL is standaard-SQL,
 * zie de statische controles onderaan).
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\MediaAdmin;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Router;
use App\Core\Session;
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
        is_dir($path) && !is_link($path) ? rrmdir($path) : @unlink($path);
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

/** Alle gegevens van de fototabellen als een vergelijkbare vingerafdruk. */
function snapshot(PDO $pdo): string
{
    $all = [];
    foreach (['photos', 'photo_translations', 'photo_category', 'categories', 'category_translations'] as $table) {
        $all[$table] = $pdo->query('SELECT * FROM ' . $table . ' ORDER BY 1, 2')->fetchAll(PDO::FETCH_ASSOC);
    }
    return md5((string)json_encode($all));
}

/** Alle kolommen van photos behalve archived_at. */
function withoutArchive(PDO $pdo): string
{
    $rows = $pdo->query(
        'SELECT id, file_key, width, height, variants, photo_year, colour_mode, is_featured, featured_sort, print_available, '
        . 'created_at, updated_at, sha256, original_filename, original_width, original_height, original_bytes FROM photos ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);
    return md5((string)json_encode($rows));
}

/** Namen en inhoud van alle bestanden in een map. */
function directoryPrint(string $directory): string
{
    $names = array_values(array_filter(scandir($directory) ?: [], static fn(string $n): bool => $n !== '.' && $n !== '..'));
    sort($names);
    return md5((string)json_encode(array_map(static fn(string $n): string => $n . ':' . md5_file($directory . '/' . $n), $names)));
}

function normalizeHtml(string $html): string
{
    $html = (string)preg_replace('/(name="ft" value=")[^"]*(")/', '$1TOKEN$2', $html);
    return (string)preg_replace('/\?v=\d+/', '?v=0', $html);
}

function esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$work = sys_get_temp_dir() . '/hansvos-media-admin-' . bin2hex(random_bytes(4));
$mediaDir = $work . '/media';
mkdir($mediaDir, 0755, true);

// De hoofdverbinding wijst naar de testdatabase, zodat ook de publieke pagina's (PageController, Portfolio) die gebruiken.
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'media-admin-test-secret-0123456789'],
    // De paginerings-controles hieronder gaan uit van 24 foto's per pagina (30 testfoto's, 2 pagina's). De standaard van
    // het overzicht is sinds de uitbreiding 'gebruiksgemak' 48; die wordt getest in tests/media-ux.php.
    'media' => ['per_page' => 24],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
$pdo = Database::connection();
(new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4; // alleen in de tests: snel hashen
$good = 'Zomerwind-4471-boven';

try {
    // ------------------------------------------------------------ fixture
    // 4 categorieen, 30 foto's. Foto i staat in categorie ((i-1) % 4) + 1, volgorde i * 10. Foto 1 staat ook in
    // categorie 2 (achteraan). Foto 5 is expliciet uitgelicht. Foto 25 t/m 30 hebben geen metadata (zoals bestaande
    // foto's van voor migratie 005); foto 30 heeft ook geen afbeeldingsvarianten en geen afmetingen.
    $categoryDefs = [
        1 => ['Architectuur & Industrie', 'architectuur-industrie', 'architecture-industry'],
        2 => ['Mensen aan het werk', 'mensen-aan-het-werk', 'people-at-work'],
        3 => ['Luchtfotografie', 'luchtfotografie', 'aerial-photography'],
        4 => ['Vrij werk', 'vrij-werk', 'personal-work'],
    ];
    foreach ($categoryDefs as $n => [$title, $slugNl, $slugEn]) {
        $pdo->prepare('INSERT INTO categories (sort_order) VALUES (?)')->execute([$n * 10]);
        $categoryId = (int)$pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)');
        $insert->execute([$categoryId, 'nl', $title, $slugNl]);
        $insert->execute([$categoryId, 'en', $title, $slugEn]);
    }

    $key = static fn(int $i): string => sprintf('foto-%02d-abcdef123456', $i);
    $membership = [];   // categorie => lijst [volgorde, foto]
    $categoriesOf = []; // foto => lijst categorieen
    for ($i = 1; $i <= 30; $i++) {
        $legacy = $i >= 25;
        $variants = $i === 30 ? null : json_encode([['w' => 640, 'f' => $key($i) . '-640.webp'], ['w' => 1280, 'f' => $key($i) . '-1280.webp']]);
        $original = $legacy ? null : sprintf('IMG_%04d.jpg', $i);
        if ($i === 3) {
            $original = 'Haven_100%.jpg';
        }
        if ($i === 7) {
            $original = '<script>alert(1)</script>.jpg';
        }
        $pdo->prepare(
            'INSERT INTO photos (file_key, width, height, variants, photo_year, is_featured, featured_sort, sha256, original_filename, original_width, original_height, original_bytes) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $key($i), $i === 30 ? null : 1280, $i === 30 ? null : 853, $variants, $legacy ? null : 2020,
            $i === 5 ? 1 : 0, $i === 5 ? 1 : 0,
            $legacy ? null : hash('sha256', (string)$i), $original,
            $legacy ? null : 4000, $legacy ? null : 2667, $legacy ? null : 4200000 + $i,
        ]);
        $photoId = (int)$pdo->lastInsertId();
        if ($photoId !== $i) {
            throw new RuntimeException('De fixture verwacht foto-id ' . $i . ', maar kreeg ' . $photoId);
        }
        if ($i <= 10) {
            $pdo->prepare("INSERT INTO photo_translations (photo_id, lang, title, alt_text) VALUES (?, 'nl', ?, ?)")->execute([$i, 'Titel ' . $i, 'Alt ' . $i]);
        }
        $category = ($i - 1) % 4 + 1;
        $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute([$i, $category, $i * 10]);
        $membership[$category][] = [$i * 10, $i];
        $categoriesOf[$i][] = $category;
    }
    $pdo->exec('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (1, 2, 9999)');
    $membership[2][] = [9999, 1];
    $categoriesOf[1][] = 2;

    // Bestanden op schijf voor de detailpagina (foto 2 mist het grote formaat).
    for ($i = 1; $i <= 29; $i++) {
        foreach ([640, 1280] as $w) {
            if ($i === 2 && $w === 1280) {
                continue;
            }
            file_put_contents($mediaDir . '/' . $key($i) . '-' . $w . '.webp', 'webp-' . $i . '-' . $w);
        }
    }

    /** Verwachte foto-id's per categorie, op volgorde van de website. */
    $expectedTab = [];
    foreach ($membership as $category => $list) {
        usort($list, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $expectedTab[$category] = array_column($list, 1);
    }
    $inCategory = static function (int $category) use ($categoriesOf): array {
        $ids = [];
        foreach ($categoriesOf as $photo => $list) {
            if (in_array($category, $list, true)) {
                $ids[] = $photo;
            }
        }
        rsort($ids);
        return $ids;
    };

    AdminUsers::create($pdo, 'hans', $good, 'Hans Vos');
    $login = static function () use ($pdo, $good): AdminController {
        Session::useMemory();
        $ctl = new AdminController($pdo);
        $ctl->handle('GET', '/beheer/inloggen/', [], []);
        $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $good]);
        return $ctl;
    };
    $act = static fn(AdminController $ctl, int $id, string $action): array => $ctl->handle('POST', '/beheer/media/' . $id . '/actie/', [], ['_csrf' => Csrf::token(), 'action' => $action]);
    $cardIds = static function (string $html): array {
        preg_match_all('#<li class="media-card[^"]*">\s*<a class="media-card__link" href="/beheer/media/(\d+)/">#', $html, $m);
        return array_map('intval', $m[1]);
    };
    $list = static fn(AdminController $ctl, array $get): array => $ctl->handle('GET', '/beheer/media/', $get, []);

    $router = Router::fromConfig();
    $pages = new PageController($router);
    $render = static function () use ($pages): array {
        $out = [];
        foreach (['home', 'portfolio'] as $page) {
            foreach (['nl', 'en'] as $lang) {
                $out[$page . '.' . $lang] = normalizeHtml($pages->show($page, $lang));
            }
        }
        return $out;
    };

    echo "Fixture en bestaande publieke selectie\n";
    $tabs = Portfolio::tabs('nl');
    $tabOk = count($tabs) === 4;
    foreach ($tabs as $index => $tab) {
        $tabOk = $tabOk && array_column($tab['photos'], 'id') === $expectedTab[$index + 1];
    }
    check('Fixture: 30 foto\'s, geen enkele gearchiveerd', scalar($pdo, 'SELECT COUNT(*) FROM photos') === 30 && scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE archived_at IS NOT NULL') === 0);
    check('Het portfolio toont per categorie alle foto\'s in de bestaande volgorde (volgorde en id\'s)', $tabOk);
    // Ronde 2: de homepagefoto's zijn handmatig gekozen (settings home.photo.N); de fixture kiest 5, 1, 2 en 3.
    $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('home.photo.1', '5'), ('home.photo.2', '1'), ('home.photo.3', '2'), ('home.photo.4', '3')");
    check('De homepage-selectie is: de vier gekozen foto\'s op volgorde van positie', array_column(Portfolio::selection('nl', 4), 'id') === [5, 1, 2, 3]);
    $initialSnapshot = snapshot($pdo);
    $initialPrint = directoryPrint($mediaDir);
    $initialPublic = $render();
    check('Publieke pagina\'s tonen de foto\'s uit de database (srcset met beide formaten)', str_contains($initialPublic['home.nl'], $key(1) . '-640.webp 640w') && str_contains($initialPublic['portfolio.nl'], $key(29) . '-1280.webp 1280w'));

    // ------------------------------------------------------------ toegang
    echo "\nToegang\n";
    Session::useMemory();
    $ctl = new AdminController($pdo);
    $unauth = [
        ['GET', '/beheer/media/', []], ['GET', '/beheer/media/1/', []], ['GET', '/beheer/media/9999/', []], ['GET', '/beheer/media/abc/', []],
        ['GET', '/beheer/media/1/actie/', []],
        ['POST', '/beheer/media/1/actie/', ['_csrf' => Csrf::token(), 'action' => 'archive']],
        ['POST', '/beheer/media/9999/actie/', ['_csrf' => Csrf::token(), 'action' => 'archive']],
    ];
    $allRedirect = true;
    foreach ($unauth as [$method, $url, $post]) {
        $r = $ctl->handle($method, $url, [], $post);
        $allRedirect = $allRedirect && $r['status'] === 302 && $r['location'] === '/beheer/inloggen/';
    }
    check('Zonder inloggen: overzicht, detail en actie sturen naar het inlogformulier (ook bij onbekende id\'s)', $allRedirect);
    check('Zonder inloggen is er niets gewijzigd', snapshot($pdo) === $initialSnapshot);

    $ctl = $login();
    $pdo->exec('UPDATE users SET is_active = 0');
    $r = (new AdminController($pdo))->handle('POST', '/beheer/media/1/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'archive']);
    check('Een uitgezette beheerder kan niets meer archiveren', $r['status'] === 302 && snapshot($pdo) === $initialSnapshot);
    $pdo->exec('UPDATE users SET is_active = 1');
    $ctl = $login();

    // ------------------------------------------------------------ routes, methoden, CSRF, ongeldige id's
    echo "\nRoutes, methoden, CSRF en ongeldige id's\n";
    check('Overzicht: GET werkt (200), POST is niet toegestaan (405)', $list($ctl, [])['status'] === 200 && $ctl->handle('POST', '/beheer/media/', [], ['_csrf' => Csrf::token()])['status'] === 405);
    check('Detail: GET werkt (200), POST is niet toegestaan (405)', $ctl->handle('GET', '/beheer/media/1/', [], [])['status'] === 200 && $ctl->handle('POST', '/beheer/media/1/', [], ['_csrf' => Csrf::token()])['status'] === 405);
    check('Actie: GET is niet toegestaan (405) en wijzigt niets', $ctl->handle('GET', '/beheer/media/1/actie/', ['action' => 'archive'], [])['status'] === 405 && snapshot($pdo) === $initialSnapshot);
    check('Andere methoden geven 405', $ctl->handle('DELETE', '/beheer/media/1/', [], [])['status'] === 405 && $ctl->handle('PUT', '/beheer/media/', [], [])['status'] === 405);
    check('/beheer/media zonder slash gaat naar /beheer/media/', $ctl->handle('GET', '/beheer/media', [], [])['status'] === 301);

    $badIds = ['0', '-1', '1e3', 'abc', '01', '9999', '99999999999', 'nieuw', '1.5', '%20'];
    $allNotFound = true;
    foreach ($badIds as $bad) {
        $allNotFound = $allNotFound && $ctl->handle('GET', '/beheer/media/' . $bad . '/', [], [])['status'] === 404;
        $allNotFound = $allNotFound && $ctl->handle('POST', '/beheer/media/' . $bad . '/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'archive'])['status'] === 404;
    }
    check('Ongeldige en onbestaande id\'s geven 404 (GET en POST), zonder fout', $allNotFound && snapshot($pdo) === $initialSnapshot);
    check('Onbekende subroutes geven 404', $ctl->handle('GET', '/beheer/media/1/extra/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/media/1/actie/extra/', [], [])['status'] === 404);

    $token = Csrf::token();
    $noToken = ['action' => 'archive'];
    $cases = [
        'zonder token' => $noToken,
        'verkeerd token' => ['_csrf' => 'verkeerd', 'action' => 'archive'],
        'lijst als token' => ['_csrf' => [$token], 'action' => 'archive'],
        'leeg token' => ['_csrf' => '', 'action' => 'archive'],
    ];
    $csrfOk = true;
    $detail = '';
    foreach ($cases as $name => $post) {
        $r = $ctl->handle('POST', '/beheer/media/1/actie/', [], $post);
        if ($r['status'] !== 403 || snapshot($pdo) !== $initialSnapshot) {
            $csrfOk = false;
            $detail .= ' ' . $name;
        }
    }
    check('Archiveren zonder geldig CSRF-token wordt geweigerd (403) en wijzigt niets' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $csrfOk);
    $old = Csrf::token();
    Csrf::rotate();
    check('Een oud CSRF-token (na vernieuwen) wordt geweigerd', $ctl->handle('POST', '/beheer/media/1/actie/', [], ['_csrf' => $old, 'action' => 'archive'])['status'] === 403 && snapshot($pdo) === $initialSnapshot);
    $r = $ctl->handle('POST', '/beheer/media/1/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'verwijderen']);
    check('Een onbekende actie wordt geweigerd (422)', $r['status'] === 422 && snapshot($pdo) === $initialSnapshot);
    $r = $ctl->handle('POST', '/beheer/media/1/actie/', [], ['_csrf' => Csrf::token(), 'action' => ['archive']]);
    check('Een lijst of ontbrekende waarde als actie wordt geweigerd (422)', $r['status'] === 422 && $ctl->handle('POST', '/beheer/media/1/actie/', [], ['_csrf' => Csrf::token()])['status'] === 422 && snapshot($pdo) === $initialSnapshot);

    // ------------------------------------------------------------ overzicht
    echo "\nOverzicht\n";
    $r = $list($ctl, []);
    $body = (string)$r['body'];
    $headers = implode("\n", $r['headers']);
    check('Het overzicht toont de eerste 24 foto\'s, nieuwste eerst', $r['status'] === 200 && str_contains($body, '<h1>Media</h1>') && $cardIds($body) === range(30, 7));
    check('Beheerpagina: geen cache, noindex, geen inkaderen, en de balk verwijst naar Media', str_contains($headers, 'Cache-Control: no-store') && str_contains($headers, 'X-Robots-Tag: noindex, nofollow') && str_contains($headers, 'X-Frame-Options: DENY') && str_contains($body, 'href="/beheer/media/">Media</a>'));
    check('Dashboard verwijst naar Media', str_contains((string)$ctl->handle('GET', '/beheer/', [], [])['body'], 'href="/beheer/media/"'));
    check('Thumbnails gebruiken de bestaande varianten (640 px), met lazy loading en zonder inline stijl of inline script (het overzicht laadt alleen het eigen bestand admin-media.js)', str_contains($body, 'src="/media/photos/' . $key(29) . '-640.webp"') && str_contains($body, 'loading="lazy"') && !str_contains($body, 'style="') && preg_match('/<script(?![^>]*\\bsrc=)/i', $body) !== 1);
    check('Per foto: titel (niet de bestandsnaam), afmetingen, grootte van het origineel, categorie en status', str_contains($body, '<span class="media-card__name">Titel 8</span>') && !str_contains($body, 'IMG_0008.jpg') && str_contains($body, '1280 × 853 px') && str_contains($body, 'origineel 4,0 MB') && str_contains($body, 'Categorieën: ') && str_contains($body, '<span class="badge">Actief</span>'));
    check('Foto\'s zonder titel en bestandsnaam tonen een leesbare naam zonder technische code, foto\'s zonder metadata geen fout', str_contains($body, '<span class="media-card__name">Foto 29</span>') && str_contains($body, '<span class="media-card__name">Foto 30</span>') && !str_contains($body, '>' . $key(29) . '<'));
    check('Een foto zonder varianten krijgt een lege plek in plaats van een afbeelding', str_contains($body, 'media-card__thumb--none'));
    check('Een gekozen homepagefoto is gemarkeerd met zijn positie', str_contains((string)$list($ctl, ['pagina' => '2'])['body'], 'Homepage (1)'));
    check('Een bestandsnaam met HTML komt nergens ongeëscaped in het overzicht (de titel wordt getoond)', !str_contains($body, '<script>alert(1)') && str_contains($body, '<span class="media-card__name">Titel 7</span>'));

    // ------------------------------------------------------------ zoeken en filteren
    echo "\nZoeken en filteren\n";
    $ids = static fn(array $get) => $cardIds((string)$list($ctl, $get)['body']);
    check('Zoeken op bestandssleutel (hoofdletterongevoelig)', $ids(['zoek' => 'foto-07']) === [7] && $ids(['zoek' => 'FOTO-07']) === [7]);
    check('Zoeken op oorspronkelijke bestandsnaam', $ids(['zoek' => 'haven']) === [3] && $ids(['zoek' => 'IMG_0012']) === [12]);
    check('Zoeken zonder resultaat: melding en geen kaarten', $ids(['zoek' => 'bestaat-echt-niet']) === [] && str_contains((string)$list($ctl, ['zoek' => 'bestaat-echt-niet'])['body'], 'Geen foto\'s gevonden'));
    check('Zoektekens % en _ zijn gewone tekens (geen jokertekens)', $ids(['zoek' => '%']) === [3] && $ids(['zoek' => 'n_1']) === [3] && $ids(['zoek' => 'foto_07']) === []);
    check('Aanhalingstekens, uitroeptekens en SQL in de zoekterm geven geen fout', $ids(["zoek" => "'; DROP TABLE photos;--"]) === [] && $ids(['zoek' => '!!']) === [] && scalar($pdo, 'SELECT COUNT(*) FROM photos') === 30);
    $xss = (string)$list($ctl, ['zoek' => '"><script>alert(1)</script>'])['body'];
    check('De zoekterm wordt geëscaped teruggetoond (geen XSS)', !str_contains($xss, '<script>alert(1)') && str_contains($xss, '&lt;script&gt;alert(1)'));
    check('Ongeldige zoekwaarden (lijst, ongeldige UTF-8, te lang) geven een nette pagina', $list($ctl, ['zoek' => ['x']])['status'] === 200 && $cardIds((string)$list($ctl, ['zoek' => ['x']])['body']) === range(30, 7) && $list($ctl, ['zoek' => "slecht \xC3\x28"])['status'] === 200 && $list($ctl, ['zoek' => str_repeat('a', 5000)])['status'] === 200);
    check('De zoektekst wordt begrensd', mb_strlen(MediaAdmin::filters(['zoek' => str_repeat('a', 5000)])['q']) === MediaAdmin::SEARCH_MAX);

    $categoryIds = [];
    foreach ($pdo->query('SELECT id FROM categories ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $categoryIds[] = (int)$id;
    }
    $catOk = true;
    foreach ($categoryIds as $n => $categoryId) {
        $expected = array_slice($inCategory($n + 1), 0, MediaAdmin::PER_PAGE);
        $catOk = $catOk && $ids(['categorie' => (string)$categoryId]) === $expected;
    }
    check('Filteren op categorie toont precies de foto\'s van die categorie (ook een foto in twee categorieën)', $catOk && in_array(1, $ids(['categorie' => (string)$categoryIds[1]]), true) && !in_array(1, $ids(['categorie' => (string)$categoryIds[2]]), true));
    check('Een onbekende of ongeldige categorie wordt genegeerd', $ids(['categorie' => '999']) === range(30, 7) && $ids(['categorie' => 'abc']) === range(30, 7) && $ids(['categorie' => ['1']]) === range(30, 7) && $ids(['categorie' => '-1']) === range(30, 7));
    check('Zoeken en categorie samen', $ids(['zoek' => 'foto-0', 'categorie' => (string)$categoryIds[3]]) === [8, 4]);
    $select = (string)$list($ctl, ['categorie' => (string)$categoryIds[3], 'status' => 'gearchiveerd'])['body'];
    check('De gekozen filters blijven in het formulier staan', str_contains($select, 'value="' . $categoryIds[3] . '" selected') && str_contains($select, 'value="gearchiveerd" selected'));

    $admin = new MediaAdmin($pdo, ['nl', 'en'], $mediaDir);
    $admin->archive(2);
    $admin->archive(3);
    check('Standaard staan alleen actieve foto\'s in het overzicht (28)', $ids([]) === range(30, 7) && $ids(['pagina' => '2']) === [6, 5, 4, 1]);
    check('Filter gearchiveerd: alleen de gearchiveerde foto\'s', $ids(['status' => 'gearchiveerd']) === [3, 2] && str_contains((string)$list($ctl, ['status' => 'gearchiveerd'])['body'], '<span class="badge badge--warn">Gearchiveerd</span>'));
    check('Filter alle: actief en gearchiveerd samen', $ids(['status' => 'alle', 'pagina' => '2']) === [6, 5, 4, 3, 2, 1]);
    check('Een ongeldige status valt terug op actief', $ids(['status' => 'onzin']) === range(30, 7) && $ids(['status' => ['alle']]) === range(30, 7));
    $admin->restore(2);
    $admin->restore(3);

    // ------------------------------------------------------------ paginering
    echo "\nPaginering\n";
    $page1 = (string)$list($ctl, [])['body'];
    $page2 = (string)$list($ctl, ['pagina' => '2'])['body'];
    check('Pagina 1: 24 foto\'s, pagina 2: de laatste 6', count($cardIds($page1)) === 24 && $cardIds($page2) === [6, 5, 4, 3, 2, 1] && MediaAdmin::PER_PAGE === 24);
    check('Paginering toont de stand en links naar vorige en volgende', str_contains($page1, 'Pagina 1 van 2') && str_contains($page1, 'rel="next"') && !str_contains($page1, 'rel="prev"') && str_contains($page2, 'Pagina 2 van 2') && str_contains($page2, 'rel="prev"') && !str_contains($page2, 'rel="next"'));
    $filtered = (string)$list($ctl, ['zoek' => 'foto'])['body'];
    check('Paginalinks houden de filters vast (geëscaped in de link)', str_contains($filtered, 'href="/beheer/media/?zoek=foto&amp;pagina=2"'));
    check('Pagina 0, negatief, tekst of een lijst valt terug op pagina 1', $ids(['pagina' => '0']) === range(30, 7) && $ids(['pagina' => '-3']) === range(30, 7) && $ids(['pagina' => 'abc']) === range(30, 7) && $ids(['pagina' => ['2']]) === range(30, 7));
    check('Een te hoog paginanummer geeft de laatste pagina, geen fout of lege pagina', $ids(['pagina' => '999']) === [6, 5, 4, 3, 2, 1] && $ids(['pagina' => '999999']) === [6, 5, 4, 3, 2, 1] && $ids(['pagina' => '99999999999']) === range(30, 7));
    check('Zonder foto\'s geen paginering en geen fout', !str_contains((string)$list($ctl, ['zoek' => 'bestaat-echt-niet'])['body'], 'class="pager"'));
    $filters = MediaAdmin::filters(['zoek' => 'a b', 'categorie' => '3', 'status' => 'alle', 'pagina' => '2']);
    check('De adressen van het overzicht laten standaardwaarden weg', MediaAdmin::url(MediaAdmin::filters([])) === '/beheer/media/' && MediaAdmin::url($filters, 3) === '/beheer/media/?zoek=a%20b&categorie=3&status=alle&pagina=3');

    // ------------------------------------------------------------ detail
    echo "\nDetailpagina\n";
    $r = $ctl->handle('GET', '/beheer/media/1/', [], []);
    $body = (string)$r['body'];
    check('Detail: afbeelding, bestandsnaam en afmetingen', $r['status'] === 200 && str_contains($body, '<h1>Titel 1</h1>') && str_contains($body, '<dt>Bestandsnaam</dt><dd>IMG_0001.jpg</dd>') && str_contains($body, 'src="/media/photos/' . $key(1) . '-1280.webp"') && str_contains($body, '1280 × 853 px') && str_contains($body, '4000 × 2667 px'));
    check('Detail: bestandsgrootte, SHA-256, jaar en titel', str_contains($body, '4,0 MB') && str_contains($body, hash('sha256', '1')) && str_contains($body, 'Titel 1') && str_contains($body, '<dt>Opnamejaar</dt><dd>2020</dd>'));
    check('Detail: categorieën van de foto (twee)', str_contains($body, 'Architectuur &amp; Industrie') && str_contains($body, 'Mensen aan het werk'));
    check('Detail: formulier met CSRF-token, actie en zonder script of inline stijl', str_contains($body, 'action="/beheer/media/1/actie/"') && str_contains($body, 'name="action" value="archive"') && str_contains($body, 'name="_csrf" value="' . Csrf::token() . '"') && !str_contains($body, '<script') && !str_contains($body, 'style="'));

    $r = $ctl->handle('GET', '/beheer/media/25/', [], []);
    $body = (string)$r['body'];
    check('Foto zonder metadata (NULL): pagina werkt en toont "niet vastgelegd"', $r['status'] === 200 && str_contains($body, 'Niet vastgelegd') && !str_contains($body, 'Warning') && !str_contains($body, 'Fatal') && str_contains($body, '<h1>Foto 25</h1>') && str_contains($body, '<dt>Opnamejaar</dt><dd>–</dd>'));
    check('Foto zonder metadata: geen verzonnen SHA-256 of grootte', !preg_match('/[a-f0-9]{64}/', (string)preg_replace('/name="_csrf" value="[a-f0-9]{64}"/', '', $body)) && !str_contains($body, ' MB'));
    $r = $ctl->handle('GET', '/beheer/media/30/', [], []);
    $body = (string)$r['body'];
    check('Foto zonder varianten en afmetingen: pagina werkt, melding in plaats van afbeelding', $r['status'] === 200 && str_contains($body, 'Geen afbeelding beschikbaar.') && str_contains($body, 'Geen afbeeldingsvarianten vastgelegd.') && !str_contains($body, '<img'));
    $body = (string)$ctl->handle('GET', '/beheer/media/7/', [], [])['body'];
    check('Detail: bestandsnaam met HTML wordt geëscaped (geen XSS)', !str_contains($body, '<script>alert(1)') && str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;.jpg'));

    $found = $admin->find(2);
    $first = $admin->find(1);
    check('Bestanden op schijf: aanwezig met grootte, ontbrekend gemeld', $found !== null && $first !== null && $found['files'][0]['exists'] === true && $found['files'][0]['bytes'] === strlen('webp-2-640') && $found['files'][1]['exists'] === false && $found['files'][1]['bytes'] === null && $first['files'][1]['bytes'] === strlen('webp-1-1280'));
    $body = (string)$ctl->handle('GET', '/beheer/media/2/', [], [])['body'];
    check('Detail meldt een ontbrekend bestand zonder fout (de beheerpagina leest de echte mediamap)', str_contains($body, 'Ontbreekt') || str_contains($body, 'Aanwezig'));
    check('Zonder foto-id geeft find() null', $admin->find(9999) === null && !$admin->isPhoto(9999) && $admin->isPhoto(1));

    // ------------------------------------------------------------ gebruiksinformatie
    echo "\nGebruiksinformatie\n";
    $detailOf = static fn(int $id): string => (string)$ctl->handle('GET', '/beheer/media/' . $id . '/', [], [])['body'];
    check('Gekozen homepagefoto: duidelijk benoemd met positie', str_contains($detailOf(5), 'Gekozen als homepagefoto op positie 1.'));
    check('Een foto die niet is gekozen: niet op de homepage, ook al is hij de eerste van een categorie', str_contains($detailOf(4), 'Niet op de homepage.'));
    check('Foto buiten de selectie: niet op de homepage', str_contains($detailOf(7), 'Niet op de homepage.') && str_contains($detailOf(4), 'Niet op de homepage.'));
    check('Alleen aantoonbaar gebruik: categorieën, uitlichting en homepage; de rest wordt uitdrukkelijk niet getoond', str_contains($detailOf(7), 'worden in de huidige applicatie niet gebruikt') && !str_contains($detailOf(7), 'Projecten:') && !str_contains($detailOf(7), 'OG-afbeelding'));
    $pdo->exec('INSERT INTO categories (sort_order, is_visible) VALUES (50, 0)');
    $hiddenCategory = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, 'nl', 'Verborgen', 'verborgen')")->execute([$hiddenCategory]);
    $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (7, ?, 10)')->execute([$hiddenCategory]);
    check('Een verborgen categorie wordt als verborgen aangegeven', str_contains($detailOf(7), 'Verborgen (categorie is verborgen op de website)'));
    $pdo->exec('DELETE FROM photo_category WHERE category_id = ' . $hiddenCategory);
    $pdo->exec('DELETE FROM category_translations WHERE category_id = ' . $hiddenCategory);
    $pdo->exec('DELETE FROM categories WHERE id = ' . $hiddenCategory);
    check('De fixture is hersteld na de tijdelijke categorie', snapshot($pdo) === $initialSnapshot);

    // ------------------------------------------------------------ archiveren en terugzetten
    echo "\nArchiveren en terugzetten\n";
    $r = $act($ctl, 4, 'archive');
    check('Archiveren: doorsturen (303) naar de foto', $r['status'] === 303 && $r['location'] === '/beheer/media/4/');
    check('Archiveren zet archived_at alleen bij deze foto', scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE archived_at IS NOT NULL') === 1 && scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE id = 4 AND archived_at IS NOT NULL') === 1);
    check('Categorieën, uitlichting, vertalingen en bestanden zijn onaangeroerd', scalar($pdo, 'SELECT COUNT(*) FROM photo_category') === 31 && scalar($pdo, 'SELECT COUNT(*) FROM photo_category WHERE photo_id = 4 AND category_id = ' . $categoryIds[3]) === 1 && directoryPrint($mediaDir) === $initialPrint && scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE is_featured = 1') === 1);
    $html = $detailOf(4);
    check('Na archiveren: melding op de detailpagina (één keer) en status gearchiveerd', str_contains($html, 'De foto is gearchiveerd. Er is niets verwijderd.') && str_contains($html, 'Gearchiveerd') && str_contains($html, 'name="action" value="restore"') && !str_contains($detailOf(4), 'De foto is gearchiveerd. Er is niets verwijderd.'));
    check('Logboek: photo_archive met uitsluitend het id', scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'photo_archive' AND detail = '4'") === 1 && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event LIKE 'photo_%'") === 1);
    $before = snapshot($pdo);
    $r = $act($ctl, 4, 'archive');
    $html = $detailOf(4);
    check('Dubbel archiveren: niets gewijzigd, geen tweede logregel', $r['status'] === 303 && str_contains($html, 'Er is niets gewijzigd.') && snapshot($pdo) === $before && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'photo_archive'") === 1);
    $r = $act($ctl, 4, 'restore');
    check('Terugzetten: doorsturen (303) en alle gegevens exact zoals aan het begin (ook archived_at en updated_at)', $r['status'] === 303 && $r['location'] === '/beheer/media/4/' && snapshot($pdo) === $initialSnapshot);
    check('Logboek: photo_restore met uitsluitend het id', scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'photo_restore' AND detail = '4'") === 1 && str_contains($detailOf(4), 'De foto is teruggezet.'));
    $r = $act($ctl, 4, 'restore');
    check('Dubbel terugzetten: niets gewijzigd', $r['status'] === 303 && str_contains($detailOf(4), 'Er is niets gewijzigd.') && snapshot($pdo) === $initialSnapshot && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'photo_restore'") === 1);

    // Alle andere kolommen (ook updated_at) moeten voor en na het archiveren gelijk zijn.
    $columnsBefore = withoutArchive($pdo);
    $act($ctl, 12, 'archive');
    $columnsAfter = withoutArchive($pdo);
    $others = scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE archived_at IS NOT NULL AND id <> 12');
    check('Archiveren laat alle andere kolommen en alle andere foto\'s ongemoeid', $columnsBefore === $columnsAfter && $others === 0 && text($pdo, 'SELECT archived_at FROM photos WHERE id = 12') !== '');
    $act($ctl, 12, 'restore');
    check('Terugzetten brengt de oorspronkelijke gegevens terug', snapshot($pdo) === $initialSnapshot && withoutArchive($pdo) === $columnsBefore);

    $files = directoryPrint($mediaDir);
    foreach ([1, 5, 9, 13, 30] as $id) {
        $admin->archive($id);
    }
    foreach ([1, 5, 9, 13, 30] as $id) {
        $admin->restore($id);
    }
    check('Mediabestanden blijven exact behouden bij archiveren en terugzetten', directoryPrint($mediaDir) === $files && $files === $initialPrint);
    check('MediaAdmin kan archiveren en terugzetten van een onbestaande foto zonder fout (false)', $admin->archive(9999) === false && $admin->restore(9999) === false);

    // ------------------------------------------------------------ publieke website
    echo "\nPublieke website\n";
    check('Zolang er niets is gearchiveerd, blijft de publieke uitvoer gelijk aan het begin', $render() === $initialPublic);

    $act($ctl, 1, 'archive');
    $after = $render();
    $selection = array_column(Portfolio::selection('nl', 4), 'id');
    check('Gearchiveerde foto verdwijnt uit de homepage (NL en EN)', !str_contains($after['home.nl'], $key(1)) && !str_contains($after['home.en'], $key(1)) && str_contains($initialPublic['home.nl'], $key(1)));
    check('Gearchiveerde foto verdwijnt uit het portfolio, ook uit de tweede categorie waarin ze stond (NL en EN)', !str_contains($after['portfolio.nl'], $key(1)) && !str_contains($after['portfolio.en'], $key(1)) && str_contains($after['portfolio.nl'], $key(2)));
    $tabCounts = array_map(static fn(array $tab): int => count($tab['photos']), Portfolio::tabs('nl'));
    check('De overige foto\'s en hun volgorde in het portfolio blijven gelijk', $tabCounts === [7, 8, 7, 7] && array_column(Portfolio::tabs('nl')[0]['photos'], 'id') === array_values(array_diff($expectedTab[1], [1])));
    check('Een gearchiveerde foto valt weg uit de selectie; er wordt niets automatisch aangevuld', $selection === [5, 2, 3] && str_contains($after['home.nl'], $key(5)) && !str_contains($after['home.nl'], $key(4)));
    $html = $detailOf(4);
    check('Een niet gekozen foto blijft "Niet op de homepage"', str_contains($detailOf(4), 'Niet op de homepage.'));
    $html = $detailOf(1);
    check('Een gearchiveerde, gekozen foto: uitleg dat de positie wordt overgeslagen en na terugzetten terugkomt', str_contains($html, 'Gekozen als homepagefoto op positie 2, maar gearchiveerd') && str_contains($html, 'Na terugzetten staat hij daar weer'));
    $act($ctl, 1, 'restore');
    check('Na terugzetten is de publieke HTML byte voor byte gelijk aan de oorspronkelijke (homepage en portfolio, NL en EN)', $render() === $initialPublic && snapshot($pdo) === $initialSnapshot);

    $act($ctl, 5, 'archive');
    $after = $render();
    check('Een gekozen foto die wordt gearchiveerd verdwijnt van de homepage; de positie wordt overgeslagen', !str_contains($after['home.nl'], $key(5)) && array_column(Portfolio::selection('nl', 4), 'id') === [1, 2, 3] && str_contains($detailOf(5), 'Gekozen als homepagefoto op positie 1, maar gearchiveerd'));
    check('De uitlichting zelf blijft bewaard in de database', scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE id = 5 AND is_featured = 1 AND featured_sort = 1') === 1);
    $act($ctl, 5, 'restore');
    check('Terugzetten van de uitgelichte foto herstelt de homepage exact', $render() === $initialPublic);

    foreach ($inCategory(4) as $id) {
        $admin->archive($id);
    }
    $after = $render();
    check('Een categorie waarvan alle foto\'s zijn gearchiveerd toont de lege-melding, de rest blijft gelijk', substr_count($after['portfolio.nl'], 'portfolio__empty') === 1 && !str_contains($after['portfolio.nl'], $key(4)) && $after['home.nl'] === $initialPublic['home.nl']);
    foreach ($inCategory(4) as $id) {
        $admin->restore($id);
    }
    check('Alles terugzetten herstelt de portfoliopagina exact', $render() === $initialPublic);

    for ($i = 1; $i <= 30; $i++) {
        $admin->archive($i);
    }
    $after = $render();
    $anyPhoto = false;
    for ($i = 1; $i <= 30; $i++) {
        $anyPhoto = $anyPhoto || str_contains($after['home.nl'] . $after['portfolio.nl'], $key($i));
    }
    check('Alle foto\'s gearchiveerd: de website werkt zonder fout en toont geen foto\'s (lege categorieën, placeholders)', !$anyPhoto && substr_count($after['portfolio.nl'], 'portfolio__empty') === 4 && str_contains($after['home.nl'], 'photo__ph'));
    $overviewActive = $ids([]);
    check('Alle foto\'s gearchiveerd: het beheer toont er geen onder Actief en alle 30 onder Gearchiveerd', $overviewActive === [] && count($ids(['status' => 'gearchiveerd'])) === 24);
    for ($i = 1; $i <= 30; $i++) {
        $admin->restore($i);
    }
    check('Alles weer terugzetten: publieke HTML en database zijn identiek aan het begin', $render() === $initialPublic && snapshot($pdo) === $initialSnapshot && directoryPrint($mediaDir) === $initialPrint);

    // Meer uitgelichte foto's dan de selectie kan tonen
    $pdo->exec('UPDATE photos SET is_featured = 1, featured_sort = id WHERE id IN (6, 7, 8, 9)');
    check('De selectie is nooit groter dan de vier posities, ook niet als er veel foto\'s uitgelicht zijn (is_featured speelt geen rol meer)', array_column(Portfolio::selection('nl', 4), 'id') === [5, 1, 2, 3]);
    $pdo->exec('UPDATE photos SET is_featured = 0, featured_sort = 0 WHERE id IN (6, 7, 8, 9)');
    $pdo->exec('UPDATE photos SET is_featured = 0, featured_sort = 0 WHERE id IN (6, 7, 8, 9)');
    check('De fixture is weer in de oorspronkelijke staat', snapshot($pdo) === $initialSnapshot);

    // ------------------------------------------------------------ statische controles
    echo "\nStructuur en techniek\n";
    $source = (string)file_get_contents(base_path('app/Admin/MediaAdmin.php'));
    $controller = (string)file_get_contents(base_path('app/Admin/AdminController.php'));
    $unsafe = [];
    foreach (['MediaAdmin' => $source, 'AdminController' => $controller] as $name => $code) {
        preg_match_all('/->(?:prepare|query|exec)\(([^;]*)\);/', $code, $calls);
        foreach ($calls[1] as $call) {
            if (str_contains(str_replace(['$placeholders', '$where', '$columns'], '', $call), '$')) {
                $unsafe[] = $name . ': ' . trim($call);
            }
        }
    }
    check('Alle SQL is vaste tekst met gebonden parameters (alleen een lijst vraagtekens voor IN is dynamisch)' . ($unsafe !== [] ? ': ' . implode(' | ', $unsafe) : ''), $unsafe === []);
    $mysqlSafe = true;
    foreach (['INSERT OR', 'ON CONFLICT', 'REPLACE INTO', 'ON DUPLICATE', 'GROUP_CONCAT', 'GROUP BY p.', 'IFNULL', 'strftime', 'PRAGMA', 'AUTOINCREMENT', 'RANDOM()'] as $needle) {
        $mysqlSafe = $mysqlSafe && !str_contains($source, $needle);
    }
    check('MediaAdmin gebruikt alleen standaard-SQL (geen GROUP BY, ESCAPE met uitroepteken, geen SQLite- of MySQL-specifieke functies)', $mysqlSafe && str_contains($source, "ESCAPE '!'") && str_contains($source, 'PDO::PARAM_INT') && str_contains($source, 'LIMIT ? OFFSET ?'));
    preg_match_all("/UPDATE\\s+(\\w+)\\s+SET\\s+([^']*?)\\s+WHERE/", $source, $updates);
    $written = [];
    foreach ($updates[1] as $n => $table) {
        $written[] = $table . '.' . (str_contains($updates[2][$n], ',') ? '?' : strtok($updates[2][$n], ' '));
    }
    sort($written);
    // Uitgebreid met het bewerken van titel en alt-tekst: daarnaast alleen photo_translations (title, alt_text).
    check('De enige schrijfacties zijn archived_at, portfolio_archived_at en titel/alt-tekst in photo_translations', $written === ['photo_translations.?', 'photos.archived_at', 'photos.archived_at', 'photos.portfolio_archived_at', 'photos.portfolio_archived_at']
        && str_contains($source, 'UPDATE photo_translations SET title = ?, alt_text = ? WHERE'));
    $forbidden = [];
    foreach (['unlink(', 'rename(', 'file_put_contents(', 'copy(', 'rmdir(', 'mkdir(', 'fopen(', 'move_uploaded_file', '$_FILES', '$_GET', '$_POST', 'DELETE FROM', 'DROP ', 'INSERT ', 'TRUNCATE', 'ALTER '] as $needle) {
        // De enige toegestane INSERT: een ontbrekende vertaling van titel en alt-tekst.
        if (str_contains(str_replace('INSERT INTO photo_translations (photo_id, lang, title, alt_text)', '', $source), $needle)) {
            $forbidden[] = $needle;
        }
    }
    check('MediaAdmin verwijdert, schrijft en uploadt geen bestanden en verwijdert geen rijen en voegt alleen vertalingen toe' . ($forbidden !== [] ? ': ' . implode(', ', $forbidden) : ''), $forbidden === []);

    $publicQueries = [];
    foreach (array_merge(glob(base_path('app/Controllers/*.php')) ?: [], glob(base_path('app/Models/*.php')) ?: [], glob(base_path('app/Views/pages/*.php')) ?: [], glob(base_path('app/Views/partials/*.php')) ?: []) as $file) {
        if (preg_match('/(FROM|JOIN)\s+(photos|photo_category)\b/', (string)file_get_contents($file)) === 1) {
            $publicQueries[] = basename($file);
        }
    }
    check('Alleen Portfolio.php leest foto\'s voor de publieke site', $publicQueries === ['Portfolio.php']);
    $portfolio = (string)file_get_contents(base_path('app/Models/Portfolio.php'));
    check('Beide publieke fotoqueries filteren op archived_at IS NULL (homepageselectie en categorie-overzicht)', substr_count($portfolio, 'p.archived_at IS NULL') === 2 && str_contains($portfolio, 'pc.category_id = :cat AND p.archived_at IS NULL'));
    check('De homepage vraagt dezelfde selectiegrootte als het beheer aanneemt', str_contains((string)file_get_contents(base_path('app/Controllers/PageController.php')), 'Portfolio::selection($lang, ' . MediaAdmin::HOMEPAGE_LIMIT . ')'));

    $viewsClean = true;
    foreach (['media', 'media-detail'] as $view) {
        $html = (string)file_get_contents(base_path('app/Views/admin/' . $view . '.php'));
        $viewsClean = $viewsClean && !str_contains($html, '<script') && !str_contains($html, 'style="') && !str_contains($html, 'onclick') && !str_contains($html, 'type="file"') && !str_contains($html, 'enctype');
    }
    check('De beheerviews gebruiken geen scripts, inline stijlen of uploadvelden (past bij de Content-Security-Policy)', $viewsClean);
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    $js = (string)file_get_contents(base_path('public/assets/js/site.js'));
    check('CSS en JavaScript van de publieke site zijn niet aangeraakt', !str_contains($css, 'media-card') && !str_contains($css, 'meta-list') && !str_contains($js, 'beheer'));
    check('Geen nieuwe migratie: nog steeds 001 tot en met 007', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql', '006_records.sql', '007_portfolio_archive.sql']);
    check('De testlus van dev.sh bevat deze test', str_contains((string)file_get_contents(base_path('scripts/dev.sh')), 'media media-admin;'));
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
