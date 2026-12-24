<?php
declare(strict_types=1);

/**
 * Gerichte controles voor de laatste aanvullingen voor livegang:
 *   1. foto's bij diensten (uit de bestaande mediabibliotheek, voor alle talen gelijk),
 *   2. de homepage-selectie (highlightfoto 4),
 *   3. socialmedia-links bij Contact (beheer via het CMS).
 * Gebruik: php tests/livegang.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database en de echte mediamap: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * Er worden geen bestanden in public/media of public/assets geschreven; de foto's in de testdatabase zijn alleen rijen.
 * De vergelijking met de nulmeting van de publieke site doe je apart met: php tests/baseline.php --check
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Router;
use App\Core\Session;
use App\Core\Social;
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

function scalar(PDO $pdo, string $sql): int
{
    return (int)$pdo->query($sql)->fetchColumn();
}

function dump(PDO $pdo, string $sql): string
{
    $rows = array_map(static fn(array $row): string => (string)json_encode($row), $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    sort($rows);
    return md5((string)json_encode($rows));
}

$work = sys_get_temp_dir() . '/hansvos-livegang-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'livegang-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
(new Migrator(Database::connection(), 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4; // alleen in de tests: snel hashen

$good = 'Zomerwind-4471-boven';
$counter = 0;

/** Nieuwe database met migraties en beginwaarden, met foto's a, b, c actief, d gearchiveerd en een foto zonder formaten. */
$fresh = static function () use ($work, &$counter): PDO {
    $counter++;
    Session::useMemory();
    Config::merge(['social' => ['youtube' => '', 'instagram' => '', 'linkedin' => '']]);
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/t' . $counter . '.sqlite']]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    (new ContentSeeder($pdo))->run();
    foreach (['a', 'b', 'c', 'd'] as $letter) {
        $variants = json_encode([['w' => 640, 'f' => 'foto-' . $letter . '-640.webp'], ['w' => 1280, 'f' => 'foto-' . $letter . '-1280.webp'], ['w' => 2000, 'f' => 'foto-' . $letter . '-2000.webp']]);
        $insert = $pdo->prepare('INSERT INTO photos (file_key, width, height, variants, original_filename, archived_at) VALUES (?, 2000, 1333, ?, ?, ?)');
        $insert->execute(['foto-' . $letter . '-abc', $variants, 'Origineel ' . $letter . '.jpg', $letter === 'd' ? '2026-01-01 00:00:00' : null]);
    }
    $pdo->exec("INSERT INTO photos (file_key, width, height, variants) VALUES ('zonder-formaten', 100, 100, '[]')");
    Content::useConnection($pdo);
    Social::reset();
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
$show = static fn(string $page, string $lang): string => (new PageController($router))->show($page, $lang);
$idOf = static fn(PDO $pdo, string $letter): int => scalar($pdo, "SELECT id FROM photos WHERE file_key = 'foto-" . $letter . "-abc'");
$serviceId = static fn(PDO $pdo, string $key): int => scalar($pdo, "SELECT id FROM page_items WHERE item_group = 'services' AND item_key = '" . $key . "'");
$src = static fn(string $letter, int $width = 1280): string => '/media/photos/foto-' . $letter . '-' . $width . '.webp';
$imgUrl = static fn(int $id): string => '/beheer/diensten/' . $id . '/afbeelding/';
$choose = static fn(AdminController $ctl, int $service, mixed $media): array => $ctl->handle('POST', '/beheer/diensten/' . $service . '/afbeelding/', [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => $media]);
$clear = static fn(AdminController $ctl, int $service): array => $ctl->handle('POST', '/beheer/diensten/' . $service . '/afbeelding/', [], ['_csrf' => Csrf::token(), 'action' => 'clear']);
/** Het <article> van een dienst op de dienstenpagina, op anker. */
$article = static function (string $html, string $slug): string {
    return preg_match('#<article class="service" id="' . preg_quote($slug, '#') . '".*?</article>#s', $html, $m) === 1 ? $m[0] : '';
};
/** Gegevens van de diensten die niets met de foto te maken hebben (tekst, volgorde, status, ankers). */
$serviceData = static fn(PDO $pdo): string => dump($pdo, 'SELECT id, item_key, sort_order, is_visible, is_featured, archived_at FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations') . dump($pdo, 'SELECT * FROM page_item_slug_aliases');

try {
    // =============================================================== 1. foto's bij diensten
    echo "1. Foto's bij diensten: toegang en CSRF\n";
    $pdo = $fresh();
    $arch = $serviceId($pdo, 'architecture');
    $before = dump($pdo, 'SELECT * FROM page_items');
    $ctl = new AdminController($pdo);
    $r1 = $ctl->handle('GET', $imgUrl($arch), [], []);
    $r2 = $ctl->handle('POST', $imgUrl($arch), [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => (string)$idOf($pdo, 'a')]);
    $r3 = $ctl->handle('POST', $imgUrl($arch), [], ['_csrf' => Csrf::token(), 'action' => 'clear']);
    check('Zonder inloggen: kiezer, koppelen en wissen sturen naar het inlogformulier en wijzigen niets', $r1['status'] === 302 && $r2['status'] === 302 && $r3['status'] === 302 && $r1['location'] === '/beheer/inloggen/' && dump($pdo, 'SELECT * FROM page_items') === $before);

    $ctl = $loggedIn($pdo);
    $id = (string)$idOf($pdo, 'a');
    $noToken = $ctl->handle('POST', $imgUrl($arch), [], ['action' => 'set', 'media_id' => $id]);
    $wrong = $ctl->handle('POST', $imgUrl($arch), [], ['_csrf' => 'verkeerd', 'action' => 'set', 'media_id' => $id]);
    $array = $ctl->handle('POST', $imgUrl($arch), [], ['_csrf' => [Csrf::token()], 'action' => 'set', 'media_id' => $id]);
    $clearNoToken = $ctl->handle('POST', $imgUrl($arch), [], ['action' => 'clear']);
    check('Koppelen en wissen zonder (of met een verkeerd) CSRF-token wordt geweigerd (403), niets gewijzigd', $noToken['status'] === 403 && $wrong['status'] === 403 && $array['status'] === 403 && $clearNoToken['status'] === 403 && dump($pdo, 'SELECT * FROM page_items') === $before);
    check('Een onbekende dienst of een onbekend pad geeft 404', $ctl->handle('GET', $imgUrl(99999), [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/diensten/abc/afbeelding/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/diensten/' . $arch . '/afbeelding/extra/', [], [])['status'] === 404);

    echo "\n1. Foto's bij diensten: editor en kiezer\n";
    $html = (string)$ctl->handle('GET', '/beheer/diensten/' . $arch . '/', [], [])['body'];
    check('De dienst-editor toont het fotoblok met een Foto kiezen-knop en zonder wis-knop', str_contains($html, 'id="image-slots-title"') && str_contains($html, 'href="/beheer/diensten/' . $arch . '/afbeelding/"') && str_contains($html, 'Foto kiezen') && !str_contains($html, 'Koppeling wissen') && !str_contains($html, 'kan zodra de mediabibliotheek beschikbaar is'));
    check('Het tekstformulier van de dienst bevat geen foto-formulier (geen geneste formulieren)', (static function () use ($html): bool {
        $start = strpos($html, 'class="editor"');
        $end = strpos($html, '</form>', (int)$start);
        return $start !== false && $end !== false && !str_contains(substr($html, (int)$start, $end - $start), 'afbeelding/');
    })());
    $new = (string)$ctl->handle('GET', '/beheer/diensten/nieuw/', [], [])['body'];
    check('Bij een nieuwe dienst staat dat de dienst eerst moet worden opgeslagen', str_contains($new, 'Sla de dienst eerst op') && !str_contains($new, 'image-slots-title'));
    $picker = $ctl->handle('GET', $imgUrl($arch), [], []);
    $body = (string)$picker['body'];
    check('De kiezer toont alleen actieve foto\'s uit de mediabibliotheek, met kiesknoppen en een CSRF-token', $picker['status'] === 200 && substr_count($body, '<li class="media-card">') === 4 && substr_count($body, 'name="action" value="set"') === 4 && str_contains($body, '<span class="media-card__name">Origineel a</span>') && !str_contains($body, '>Origineel d<') && str_contains($body, 'name="_csrf"') && str_contains($body, 'alle talen'));

    echo "\n1. Foto's bij diensten: koppelen, weergeven en wissen\n";
    $originalPhotos = dump($pdo, 'SELECT * FROM photos');
    $data = $serviceData($pdo);
    $nlBefore = $show('services', 'nl');
    $enBefore = $show('services', 'en');
    $slugNl = (string)$pdo->query("SELECT slug FROM page_item_translations WHERE item_id = " . $arch . " AND lang = 'nl'")->fetchColumn();
    $slugEn = (string)$pdo->query("SELECT slug FROM page_item_translations WHERE item_id = " . $arch . " AND lang = 'en'")->fetchColumn();
    check('Zonder koppeling staat er in de dienst geen CMS-foto (placeholder zoals voorheen)', !str_contains($article($nlBefore, $slugNl), '/media/photos/') && str_contains($article($nlBefore, $slugNl), 'photo__ph'));

    $r = $choose($ctl, $arch, $id);
    check('Een foto kiezen werkt (303 terug naar de dienst) en zet alleen media_id van die dienst', $r['status'] === 303 && $r['location'] === '/beheer/diensten/' . $arch . '/' && scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $arch) === (int)$id && scalar($pdo, 'SELECT COUNT(*) FROM page_items WHERE media_id IS NOT NULL') === 1);
    check('De dienstteksten, ankers, volgorde en status blijven ongewijzigd', $serviceData($pdo) === $data);
    check('De foto zelf en alle andere fotogegevens blijven ongewijzigd (alleen gekoppeld)', dump($pdo, 'SELECT * FROM photos') === $originalPhotos);
    $nl = $show('services', 'nl');
    $en = $show('services', 'en');
    check('De dienstenpagina (NL) toont de gekozen foto bij de juiste dienst, met srcset', str_contains($article($nl, $slugNl), 'src="' . $src('a') . '"') && str_contains($article($nl, $slugNl), $src('a', 640) . ' 640w') && str_contains($article($nl, $slugNl), $src('a', 2000) . ' 2000w'));
    check('De dienstenpagina (EN) toont dezelfde foto, onafhankelijk van de Engelse tekst', str_contains($article($en, $slugEn), 'src="' . $src('a') . '"') && !str_contains($article($en, $slugEn), 'photo__ph'));
    $others = true;
    foreach ($pdo->query("SELECT t.slug FROM page_item_translations t WHERE t.lang = 'nl' AND t.item_id <> " . $arch)->fetchAll(PDO::FETCH_COLUMN) as $slug) {
        $others = $others && !str_contains($article($nl, (string)$slug), '/media/photos/');
    }
    check('De andere vijf diensten zijn onveranderd (nog placeholder)', $others && substr_count($nl, '/media/photos/foto-a-') >= 1 && substr_count($article($nl, $slugNl), '<img') === 1);
    $home = $show('home', 'nl');
    check('De uitgelichte dienst op de homepage toont dezelfde foto', str_contains($home, $src('a')));

    echo "\n1. Foto's bij diensten: taalonafhankelijk\n";
    $post = ['_csrf' => Csrf::token(), 'title' => ['nl' => 'Architectuurfotografie NIEUW', 'en' => 'Architectural photography NEW'], 'body' => ['nl' => 'Nieuwe tekst', 'en' => 'New text'], 'published' => '1', 'featured' => '1'];
    $r = $ctl->handle('POST', '/beheer/diensten/' . $arch . '/', [], $post);
    check('Teksten in NL en EN aanpassen laat de gekoppelde foto staan', $r['status'] === 303 && scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $arch) === (int)$id && str_contains($show('services', 'nl'), 'Architectuurfotografie NIEUW') && str_contains($article($show('services', 'en'), $slugEn), 'src="' . $src('a') . '"'));
    $pdo->exec("DELETE FROM page_item_translations WHERE item_id = " . $arch . " AND lang = 'en'");
    check('Ook zonder Engelse vertaling blijft de koppeling bestaan (hoort bij de dienst, niet bij een taal)', scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $arch) === (int)$id && str_contains($article($show('services', 'nl'), $slugNl), $src('a')));
    $pdo->prepare("INSERT INTO page_item_translations (item_id, lang, slug, title, body, origin) VALUES (?, 'en', ?, 'Architectural photography', 'Text', 'edited')")->execute([$arch, $slugEn]);

    echo "\n1. Foto's bij diensten: vervangen, per dienst, wissen\n";
    $r = $choose($ctl, $arch, (string)$idOf($pdo, 'b'));
    check('Een andere foto kiezen vervangt de koppeling', $r['status'] === 303 && str_contains($article($show('services', 'nl'), $slugNl), $src('b')) && !str_contains($article($show('services', 'nl'), $slugNl), $src('a')));
    $again = $choose($ctl, $arch, (string)$idOf($pdo, 'b'));
    check('Dezelfde foto nogmaals kiezen verandert niets en meldt dat', $again['status'] === 303 && (string)Session::pull('flash_service', '') === 'Deze foto was al gekoppeld.');
    $corp = $serviceId($pdo, 'corporate');
    $choose($ctl, $corp, (string)$idOf($pdo, 'c'));
    $corpSlug = (string)$pdo->query("SELECT slug FROM page_item_translations WHERE item_id = " . $corp . " AND lang = 'nl'")->fetchColumn();
    check('Elke dienst heeft zijn eigen foto (de koppelingen zijn onafhankelijk)', str_contains($article($show('services', 'nl'), $corpSlug), $src('c')) && str_contains($article($show('services', 'nl'), $slugNl), $src('b')));
    $editor = (string)$ctl->handle('GET', '/beheer/diensten/' . $arch . '/', [], [])['body'];
    check('De editor toont de gekozen foto met naam, miniatuur en een wis-knop', str_contains($editor, '<strong>Origineel b</strong>') && str_contains($editor, '/media/photos/foto-b-') && str_contains($editor, 'Andere foto kiezen') && str_contains($editor, 'Koppeling wissen'));
    $r = $clear($ctl, $arch);
    check('Wissen leegt alleen de koppeling van die dienst; de foto en de andere dienst blijven', $r['status'] === 303 && scalar($pdo, 'SELECT COUNT(*) FROM page_items WHERE id = ' . $arch . ' AND media_id IS NULL') === 1 && scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $corp) === $idOf($pdo, 'c') && scalar($pdo, 'SELECT COUNT(*) FROM photos') === 5);
    check('Na wissen staat de dienst weer als voorheen (placeholder)', !str_contains($article($show('services', 'nl'), $slugNl), '/media/photos/') && str_contains($article($show('services', 'nl'), $slugNl), 'photo__ph'));
    $again = $clear($ctl, $arch);
    check('Nogmaals wissen doet niets en meldt dat', $again['status'] === 303 && (string)Session::pull('flash_service', '') === 'Er was geen koppeling om te wissen.');
    $clear($ctl, $corp);

    echo "\n1. Foto's bij diensten: ongeldige keuzes\n";
    $before = dump($pdo, 'SELECT * FROM page_items');
    $bad = [
        'tekst' => 'abc', 'nul' => '0', 'negatief' => '-1', 'leeg' => '', 'te lang' => '12345678901', 'met spatie' => '1 ',
        'sql' => '1 OR 1=1', 'bestaat niet' => '99999', 'gearchiveerd' => (string)$idOf($pdo, 'd'),
        'zonder formaten' => (string)scalar($pdo, "SELECT id FROM photos WHERE file_key = 'zonder-formaten'"), 'array' => ['1'],
    ];
    $rejected = true;
    $detail = '';
    foreach ($bad as $label => $value) {
        $r = $choose($ctl, $arch, $value);
        if ($r['status'] !== 422 || dump($pdo, 'SELECT * FROM page_items') !== $before) {
            $rejected = false;
            $detail .= ' ' . $label . '=' . $r['status'];
        }
    }
    check('Ongeldige, onbestaande, gearchiveerde en formaatloze foto\'s worden geweigerd (422), niets gewijzigd' . $detail, $rejected);
    $r = $ctl->handle('POST', $imgUrl($arch), [], ['_csrf' => Csrf::token(), 'action' => 'verwijder-alles']);
    check('Een onbekende actie wordt geweigerd', $r['status'] === 422 && dump($pdo, 'SELECT * FROM page_items') === $before);
    $r = $ctl->handle('POST', '/beheer/diensten/99999/afbeelding/', [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => (string)$idOf($pdo, 'a')]);
    check('Koppelen aan een onbekende dienst geeft 404', $r['status'] === 404);
    $pageItem = scalar($pdo, "SELECT i.id FROM page_items i JOIN pages p ON p.id = i.page_id WHERE p.page_key = 'home' LIMIT 1");
    $r = $pageItem > 0 ? $ctl->handle('POST', $imgUrl($pageItem), [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => (string)$idOf($pdo, 'a')]) : ['status' => 404];
    check('Alleen diensten kunnen een foto krijgen (andere page_items niet)', $r['status'] === 404 && dump($pdo, 'SELECT * FROM page_items') === $before);

    echo "\n1. Foto's bij diensten: gearchiveerde foto en publieke baseline\n";
    $choose($ctl, $arch, $id);
    $pdo->exec('UPDATE photos SET archived_at = \'2026-02-02 00:00:00\' WHERE id = ' . $id);
    Content::reset();
    $nl = $show('services', 'nl');
    check('Een later gearchiveerde foto geeft geen kapotte afbeelding: de website toont de placeholder', !str_contains($article($nl, $slugNl), '/media/photos/') && str_contains($article($nl, $slugNl), 'photo__ph'));
    $editor = (string)$ctl->handle('GET', '/beheer/diensten/' . $arch . '/', [], [])['body'];
    check('De editor waarschuwt dan dat de foto is gearchiveerd', str_contains($editor, 'is gearchiveerd') && str_contains($editor, 'Koppeling wissen'));
    $pdo->exec('UPDATE photos SET archived_at = NULL WHERE id = ' . $id);
    Content::reset();
    check('Na terugzetten van de foto is de koppeling weer zichtbaar', str_contains($article($show('services', 'nl'), $slugNl), $src('a')));
    $clear($ctl, $arch);

    $pdoBase = $fresh();
    $plain = [];
    foreach (['services', 'home'] as $page) {
        foreach (['nl', 'en'] as $lang) {
            $plain[$page . $lang] = preg_replace(['/(name="ft" value=")[^"]*(")/', '/\?v=\d+/'], ['$1T$2', '?v=0'], $show($page, $lang));
        }
    }
    $ctl2 = $loggedIn($pdoBase);
    $a2 = $serviceId($pdoBase, 'architecture');
    $choose($ctl2, $a2, (string)$idOf($pdoBase, 'a'));
    $clear($ctl2, $a2);
    $same = true;
    foreach (['services', 'home'] as $page) {
        foreach (['nl', 'en'] as $lang) {
            $same = $same && $plain[$page . $lang] === preg_replace(['/(name="ft" value=")[^"]*(")/', '/\?v=\d+/'], ['$1T$2', '?v=0'], $show($page, $lang));
        }
    }
    check('Koppelen en weer wissen laat de dienstenpagina en de homepage byte-voor-byte zoals voorheen (NL en EN)', $same);
    $migrations = array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []);
    sort($migrations);
    check('Geen nieuwe migratie: nog steeds 001 tot en met 007', $migrations === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql', '006_records.sql', '007_portfolio_archive.sql']);
    $source = (string)file_get_contents(base_path('app/Admin/ServiceAdmin.php'));
    check('Er wordt niets geüpload, gekopieerd of verwijderd: geen bestandsfuncties in de koppelcode', !preg_match('/\b(move_uploaded_file|file_put_contents|copy|unlink|rename|imagewebp|imagecreate\w*)\s*\(/', $source));

    // =============================================================== 2. highlightfoto 4 (homepage-selectie)
    echo "\n2. Homepage-selectie (highlightfoto 4)\n";
    $main = Database::connection();
    Content::useConnection($main);
    $cats = [];
    foreach (['architectuur-industrie' => 'Architectuur', 'mensen-aan-het-werk' => 'Mensen', 'luchtfotografie' => 'Lucht', 'vrij-werk' => 'Vrij'] as $slug => $title) {
        $main->exec('INSERT INTO categories (sort_order) VALUES (' . (count($cats) + 1) . ')');
        $cid = (int)$main->lastInsertId();
        foreach (['nl', 'en'] as $lang) {
            $main->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)')->execute([$cid, $lang, $title, $slug]);
        }
        $cats[$slug] = $cid;
    }
    $photoIds = [];
    $n = 0;
    foreach (['architectuur-industrie' => 3, 'mensen-aan-het-werk' => 2, 'luchtfotografie' => 2, 'vrij-werk' => 3] as $slug => $count) {
        for ($i = 1; $i <= $count; $i++) {
            $n++;
            $variants = json_encode([['w' => 640, 'f' => 'sel-' . $n . '-640.webp'], ['w' => 1280, 'f' => 'sel-' . $n . '-1280.webp']]);
            $main->prepare('INSERT INTO photos (file_key, width, height, variants) VALUES (?, 1600, 1067, ?)')->execute(['sel-' . $n, $variants]);
            $pid = (int)$main->lastInsertId();
            $photoIds[$slug][] = $pid;
            $main->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute([$pid, $cats[$slug], $i]);
        }
    }
    $ids = static fn(array $selection): array => array_map(static fn(array $p): mixed => $p['id'], $selection);
    // Ronde 2: de homepage toont alleen de handmatig gekozen foto's (settings home.photo.1 tot en met 4), los van de categorieen.
    $setHome = static function (PDO $pdo, array $map): void {
        $pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'home.photo.%'");
        foreach ($map as $position => $photo) {
            $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')->execute(['home.photo.' . $position, (string)$photo]);
        }
    };
    check('Zonder keuze: geen foto\'s, ook al bestaan er categorieen met foto\'s (geen automatische selectie meer)', Portfolio::selection('nl', 4) === []);

    $setHome($main, [1 => $photoIds['vrij-werk'][2], 2 => $photoIds['architectuur-industrie'][0], 3 => $photoIds['luchtfotografie'][0], 4 => $photoIds['mensen-aan-het-werk'][0]]);
    $selection = Portfolio::selection('nl', 4);
    check('De selectie volgt de gekozen posities, onafhankelijk van de categorieen', $ids($selection) === [$photoIds['vrij-werk'][2], $photoIds['architectuur-industrie'][0], $photoIds['luchtfotografie'][0], $photoIds['mensen-aan-het-werk'][0]]);
    $homeHtml = $show('home', 'nl');
    preg_match('#<ul class="bento bento--selection">(.*?)</ul>#s', $homeHtml, $m);
    $tiles = $m[1] ?? '';
    $firstFile = (string)$main->query('SELECT file_key FROM photos WHERE id = ' . $photoIds['vrij-werk'][2])->fetchColumn();
    check('De homepage toont vier foto\'s, geen placeholder, en tegel 1 is de gekozen foto', substr_count($tiles, '<li class="bento__item') === 4 && substr_count($tiles, '<img') === 4 && !str_contains($tiles, 'photo__ph') && strpos($tiles, '/media/photos/' . $firstFile . '-1280.webp') < 400);

    // Een lege categorie (zoals Vrij werk) heeft geen invloed meer.
    $main->exec('DELETE FROM photo_category WHERE category_id = ' . $cats['vrij-werk']);
    check('Een lege categorie heeft geen invloed op de homepagefoto\'s', $ids(Portfolio::selection('nl', 4)) === $ids($selection));
    foreach ($photoIds['vrij-werk'] as $i => $pid) {
        $main->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute([$pid, $cats['vrij-werk'], $i + 1]);
    }

    $main->prepare('UPDATE photos SET archived_at = \'2026-01-01 00:00:00\' WHERE id = ?')->execute([$photoIds['vrij-werk'][2]]);
    $selection = Portfolio::selection('nl', 4);
    check('Een gearchiveerde foto wordt overgeslagen: geen kapotte afbeelding en geen automatische aanvulling', count($selection) === 3 && !in_array($photoIds['vrij-werk'][2], $ids($selection), true));
    $main->exec('UPDATE photos SET archived_at = NULL');

    // =============================================================== 3. socialmedia-links
    echo "\n3. Socialmedia-links bij Contact\n";
    $pdo = $fresh();
    $contactNl = $show('contact', 'nl');
    check('Zonder ingevulde links toont de contactpagina geen socialmedia-blok en geen lege icoontjes', !str_contains($contactNl, 'class="social') && !str_contains($contactNl, 'Volg mijn werk') && !str_contains($show('home', 'nl'), 'class="social'));
    $socialUrl = static fn(string $lang): string => '/beheer/paginas/contact/' . $lang . '/sociale-media/';
    $ctl = new AdminController($pdo);
    $before = dump($pdo, 'SELECT * FROM settings');
    $r1 = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => Csrf::token(), 'social' => ['instagram' => 'https://www.instagram.com/hansvos']]);
    check('Zonder inloggen sturen opslaan en bekijken naar het inlogformulier en wijzigen niets', $r1['status'] === 302 && $r1['location'] === '/beheer/inloggen/' && $ctl->handle('GET', $socialUrl('nl'), [], [])['status'] === 302 && dump($pdo, 'SELECT * FROM settings') === $before);

    $ctl = $loggedIn($pdo);
    $editorHtml = (string)$ctl->handle('GET', '/beheer/paginas/contact/nl/', [], [])['body'];
    check('De Contact-editor toont het blok Socialmedia-links met twee velden (Instagram en YouTube, geen LinkedIn) en een eigen opslaanknop', str_contains($editorHtml, 'id="social-title"') && substr_count($editorHtml, 'name="social[') === 2 && !str_contains($editorHtml, 'linkedin') && str_contains($editorHtml, 'action="/beheer/paginas/contact/nl/sociale-media/"') && str_contains($editorHtml, 'Links opslaan'));
    check('Het blok staat ook in de Engelse editor, maar niet bij andere pagina\'s', str_contains((string)$ctl->handle('GET', '/beheer/paginas/contact/en/', [], [])['body'], 'id="social-title"') && !str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'id="social-title"') && !str_contains((string)$ctl->handle('GET', '/beheer/paginas/home/nl/', [], [])['body'], 'name="social['));
    check('Het tekstformulier van Contact bevat het socialmedia-formulier niet (geen geneste formulieren)', (static function () use ($editorHtml): bool {
        $start = strpos($editorHtml, 'action="/beheer/paginas/contact/nl/"');
        $end = strpos($editorHtml, '</form>', (int)$start);
        $social = strpos($editorHtml, 'id="social-title"');
        return $start !== false && $end !== false && $social !== false && !str_contains(substr($editorHtml, (int)$start, $end - $start), 'name="social[') && substr_count($editorHtml, '<form') === substr_count($editorHtml, '</form>') && ($social < $start || $social > $end);
    })());

    $before = dump($pdo, 'SELECT * FROM settings');
    $good1 = ['instagram' => 'https://www.instagram.com/hansvos'];
    $noToken = $ctl->handle('POST', $socialUrl('nl'), [], ['social' => $good1]);
    $wrong = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => 'verkeerd', 'social' => $good1]);
    $array = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => [Csrf::token()], 'social' => $good1]);
    check('Opslaan zonder (of met een verkeerd) CSRF-token wordt geweigerd (403), niets opgeslagen', $noToken['status'] === 403 && $wrong['status'] === 403 && $array['status'] === 403 && dump($pdo, 'SELECT * FROM settings') === $before);
    check('GET op de opslaan-route stuurt terug naar de editor en een onbekende taal geeft 404', $ctl->handle('GET', $socialUrl('nl'), [], [])['status'] === 303 && $ctl->handle('POST', $socialUrl('xx'), [], ['_csrf' => Csrf::token(), 'social' => $good1])['status'] === 404 && $ctl->handle('POST', '/beheer/paginas/about/nl/sociale-media/', [], ['_csrf' => Csrf::token(), 'social' => $good1])['status'] === 404);

    $invalid = [
        'javascript' => 'javascript:alert(1)', 'http' => 'http://www.instagram.com/hansvos', 'zonder schema' => 'instagram.com/hansvos',
        'alleen schema' => 'https://', 'spatie' => 'https://www.instagram.com/hans vos', 'regeleinde' => "https://www.instagram.com/x\nSet-Cookie: a=b",
        'data' => 'data:text/html;base64,AAAA', 'ftp' => 'ftp://example.com/x', 'te lang' => 'https://example.com/' . str_repeat('a', 300), 'array' => ['https://x.nl'],
    ];
    $rejected = true;
    $detail = '';
    foreach ($invalid as $label => $value) {
        $r = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => Csrf::token(), 'social' => ['youtube' => 'https://www.youtube.com/@hansvos', 'instagram' => $value]]);
        $ok = $r['status'] === 422 && dump($pdo, 'SELECT * FROM settings') === $before && str_contains((string)$r['body'], 'field-error');
        if (!$ok) {
            $rejected = false;
            $detail .= ' ' . $label . '=' . $r['status'];
        }
    }
    check('Ongeldige links (geen https, geen host, spaties, stuurtekens, te lang, arrays) worden geweigerd met een melding; ook de geldige link ernaast wordt dan niet opgeslagen' . $detail, $rejected);

    $r = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => Csrf::token(), 'social' => ['youtube' => '  https://www.youtube.com/@hansvos  ', 'instagram' => 'https://www.instagram.com/hansvos/', 'linkedin' => '']]);
    check('Geldige links opslaan werkt (303), met witruimte weggehaald en een leeg veld als "geen link"', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'social.%'") === 2 && (string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'social.youtube'")->fetchColumn() === 'https://www.youtube.com/@hansvos' && scalar($pdo, "SELECT COUNT(*) FROM settings WHERE setting_key = 'social.linkedin'") === 0);
    check('Opslaan raakt alleen de tabel settings (geen paginateksten, diensten of foto\'s)', scalar($pdo, 'SELECT COUNT(*) FROM settings') === 2);
    foreach (['nl', 'en'] as $lang) {
        $html = $show('contact', $lang);
        preg_match('#<ul class="social social--dark">(.*?)</ul>#s', $html, $m);
        $block = $m[1] ?? '';
        check('Contactpagina (' . strtoupper($lang) . ') toont precies de ingevulde links, aanklikbaar, met naam voor schermlezers; LinkedIn ontbreekt', substr_count($block, '<a ') === 2 && str_contains($block, 'href="https://www.youtube.com/@hansvos"') && str_contains($block, 'href="https://www.instagram.com/hansvos/"') && str_contains($block, 'aria-label="YouTube"') && str_contains($block, 'aria-label="Instagram"') && !str_contains($block, 'LinkedIn') && str_contains($block, 'rel="noopener"'));
    }
    $footer = $show('home', 'nl');
    preg_match('#<ul class="social" aria-label="[^"]*">(.*?)</ul>#s', $footer, $m);
    check('De footer gebruikt dezelfde links (en dus ook alleen de ingevulde)', substr_count($m[1] ?? '', '<a ') === 2 && str_contains($m[1] ?? '', 'https://www.instagram.com/hansvos/') && !str_contains($m[1] ?? '', 'LinkedIn') && !str_contains($m[1] ?? '', 'social__pending'));
    $editorHtml = (string)$ctl->handle('GET', '/beheer/paginas/contact/en/', [], [])['body'];
    check('De editor toont de opgeslagen waarden (voor beide talen gelijk)', str_contains($editorHtml, 'value="https://www.instagram.com/hansvos/"') && str_contains($editorHtml, 'value="https://www.youtube.com/@hansvos"'));

    $r = $ctl->handle('POST', $socialUrl('en'), [], ['_csrf' => Csrf::token(), 'social' => ['youtube' => 'https://www.youtube.com/@hansvos', 'instagram' => 'https://www.instagram.com/hansvos/', 'linkedin' => '']]);
    check('Ongewijzigd opslaan meldt dat er niets te wijzigen was', $r['status'] === 303 && (string)Session::pull('flash_page', '') === 'Er waren geen wijzigingen om op te slaan.');
    $r = $ctl->handle('POST', $socialUrl('en'), [], ['_csrf' => Csrf::token(), 'social' => ['youtube' => '', 'instagram' => 'https://www.instagram.com/hansvos/', 'linkedin' => 'https://www.linkedin.com/in/hansvos']]);
    $html = $show('contact', 'nl');
    check('Een link wissen en een andere toevoegen (via de Engelse editor) werkt direct, ook voor de Nederlandse pagina', $r['status'] === 303 && !str_contains($html, 'youtube.com') && str_contains($html, 'href="https://www.instagram.com/hansvos/"') && !str_contains($html, 'linkedin') && !str_contains($html, 'LinkedIn'));
    $r = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => Csrf::token(), 'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => '']]);
    $html = $show('contact', 'nl');
    check('Alles wissen haalt het hele socialmedia-blok van de contactpagina weg', $r['status'] === 303 && !str_contains($html, 'class="social') && !str_contains($html, 'Volg mijn werk'));

    $quote = 'https://example.com/a?x=1&y="><script>alert(1)</script>';
    $r = $ctl->handle('POST', $socialUrl('nl'), [], ['_csrf' => Csrf::token(), 'social' => ['youtube' => $quote]]);
    $stored = (string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'social.youtube'")->fetchColumn();
    $html = $show('contact', 'nl');
    check('Een adres met speciale tekens wordt nooit als HTML uitgevoerd (geweigerd, of volledig ge-escaped)', !str_contains($html, '<script>alert(1)') && ($r['status'] === 422 || !str_contains($html, '"><script')) && ($stored === '' || $r['status'] === 303));

    // Terugval op de configuratie voor het CMS er was, en voorrang van een bewust gewiste waarde.
    $pdo = $fresh();
    Config::merge(['social' => ['youtube' => 'https://www.youtube.com/@uitconfig', 'instagram' => 'http://onveilig.example', 'linkedin' => '']]);
    Social::reset();
    $html = $show('contact', 'nl');
    check('Zonder CMS-waarde geldt de configuratie zoals voorheen (alleen https), zodat bestaande sites niets verliezen', str_contains($html, 'href="https://www.youtube.com/@uitconfig"') && !str_contains($html, 'onveilig.example'));
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('social.youtube', '')")->execute();
    Social::reset();
    check('Een in het CMS bewust gewiste link wint van de configuratie', !str_contains($show('contact', 'nl'), 'youtube.com'));
    $nodb = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
    Content::useConnection($nodb);
    Social::reset();
    check('Zonder tabel settings valt de website terug op de configuratie en geeft geen fout', str_contains($show('contact', 'nl'), 'href="https://www.youtube.com/@uitconfig"'));
    Content::useConnection($pdo);
    Config::merge(['social' => ['youtube' => '', 'instagram' => '', 'linkedin' => '']]);
    Social::reset();
} finally {
    rrmdir($work);
}

echo "\n";
if ($failures > 0) {
    echo $failures . ' van ' . $total . " controles mislukt.\n";
    exit(1);
}
echo 'Alles in orde (' . $total . " controles).\n";
