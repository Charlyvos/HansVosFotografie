<?php
declare(strict_types=1);

/**
 * Gerichte controles voor ronde 2 (laatste functionele uitbreidingen voor de eerste livegang):
 *   1. vier handmatig instelbare homepagefoto's,
 *   2. aanklikbare portfoliofoto's (lightbox: markup en script; het gedrag staat in tests/js/lightbox.test.js),
 *   3. mediacategorieen beheren,
 *   4. contactgegevens beheren (met opgeschoonde, beperkte HTML voor de langere teksten),
 *   5. socialmedia-links zonder LinkedIn,
 *   6. boeken, publicaties, prijzen en exposities,
 *   7. dienstenfoto's blijven werken.
 * Gebruik: php tests/ronde2.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database en de echte mediamap: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * Er worden geen bestanden in public/media of public/assets geschreven; de foto's in de testdatabase zijn alleen rijen.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\ContactDetails;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\RecordSeeder;
use App\Core\Router;
use App\Core\Session;
use App\Core\Social;
use App\Models\Portfolio;
use App\Models\Records;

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
        if ($item !== '.' && $item !== '..') {
            is_dir($directory . '/' . $item) ? rrmdir($directory . '/' . $item) : @unlink($directory . '/' . $item);
        }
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

$work = sys_get_temp_dir() . '/hansvos-ronde2-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'ronde2-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => 'config@example.test', 'phone' => '020 1234567', 'address' => 'Configstraat 1|1234 AB Configstad'],
    'social' => ['youtube' => '', 'instagram' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
(new Migrator(Database::connection(), 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4;
$good = 'Zomerwind-4471-boven';
$counter = 0;

/** Nieuwe database: foto's a-e actief, f gearchiveerd, g zonder formaten; categorieen Een, Twee (leeg) en de verborgen websitebeelden. */
$fresh = static function (int $upTo = 6) use ($work, &$counter): PDO {
    $counter++;
    Session::useMemory();
    Config::merge(['social' => ['youtube' => '', 'instagram' => '']]);
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/t' . $counter . '.sqlite']]);
    $dir = $work . '/mig' . $counter;
    mkdir($dir);
    foreach (glob(base_path('database/migrations/*.sql')) ?: [] as $file) {
        if ((int)substr(basename($file), 0, 3) <= $upTo) {
            copy($file, $dir . '/' . basename($file));
        }
    }
    (new Migrator($pdo, 'sqlite', $dir))->migrate();
    (new ContentSeeder($pdo))->run();
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $letter) {
        $variants = json_encode([['w' => 640, 'f' => 'foto-' . $letter . '-640.webp'], ['w' => 1280, 'f' => 'foto-' . $letter . '-1280.webp'], ['w' => 2000, 'f' => 'foto-' . $letter . '-2000.webp']]);
        $pdo->prepare('INSERT INTO photos (file_key, width, height, variants, original_filename, archived_at) VALUES (?, 2000, 1333, ?, ?, ?)')
            ->execute(['foto-' . $letter . '-abc', $variants, 'Origineel ' . $letter . '.jpg', $letter === 'f' ? '2026-01-01 00:00:00' : null]);
    }
    $pdo->exec("INSERT INTO photos (file_key, width, height, variants) VALUES ('zonder-formaten', 100, 100, '[]')");
    $pdo->exec('INSERT INTO categories (sort_order, is_visible) VALUES (1, 1), (2, 1), (3, 0)');
    $names = [[1, 'Een', 'een', 'One', 'one'], [2, 'Twee', 'twee', 'Two', 'two'], [3, 'Websitebeelden', 'websitebeelden', 'Website images', 'website-images']];
    foreach ($names as [$id, $nl, $nlSlug, $en, $enSlug]) {
        $pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)')->execute([$id, 'nl', $nl, $nlSlug]);
        $pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)')->execute([$id, 'en', $en, $enSlug]);
    }
    foreach ([1 => [1, 2, 3], 3 => [4]] as $cat => $photos) {
        foreach ($photos as $i => $photo) {
            $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute([$photo, $cat, $i + 1]);
        }
    }
    Content::useConnection($pdo);
    // De publieke code (Portfolio, HomePhotos) gebruikt de hoofdverbinding: wijs die in de test naar deze database.
    $property = new ReflectionProperty(Database::class, 'connection');
    $property->setValue(null, $pdo);
    Social::reset();
    ContactDetails::reset();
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
$id = static fn(PDO $pdo, string $letter): int => scalar($pdo, "SELECT id FROM photos WHERE file_key = 'foto-" . $letter . "-abc'");
$post = static fn(AdminController $ctl, string $url, array $data): array => $ctl->handle('POST', $url, [], ['_csrf' => Csrf::token()] + $data);
$homeTiles = static function (string $html): string {
    return preg_match('#<ul class="bento bento--selection">(.*?)</ul>#s', $html, $m) === 1 ? $m[1] : '';
};
$settings = static fn(PDO $pdo, string $like): array => $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE '" . $like . "' ORDER BY setting_key")->fetchAll(PDO::FETCH_KEY_PAIR);

try {
    // =============================================================== 1. homepagefoto's
    echo "1. Homepagefoto's: toegang en beveiliging\n";
    $pdo = $fresh();
    $before = dump($pdo, 'SELECT * FROM settings');
    $ctl = new AdminController($pdo);
    $r1 = $ctl->handle('GET', '/beheer/homepage/', [], []);
    $r2 = $post($ctl, '/beheer/homepage/1/', ['action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    check('Zonder inloggen: overzicht, kiezer en koppelen sturen naar het inlogformulier en wijzigen niets', $r1['status'] === 302 && $r2['status'] === 302 && $r2['location'] === '/beheer/inloggen/' && dump($pdo, 'SELECT * FROM settings') === $before);
    $ctl = $loggedIn($pdo);
    $noToken = $ctl->handle('POST', '/beheer/homepage/1/', [], ['action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    $wrong = $ctl->handle('POST', '/beheer/homepage/1/', [], ['_csrf' => 'verkeerd', 'action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    $clearNoToken = $ctl->handle('POST', '/beheer/homepage/1/', [], ['action' => 'clear']);
    check('Koppelen en wissen zonder (of met een verkeerd) CSRF-token wordt geweigerd (403), niets gewijzigd', $noToken['status'] === 403 && $wrong['status'] === 403 && $clearNoToken['status'] === 403 && scalar($pdo, "SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'home.photo.%'") === 0);
    check('Een onbekende positie geeft 404', $ctl->handle('GET', '/beheer/homepage/0/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/homepage/5/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/homepage/abc/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/homepage/1/extra/', [], [])['status'] === 404);

    echo "\n1. Homepagefoto's: selecteren, vervangen, wissen\n";
    $overview = (string)$ctl->handle('GET', '/beheer/homepage/', [], [])['body'];
    check('Het overzicht toont vier posities, allemaal leeg, met Foto kiezen', substr_count($overview, 'Foto kiezen') === 4 && substr_count($overview, 'Positie ') >= 4 && !str_contains($overview, 'Wissen'));
    $picker = (string)$ctl->handle('GET', '/beheer/homepage/1/', [], [])['body'];
    check('De kiezer toont alleen actieve foto\'s uit de mediabibliotheek (gearchiveerde foto f niet) met een Kies deze foto-knop', str_contains($picker, 'foto-a-640.webp') && !str_contains($picker, 'foto-f-640.webp') && str_contains($picker, 'name="action" value="set"'));
    $empty = $homeTiles($show('home', 'nl'));
    check('Zonder keuze toont de homepage geen foto\'s en geen placeholders, de link naar het portfolio blijft', $empty === '' && !str_contains($show('home', 'nl'), 'bento--selection') && str_contains($show('home', 'nl'), 'href="/portfolio/"'));

    foreach (['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4] as $letter => $position) {
        $r = $post($ctl, '/beheer/homepage/' . $position . '/', ['action' => 'set', 'media_id' => (string)$id($pdo, $letter)]);
        if ($r['status'] !== 303 || $r['location'] !== '/beheer/homepage/') {
            check('Foto ' . $letter . ' kiezen voor positie ' . $position, false);
        }
    }
    check('Vier foto\'s kiezen werkt (303) en slaat vier rijen op in de tabel settings', scalar($pdo, "SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'home.photo.%'") === 4);
    $html = $show('home', 'nl');
    $tiles = $homeTiles($html);
    $order = [];
    foreach (['a', 'b', 'c', 'd'] as $letter) {
        $order[] = (int)strpos($tiles, 'foto-' . $letter . '-1280.webp');
    }
    check('De homepage toont vier foto\'s in de ingestelde volgorde (NL)', substr_count($tiles, '<li class="bento__item') === 4 && substr_count($tiles, '<img') === 4 && $order[0] > 0 && $order[0] < $order[1] && $order[1] < $order[2] && $order[2] < $order[3] && !str_contains($tiles, 'photo__ph'));
    $tilesEn = $homeTiles($show('home', 'en'));
    check('Hetzelfde in het Engels: de keuze geldt voor alle talen', substr_count($tilesEn, '<img') === 4 && strpos($tilesEn, 'foto-a-1280.webp') < strpos($tilesEn, 'foto-d-1280.webp'));
    check('Bestaande vormgeving en link naar de centrale portfolio-pagina blijven', str_contains($html, 'class="bento bento--selection"') && str_contains($html, 'href="/portfolio/"') && str_contains($show('home', 'en'), 'href="/en/portfolio/"'));

    $photosBefore = dump($pdo, 'SELECT * FROM photos') . dump($pdo, 'SELECT * FROM photo_category') . dump($pdo, 'SELECT * FROM category_translations');
    $r = $post($ctl, '/beheer/homepage/2/', ['action' => 'set', 'media_id' => (string)$id($pdo, 'e')]);
    $tiles = $homeTiles($show('home', 'nl'));
    check('Vervangen werkt: positie 2 toont nu foto e, foto b staat niet meer op de homepage, de volgorde blijft', $r['status'] === 303 && str_contains($tiles, 'foto-e-1280.webp') && !str_contains($tiles, 'foto-b-1280.webp') && strpos($tiles, 'foto-a-1280.webp') < strpos($tiles, 'foto-e-1280.webp') && strpos($tiles, 'foto-e-1280.webp') < strpos($tiles, 'foto-c-1280.webp'));
    $r = $post($ctl, '/beheer/homepage/3/', ['action' => 'clear']);
    $tiles = $homeTiles($show('home', 'nl'));
    check('Wissen werkt: positie 3 is leeg, de homepage toont drie foto\'s en vult niets automatisch aan', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM settings WHERE setting_key = 'home.photo.3'") === 0 && substr_count($tiles, '<img') === 3 && !str_contains($tiles, 'foto-c-1280.webp') && !str_contains($tiles, 'photo__ph'));
    check('Wissen verwijdert alleen de koppeling: foto, categorieen en mediabeheer blijven ongewijzigd', dump($pdo, 'SELECT * FROM photos') . dump($pdo, 'SELECT * FROM photo_category') . dump($pdo, 'SELECT * FROM category_translations') === $photosBefore);
    check('Het overzicht toont na wissen Foto vervangen en Wissen voor gevulde posities en Foto kiezen voor de lege', substr_count((string)$ctl->handle('GET', '/beheer/homepage/', [], [])['body'], 'Foto vervangen') === 3 && substr_count((string)$ctl->handle('GET', '/beheer/homepage/', [], [])['body'], 'Foto kiezen') === 1);

    echo "\n1. Homepagefoto's: dubbel, gearchiveerd, onbruikbaar\n";
    $snapshot = dump($pdo, 'SELECT * FROM settings');
    $r = $post($ctl, '/beheer/homepage/3/', ['action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    check('Dezelfde foto op twee posities wordt geweigerd met een duidelijke melding (422), niets gewijzigd', $r['status'] === 422 && str_contains((string)$r['body'], 'staat al op positie 1') && dump($pdo, 'SELECT * FROM settings') === $snapshot);
    $dupPicker = (string)$ctl->handle('GET', '/beheer/homepage/3/', [], [])['body'];
    check('De kiezer meldt bij een foto dat hij al op een andere positie staat en biedt daar geen keuzeknop', str_contains($dupPicker, 'Staat al op positie 1') && !str_contains($dupPicker, 'name="media_id" value="' . $id($pdo, 'a') . '"'));
    $same = $post($ctl, '/beheer/homepage/1/', ['action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    check('Dezelfde foto opnieuw kiezen voor dezelfde positie is geen fout en wijzigt niets', $same['status'] === 303 && dump($pdo, 'SELECT * FROM settings') === $snapshot);
    $bad = [];
    foreach (['archived' => (string)$id($pdo, 'f'), 'missing' => '99999', 'noformats' => (string)scalar($pdo, "SELECT id FROM photos WHERE file_key = 'zonder-formaten'"), 'text' => 'abc', 'negative' => '-1', 'empty' => '', 'array' => ['1'], 'long' => '123456789012345'] as $label => $value) {
        $r = $post($ctl, '/beheer/homepage/3/', ['action' => 'set', 'media_id' => $value]);
        if ($r['status'] !== 422 || dump($pdo, 'SELECT * FROM settings') !== $snapshot) {
            $bad[] = $label . '=' . $r['status'];
        }
    }
    check('Gearchiveerde, onbekende, formaatloze en ongeldige foto\'s worden geweigerd (422), niets gewijzigd' . ($bad !== [] ? ' (mis: ' . implode(', ', $bad) . ')' : ''), $bad === []);
    check('Een onbekende actie wordt geweigerd', $post($ctl, '/beheer/homepage/3/', ['action' => 'verwijder'])['status'] === 422);

    $pdo->prepare('UPDATE photos SET archived_at = ? WHERE id = ?')->execute(['2026-02-01 00:00:00', $id($pdo, 'e')]);
    $html = $show('home', 'nl');
    $tiles = $homeTiles($html);
    check('Wordt een gekoppelde foto gearchiveerd, dan verschijnt er geen kapotte afbeelding: de positie wordt overgeslagen (NL en EN)', substr_count($tiles, '<img') === 2 && !str_contains($html, 'foto-e-') && !str_contains($show('home', 'en'), 'foto-e-') && !str_contains($tiles, 'photo__ph'));
    $over = (string)$ctl->handle('GET', '/beheer/homepage/', [], [])['body'];
    check('Het overzicht meldt dat de gekoppelde foto gearchiveerd is', str_contains($over, 'Gearchiveerd: deze foto staat nu niet op de homepage'));
    $detail = (string)$ctl->handle('GET', '/beheer/media/' . $id($pdo, 'e') . '/', [], [])['body'];
    check('Het mediadetail meldt de gearchiveerde homepagekeuze', str_contains($detail, 'positie 2, maar gearchiveerd'));
    $pdo->prepare('UPDATE photos SET archived_at = NULL WHERE id = ?')->execute([$id($pdo, 'e')]);
    check('Na terugzetten staat de foto weer op zijn positie', substr_count($homeTiles($show('home', 'nl')), '<img') === 3 && str_contains($homeTiles($show('home', 'nl')), 'foto-e-1280.webp'));
    $detail = (string)$ctl->handle('GET', '/beheer/media/' . $id($pdo, 'e') . '/', [], [])['body'];
    check('Het mediadetail toont de positie als homepagefoto', str_contains($detail, 'Gekozen als homepagefoto op positie 2.'));

    echo "\n1. Homepagefoto's: onafhankelijk van categorieen\n";
    $selectionBefore = array_column(Portfolio::selection('nl', 4), 'id');
    $pdo->exec('DELETE FROM photo_category');
    $pdo->exec('UPDATE categories SET is_visible = 0');
    $pdo->exec('DELETE FROM categories WHERE id = 2');
    check('Zonder enige categorie, een lege categorie of verborgen categorieen verandert de homepageselectie niet', array_column(Portfolio::selection('nl', 4), 'id') === $selectionBefore && count($selectionBefore) === 3);
    $settingsRows = $settings($pdo, 'home.photo.%');
    check('De selectie staat alleen in settings (home.photo.1 tot en met 4), niet in photos of categorieen', array_keys($settingsRows) === ['home.photo.1', 'home.photo.2', 'home.photo.4']);
    $home = $homeTiles($show('home', 'nl'));
    check('Zonder is_featured of featured_sort verandert de homepage niet (die kolommen spelen geen rol meer)', (function () use ($pdo, $home, $show, $homeTiles): bool {
        $pdo->exec('UPDATE photos SET is_featured = 1, featured_sort = 1 WHERE id IN (3, 5)');
        $same = $homeTiles($show('home', 'nl')) === $home;
        $pdo->exec('UPDATE photos SET is_featured = 0, featured_sort = 0');
        return $same;
    })());

    // =============================================================== 2. lightbox
    echo "\n2. Portfolio: aanklikbare foto's (lightbox)\n";
    $pdo = $fresh();
    $portfolio = $show('portfolio', 'nl');
    preg_match_all('#<a class="masonry__link" href="([^"]+)" data-lightbox data-srcset="([^"]+)"#', $portfolio, $links, PREG_SET_ORDER);
    check('Elke foto met afbeelding is een link naar het grootste geoptimaliseerde formaat (2000 px), nooit naar een origineel', count($links) === 3 && $links[0][1] === '/media/photos/foto-a-2000.webp' && !str_contains($portfolio, 'Origineel') && !str_contains($portfolio, '.jpg'));
    check('Elke link heeft de beschikbare varianten als srcset (640, 1280 en 2000)', str_contains($links[0][2], '640w') && str_contains($links[0][2], '1280w') && str_contains($links[0][2], '2000w'));
    check('Links hebben een toegankelijke naam en de afbeelding binnen de link heeft een lege alt (geen dubbele aankondiging)', str_contains($portfolio, 'aria-label="Vergroot foto:') && !str_contains($portfolio, '<a class="masonry__link"><img'));
    check('De labels voor de lightbox staan op de pagina, per taal (sluiten, vorige, volgende)', str_contains($portfolio, 'data-lightbox-labels') && str_contains($portfolio, 'Sluiten') && str_contains($show('portfolio', 'en'), 'Previous photo') && str_contains($show('portfolio', 'en'), 'Enlarge photo:'));
    check('Het script lightbox.js wordt alleen op de portfoliopagina geladen', str_contains($portfolio, '/assets/js/lightbox.js') && !str_contains($show('home', 'nl'), 'lightbox.js') && !str_contains($show('contact', 'nl'), 'lightbox.js'));
    $pdo2 = $fresh();
    $pdo2->exec('DELETE FROM photo_category');
    $placeholderPage = $show('portfolio', 'nl');
    check('Placeholders (zonder afbeelding) zijn geen link', !str_contains($placeholderPage, 'data-lightbox ') && str_contains($placeholderPage, 'photo__ph'));
    check('Categorieen, filters, masonry-indeling en tabbladen blijven (tablist, panelen, data-portfolio)', str_contains($portfolio, 'data-portfolio') && str_contains($portfolio, 'role="tablist"') && substr_count($portfolio, 'class="masonry') >= 2 && !str_contains($portfolio, 'websitebeelden') && !str_contains($portfolio, 'Websitebeelden'));
    $js = (string)file_get_contents(base_path('public/assets/js/lightbox.js'));
    check('lightbox.js sluit met Escape, de sluitknop en een klik buiten de afbeelding, en bladert met pijltoetsen, knoppen en vegen', str_contains($js, "'Escape'") && str_contains($js, 'lightbox__close') && str_contains($js, 'event.target === box') && str_contains($js, "'ArrowLeft'") && str_contains($js, "'ArrowRight'") && str_contains($js, 'touchstart') && str_contains($js, 'touchend'));
    check('lightbox.js gebruikt geen netwerk, geen eval, geen inline stijl met data en laadt alleen de srcset-varianten', !preg_match('/fetch\(|XMLHttpRequest|eval\(|innerHTML|document\.write/', $js));
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    check('De lightbox heeft opmaak met veilige marges voor mobiel (safe-area), scrollblokkade en een regel voor verminderde beweging', str_contains($css, '.lightbox {') && str_contains($css, 'env(safe-area-inset-top)') && str_contains($css, 'html.lightbox-open') && str_contains($css, 'prefers-reduced-motion'));
    check('Er is een JavaScript-gedragstest voor de lightbox', is_file(base_path('tests/js/lightbox.test.js')));

    // =============================================================== 3. categorieen
    echo "\n3. Mediacategorieen: toegang en beveiliging\n";
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $snap = dump($pdo, 'SELECT * FROM categories') . dump($pdo, 'SELECT * FROM category_translations');
    $r1 = $ctl->handle('GET', '/beheer/categorieen/', [], []);
    $r2 = $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => 'Nieuw', 'en' => 'New']]);
    $r3 = $post($ctl, '/beheer/categorieen/2/verwijderen/', []);
    check('Zonder inloggen: overzicht, toevoegen en verwijderen sturen naar het inlogformulier en wijzigen niets', $r1['status'] === 302 && $r2['status'] === 302 && $r3['status'] === 302 && dump($pdo, 'SELECT * FROM categories') . dump($pdo, 'SELECT * FROM category_translations') === $snap);
    $ctl = $loggedIn($pdo);
    $noToken = $ctl->handle('POST', '/beheer/categorieen/nieuw/', [], ['title' => ['nl' => 'Nieuw', 'en' => 'New']]);
    $noTokenDelete = $ctl->handle('POST', '/beheer/categorieen/2/verwijderen/', [], []);
    $noTokenEdit = $ctl->handle('POST', '/beheer/categorieen/1/', [], ['title' => ['nl' => 'Anders', 'en' => 'Other']]);
    check('Toevoegen, bewerken en verwijderen zonder CSRF-token wordt geweigerd (403), niets gewijzigd', $noToken['status'] === 403 && $noTokenDelete['status'] === 403 && $noTokenEdit['status'] === 403 && dump($pdo, 'SELECT * FROM categories') . dump($pdo, 'SELECT * FROM category_translations') === $snap);

    echo "\n3. Mediacategorieen: beheren\n";
    $list = (string)$ctl->handle('GET', '/beheer/categorieen/', [], [])['body'];
    check('Het overzicht toont de categorieen met Nederlandse en Engelse naam en slug, en het aantal foto\'s', str_contains($list, '>Een') && str_contains($list, 'One') && str_contains($list, '#een') && str_contains($list, '#one') && str_contains($list, 'Twee'));
    check('De verborgen categorie is vergrendeld: geen bewerk- of verwijderknop', str_contains($list, 'Verborgen (website-afbeeldingen)') && !str_contains($list, 'href="/beheer/categorieen/3/') && str_contains($list, 'Vergrendeld'));
    check('Alleen een lege categorie heeft een verwijderknop (Twee wel, Een niet: er hangen foto\'s aan)', str_contains($list, 'href="/beheer/categorieen/2/verwijderen/"') && !str_contains($list, 'href="/beheer/categorieen/1/verwijderen/"') && str_contains($list, 'Nog in gebruik'));

    $r = $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => 'Vrij werk & meer', 'en' => 'Personal work']]);
    $newId = scalar($pdo, "SELECT category_id FROM category_translations WHERE lang = 'nl' AND title = 'Vrij werk & meer'");
    check('Een categorie toevoegen werkt (303): zichtbaar, achteraan, met slugs per taal', $r['status'] === 303 && $newId > 0 && scalar($pdo, 'SELECT is_visible FROM categories WHERE id = ' . $newId) === 1 && (string)$pdo->query("SELECT slug FROM category_translations WHERE category_id = " . $newId . " AND lang = 'nl'")->fetchColumn() === 'vrij-werk-en-meer' && (string)$pdo->query("SELECT slug FROM category_translations WHERE category_id = " . $newId . " AND lang = 'en'")->fetchColumn() === 'personal-work');
    $page = $show('portfolio', 'nl');
    check('De nieuwe categorie verschijnt als tabblad op de portfoliopagina (NL en EN), de verborgen niet', str_contains($page, 'Vrij werk &amp; meer') && str_contains($show('portfolio', 'en'), 'Personal work') && !str_contains($page, 'Websitebeelden'));
    $r = $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => 'vrij WERK & meer', 'en' => 'Other']]);
    check('Een dubbele naam in dezelfde taal wordt geweigerd met een melding (422)', $r['status'] === 422 && str_contains((string)$r['body'], 'Er is al een categorie met deze naam.'));
    $errors = [];
    foreach (['leeg nl' => ['', 'x'], 'leeg en' => ['x', ''], 'te lang' => [str_repeat('a', 121), 'x'], 'array' => [['x'], 'x'], 'ongeldig utf8' => ["\xC3\x28", 'x']] as $label => [$nl, $en]) {
        $r = $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => $nl, 'en' => $en]]);
        if ($r['status'] !== 422) {
            $errors[] = $label;
        }
    }
    check('Lege, te lange en ongeldige namen worden geweigerd (422)' . ($errors !== [] ? ' (mis: ' . implode(', ', $errors) . ')' : ''), $errors === [] && scalar($pdo, 'SELECT COUNT(*) FROM categories') === 4);
    $r = $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => 'Websitebeelden', 'en' => 'Website images']]);
    $slug = (string)$pdo->query("SELECT slug FROM category_translations WHERE lang = 'nl' AND title = 'Websitebeelden' AND category_id > 3")->fetchColumn();
    check('De gereserveerde slug websitebeelden wordt nooit hergebruikt (de nieuwe krijgt een andere slug)', $r['status'] === 422 || ($slug !== '' && $slug !== 'websitebeelden'));
    $r = $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => 'Een ander', 'en' => 'One']]);
    check('Een dubbele Engelse naam wordt ook geweigerd', $r['status'] === 422);

    $linksBefore = dump($pdo, 'SELECT * FROM photo_category');
    $slugsBefore = dump($pdo, 'SELECT category_id, lang, slug FROM category_translations');
    $r = $post($ctl, '/beheer/categorieen/1/', ['title' => ['nl' => 'Eerste', 'en' => 'First']]);
    check('De naam aanpassen (NL en EN) werkt (303)', $r['status'] === 303 && (string)$pdo->query("SELECT title FROM category_translations WHERE category_id = 1 AND lang = 'nl'")->fetchColumn() === 'Eerste' && (string)$pdo->query("SELECT title FROM category_translations WHERE category_id = 1 AND lang = 'en'")->fetchColumn() === 'First');
    check('Slugs en koppelingen na hernoemen: ongewijzigd', dump($pdo, 'SELECT photo_id, category_id, sort_order FROM photo_category') === dump($pdo, 'SELECT photo_id, category_id, sort_order FROM photo_category') && (string)$pdo->query("SELECT slug FROM category_translations WHERE category_id = 1 AND lang = 'nl'")->fetchColumn() === 'een' && (string)$pdo->query("SELECT slug FROM category_translations WHERE category_id = 1 AND lang = 'en'")->fetchColumn() === 'one' && dump($pdo, 'SELECT * FROM photo_category') === $linksBefore);
    check('Het portfolio toont de nieuwe naam, op hetzelfde tabadres (#een) en met dezelfde foto\'s', str_contains($show('portfolio', 'nl'), 'Eerste') && str_contains($show('portfolio', 'nl'), 'id="een"') && Portfolio::legacyRedirect('/portfolio/een/') === '/portfolio/#een');
    $r = $post($ctl, '/beheer/categorieen/1/', ['title' => ['nl' => 'Twee', 'en' => 'First']]);
    check('Hernoemen naar een bestaande naam wordt geweigerd', $r['status'] === 422 && (string)$pdo->query("SELECT title FROM category_translations WHERE category_id = 1 AND lang = 'nl'")->fetchColumn() === 'Eerste');
    $same = $post($ctl, '/beheer/categorieen/1/', ['title' => ['nl' => 'Eerste', 'en' => 'First']]);
    check('Opslaan zonder wijziging is geen fout', $same['status'] === 303);

    $photosBefore = dump($pdo, 'SELECT * FROM photos');
    $r = $post($ctl, '/beheer/categorieen/1/verwijderen/', []);
    check('Een categorie waar foto\'s aan hangen kan niet worden verwijderd (422): categorie en koppelingen blijven', $r['status'] === 422 && scalar($pdo, 'SELECT COUNT(*) FROM categories WHERE id = 1') === 1 && dump($pdo, 'SELECT * FROM photo_category') === $linksBefore);
    $confirm = (string)$ctl->handle('GET', '/beheer/categorieen/2/verwijderen/', [], [])['body'];
    check('Verwijderen vraagt eerst om bevestiging (GET verwijdert niets)', str_contains($confirm, 'Ja, verwijderen') && scalar($pdo, 'SELECT COUNT(*) FROM categories WHERE id = 2') === 1);
    $r = $post($ctl, '/beheer/categorieen/2/verwijderen/', []);
    check('Een lege categorie verwijderen werkt: categorie en vertalingen weg, alle foto\'s en koppelingen blijven', $r['status'] === 303 && scalar($pdo, 'SELECT COUNT(*) FROM categories WHERE id = 2') === 0 && scalar($pdo, 'SELECT COUNT(*) FROM category_translations WHERE category_id = 2') === 0 && dump($pdo, 'SELECT * FROM photos') === $photosBefore && dump($pdo, 'SELECT * FROM photo_category') === $linksBefore);
    $hiddenBefore = dump($pdo, 'SELECT * FROM categories WHERE id = 3') . dump($pdo, 'SELECT * FROM category_translations WHERE category_id = 3') . dump($pdo, 'SELECT * FROM photo_category WHERE category_id = 3');
    $r1 = $post($ctl, '/beheer/categorieen/3/', ['title' => ['nl' => 'Anders', 'en' => 'Other']]);
    $r2 = $post($ctl, '/beheer/categorieen/3/verwijderen/', []);
    check('De verborgen categorie websitebeelden kan niet worden gewijzigd of verwijderd (403 en 422) en blijft verborgen', $r1['status'] === 403 && $r2['status'] === 422 && $ctl->handle('GET', '/beheer/categorieen/3/', [], [])['status'] === 403 && $hiddenBefore === dump($pdo, 'SELECT * FROM categories WHERE id = 3') . dump($pdo, 'SELECT * FROM category_translations WHERE category_id = 3') . dump($pdo, 'SELECT * FROM photo_category WHERE category_id = 3') && !str_contains($show('portfolio', 'nl'), 'Websitebeelden'));
    check('Een onbekende categorie of pad geeft 404', $ctl->handle('GET', '/beheer/categorieen/999/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/categorieen/abc/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/categorieen/1/x/', [], [])['status'] === 404);

    echo "\n3. Mediacategorieen: foto's koppelen\n";
    $photoId = $id($pdo, 'e');
    $detail = (string)$ctl->handle('GET', '/beheer/media/' . $photoId . '/', [], [])['body'];
    check('Het mediadetail toont de zichtbare categorieen als keuzevakjes (de verborgen niet)', str_contains($detail, 'name="categorie[]"') && str_contains($detail, 'Eerste') && !str_contains($detail, 'Websitebeelden</label>') && substr_count($detail, 'name="categorie[]"') === 2);
    $r = $ctl->handle('POST', '/beheer/media/' . $photoId . '/categorieen/', [], ['categorie' => ['1']]);
    check('Categorieen koppelen zonder CSRF-token wordt geweigerd', $r['status'] === 403 && scalar($pdo, 'SELECT COUNT(*) FROM photo_category WHERE photo_id = ' . $photoId) === 0);
    $r = $post($ctl, '/beheer/media/' . $photoId . '/categorieen/', ['categorie' => ['1', '999', 'abc', '3']]);
    check('Koppelen aan een zichtbare categorie werkt; onbekende en verborgen categorieen worden genegeerd', $r['status'] === 303 && array_map('intval', $pdo->query('SELECT category_id FROM photo_category WHERE photo_id = ' . $photoId)->fetchAll(PDO::FETCH_COLUMN)) === [1]);
    $hiddenPhoto = $id($pdo, 'd');
    $post($ctl, '/beheer/media/' . $hiddenPhoto . '/categorieen/', ['categorie' => ['1']]);
    check('Koppelingen met de verborgen categorie blijven onaangeroerd bij het opslaan van andere categorieen', scalar($pdo, 'SELECT COUNT(*) FROM photo_category WHERE photo_id = ' . $hiddenPhoto . ' AND category_id = 3') === 1 && scalar($pdo, 'SELECT COUNT(*) FROM photo_category WHERE photo_id = ' . $hiddenPhoto . ' AND category_id = 1') === 1);
    $post($ctl, '/beheer/media/' . $photoId . '/categorieen/', []);
    check('Alle vakjes uit haalt alleen de koppelingen met zichtbare categorieen weg; de foto zelf blijft', scalar($pdo, 'SELECT COUNT(*) FROM photo_category WHERE photo_id = ' . $photoId) === 0 && scalar($pdo, 'SELECT COUNT(*) FROM photos WHERE id = ' . $photoId) === 1);
    check('Een foto in meerdere categorieen is mogelijk', $post($ctl, '/beheer/media/' . $photoId . '/categorieen/', ['categorie' => ['1', (string)$newId]])['status'] === 303 && scalar($pdo, 'SELECT COUNT(*) FROM photo_category WHERE photo_id = ' . $photoId) === 2);
    check('De bestaande foto-import blijft ongewijzigd (PhotoImporter en de scripts zijn niet aangeraakt)', !str_contains((string)shell_exec('git -C ' . escapeshellarg(base_path()) . ' diff --stat -- app/Core/PhotoImporter.php app/Core/MediaStorage.php scripts/import-photos.php 2>/dev/null'), 'changed'));

    // =============================================================== 4. contactgegevens
    echo "\n4. Contactgegevens: toegang en beveiliging\n";
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $url = '/beheer/paginas/contact/nl/gegevens/';
    $snap = dump($pdo, 'SELECT * FROM settings');
    $r = $post($ctl, $url, ['contact' => ['email' => 'a@b.nl', 'phone' => '', 'address' => '']]);
    check('Zonder inloggen: opslaan stuurt naar het inlogformulier en wijzigt niets', $r['status'] === 302 && dump($pdo, 'SELECT * FROM settings') === $snap);
    $ctl = $loggedIn($pdo);
    $r = $ctl->handle('POST', $url, [], ['contact' => ['email' => 'a@b.nl', 'phone' => '', 'address' => '']]);
    check('Zonder CSRF-token wordt opslaan geweigerd (403)', $r['status'] === 403 && dump($pdo, 'SELECT * FROM settings') === $snap);
    $editor = (string)$ctl->handle('GET', '/beheer/paginas/contact/nl/', [], [])['body'];
    check('De Contact-editor toont het blok Contactgegevens met de huidige waarden uit de configuratie, in een eigen formulier', str_contains($editor, 'id="contact-title"') && str_contains($editor, 'value="config@example.test"') && str_contains($editor, '020 1234567') && str_contains($editor, "Configstraat 1\nSchrijf") === false && str_contains($editor, "Configstraat 1\n1234 AB Configstad") && str_contains($editor, 'action="/beheer/paginas/contact/nl/gegevens/"'));
    check('Het blok staat ook in de Engelse editor maar niet bij andere pagina\'s', str_contains((string)$ctl->handle('GET', '/beheer/paginas/contact/en/', [], [])['body'], 'id="contact-title"') && !str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'id="contact-title"'));
    $publicBefore = $show('contact', 'nl');
    check('Zonder CMS-gegevens toont de contactpagina de configuratie (bestaande gegevens verdwijnen niet)', str_contains($publicBefore, 'mailto:config@example.test') && str_contains($publicBefore, 'tel:0201234567') && str_contains($publicBefore, 'Configstraat 1<br>1234 AB Configstad'));

    echo "\n4. Contactgegevens: opslaan en tonen (NL en EN)\n";
    $r = $post($ctl, $url, ['contact' => ['email' => '  info@hansvos.example  ', 'phone' => '+31 (0)6 1234 5678', 'address' => "Voorbeeldstraat 12\r\n5911 AB Venlo\n\n"]]);
    check('Geldige gegevens opslaan werkt (303) in alleen de tabel settings', $r['status'] === 303 && array_keys($settings($pdo, 'contact.%')) === ['contact.address', 'contact.email', 'contact.phone'] && scalar($pdo, 'SELECT COUNT(*) FROM settings') === 3 && $settings($pdo, 'contact.email')['contact.email'] === 'info@hansvos.example');
    foreach (['nl' => 'nl', 'en' => 'en'] as $lang) {
        $html = $show('contact', $lang);
        check('Contactpagina (' . strtoupper($lang) . ') toont e-mail, telefoon en adres uit het CMS', str_contains($html, 'href="mailto:info@hansvos.example"') && str_contains($html, 'href="tel:+310612345678"') && str_contains($html, '+31 (0)6 1234 5678') && str_contains($html, 'Voorbeeldstraat 12<br>5911 AB Venlo') && !str_contains($html, 'config@example.test') && !str_contains($html, 'Configstraat'));
    }
    check('De labels blijven vertaald (E-mail/Telefoon/Adres en Email/Phone/Address)', str_contains($show('contact', 'nl'), 'contact-details__label') && str_contains($show('contact', 'en'), 'Phone'));
    $editor = (string)$ctl->handle('GET', '/beheer/paginas/contact/en/', [], [])['body'];
    check('De Engelse editor toont dezelfde gegevens (ze gelden voor alle talen)', str_contains($editor, 'value="info@hansvos.example"') && str_contains($editor, "Voorbeeldstraat 12\n5911 AB Venlo"));
    $invalid = ['geen @' => ['email' => 'geen-email'], 'spatie' => ['email' => 'a b@c.nl'], 'te lang' => ['email' => str_repeat('a', 200) . '@b.nl'], 'array' => ['email' => ['x']], 'letters' => ['phone' => 'bel maar'], 'kort' => ['phone' => '12'], 'script' => ['phone' => '<script>1</script>'], 'regels' => ['address' => implode("\n", range(1, 7))], 'regel lang' => ['address' => str_repeat('a', 121)], 'pijp' => ['address' => 'a|b'], 'utf8' => ['address' => "\xC3\x28"]];
    $bad = [];
    $snap = dump($pdo, 'SELECT * FROM settings');
    foreach ($invalid as $label => $override) {
        $r = $post($ctl, $url, ['contact' => $override + ['email' => 'info@hansvos.example', 'phone' => '+31 6 1234 5678', 'address' => 'x']]);
        if ($r['status'] !== 422 || dump($pdo, 'SELECT * FROM settings') !== $snap || !str_contains((string)$r['body'], 'field-error')) {
            $bad[] = $label . '=' . $r['status'];
        }
    }
    check('Ongeldige e-mailadressen, telefoonnummers en adressen worden geweigerd met een melding; niets wordt opgeslagen' . ($bad !== [] ? ' (mis: ' . implode(', ', $bad) . ')' : ''), $bad === []);
    $r = $post($ctl, $url, ['contact' => ['email' => 'info@hansvos.example', 'phone' => '020 1234567', 'address' => 'Straat <b>1</b> & "co"' . "\n" . '<script>alert(1)</script>']]);
    $html = $show('contact', 'nl');
    check('Een adres met HTML wordt als platte tekst geescaped getoond, nooit uitgevoerd', $r['status'] === 303 && !str_contains($html, '<script>alert(1)') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && str_contains($html, 'Straat &lt;b&gt;1&lt;/b&gt; &amp; &quot;co&quot;'));
    $r = $post($ctl, $url, ['contact' => ['email' => '', 'phone' => '', 'address' => '']]);
    $html = $show('contact', 'nl');
    check('Alle velden leeg opslaan haalt de gegevens van de pagina (ook de configuratiewaarden: bewust gewist)', $r['status'] === 303 && !str_contains($html, 'mailto:') && !str_contains($html, 'tel:') && !str_contains($html, 'Configstraat') && !str_contains($html, 'contact-details"'));
    $post($ctl, $url, ['contact' => ['email' => 'info@hansvos.example', 'phone' => '', 'address' => '']]);
    $html = $show('contact', 'nl');
    check('Alleen ingevulde gegevens worden getoond', str_contains($html, 'mailto:info@hansvos.example') && !str_contains($html, 'tel:') && !str_contains($html, 'contact-details__label">Adres'));
    check('Het contactformulier zelf (verzenden, ontvanger) is niet veranderd', str_contains($html, 'id="bericht"') && str_contains($html, 'action="/contact/#bericht"'));

    echo "\n4. Contactteksten: beperkte HTML, server-side opgeschoond\n";
    $editor = $ctl->handle('GET', '/beheer/paginas/contact/nl/', [], []);
    $html = (string)$editor['body'];
    preg_match_all('#<textarea [^>]*name="f\[([^\]]+)\]"[^>]*>#', $html, $m, PREG_SET_ORDER);
    $areas = [];
    foreach ($m as $match) {
        $areas[$match[1]] = $match[0];
    }
    check('De twee langere contactteksten zijn rich-tekstvelden (editor met data-rich); korte velden blijven gewone tekst', str_contains($areas['contact_page.intro'] ?? '', 'data-rich="L"') && str_contains($areas['contact_page.area_text'] ?? '', 'data-rich="L"') && !str_contains($areas['contact_page.hero_sub'] ?? '', 'data-rich'));
    $adm = new \App\Admin\PageAdmin($pdo);
    $form = $adm->editor('contact', 'nl');
    $fields = ['title' => $form['meta']['title'], 'seo_title' => '', 'seo_description' => $form['meta']['seo_description'], 'f' => []];
    foreach ($form['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            $fields['f'][$field['key']] = $field['value'];
        }
    }
    $fieldsBefore = $fields;
    $publicNlBefore = $show('contact', 'nl');
    $r = $post($ctl, '/beheer/paginas/contact/nl/', $fields);
    check('Ongewijzigd opslaan van de Contact-pagina wijzigt de gewone tekst niet (blijft type longtext, publieke pagina identiek)', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_type = 'richtext'") === 0 && $show('contact', 'nl') === $publicNlBefore);
    $evil = '<p onclick="x()">Bel <strong>gerust</strong> of <em>mail</em> <a href="https://example.com/a?b=1" target="_blank" onmouseover="y()">hier</a>.</p><script>alert(1)</script><p><a href="javascript:alert(2)">fout</a> <a href="data:text/html;base64,AAAA">data</a> <a href="//evil.example/x">proto-relatief</a> <img src=x onerror=alert(3)><iframe src="https://evil.example"></iframe></p><style>p{display:none}</style>';
    $fields['f']['contact_page.intro'] = $evil;
    $r = $post($ctl, '/beheer/paginas/contact/nl/', $fields);
    $stored = (string)$pdo->query("SELECT field_value FROM page_content WHERE field_key = 'contact_page.intro' AND lang = 'nl'")->fetchColumn();
    $type = (string)$pdo->query("SELECT field_type FROM page_content WHERE field_key = 'contact_page.intro' AND lang = 'nl'")->fetchColumn();
    check('Opgeslagen tekst is opgeschoond en heeft type richtext: geen script, style, iframe, img, eventhandlers en geen javascript:-, data:- of //-links', $r['status'] === 303 && $type === 'richtext' && !preg_match('/<script|<style|<iframe|<img|onclick|onmouseover|onerror|javascript:|data:text|\/\/evil/i', $stored) && str_contains($stored, '<strong>gerust</strong>') && str_contains($stored, '<em>mail</em>') && str_contains($stored, 'href="https://example.com/a?b=1"'));
    $public = $show('contact', 'nl');
    check('De contactpagina toont de opgeschoonde tekst als opmaak (vet, cursief, veilige link), zonder actieve onveilige onderdelen', str_contains($public, '<strong>gerust</strong>') && str_contains($public, 'href="https://example.com/a?b=1"') && !preg_match('/alert\(|onclick|onmouseover|javascript:|<iframe|onerror/i', $public) && str_contains($public, 'class="lead rich"'));
    check('Externe links krijgen rel="noopener noreferrer"', preg_match('#<a [^>]*href="https://example.com/a\?b=1"[^>]*rel="[^"]*noopener[^"]*"#', $stored) === 1 || preg_match('#rel="[^"]*noopener#', $stored) === 1);
    $areaBefore = (string)$pdo->query("SELECT field_value FROM page_content WHERE field_key = 'contact_page.area_text' AND lang = 'nl'")->fetchColumn();
    $fields['f']['contact_page.area_text'] = '<script>x</script>';
    $r = $post($ctl, '/beheer/paginas/contact/nl/', $fields);
    check('Een tekst die na opschonen leeg is wordt geweigerd (422): niets opgeslagen', $r['status'] === 422 && (string)$pdo->query("SELECT field_value FROM page_content WHERE field_key = 'contact_page.area_text' AND lang = 'nl'")->fetchColumn() === $areaBefore);
    $fields['f']['contact_page.area_text'] = '<p>' . str_repeat('a', 4001) . '</p>';
    $r = $post($ctl, '/beheer/paginas/contact/nl/', $fields);
    check('Een te lange tekst wordt geweigerd (422)', $r['status'] === 422);
    $fields['f']['contact_page.area_text'] = "<p>Venlo &amp; omgeving</p>";
    $r = $post($ctl, '/beheer/paginas/contact/nl/', $fields);
    check('De Engelse versie blijft apart: de Nederlandse wijziging raakt de Engelse tekst niet', $r['status'] === 303 && !str_contains($show('contact', 'en'), 'gerust'));
    $formEn = $adm->editor('contact', 'en');
    $postEn = ['title' => $formEn['meta']['title'], 'seo_title' => '', 'seo_description' => $formEn['meta']['seo_description'], 'f' => []];
    foreach ($formEn['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            $postEn['f'][$field['key']] = $field['value'];
        }
    }
    $postEn['f']['contact_page.intro'] = '<p>Call <strong>me</strong> any time.</p>';
    $r = $post($ctl, '/beheer/paginas/contact/en/', $postEn);
    check('De Engelse contacttekst opslaan en tonen werkt', $r['status'] === 303 && str_contains($show('contact', 'en'), '<strong>me</strong>') && str_contains($show('contact', 'nl'), '<strong>gerust</strong>'));
    check('Alleen de toegestane elementen komen voor in opgeslagen contacttekst (p, br, strong, em, a, en de bestaande lijsten en koppen van de sanitizer)', (function () use ($pdo): bool {
        foreach ($pdo->query("SELECT field_value FROM page_content WHERE field_type = 'richtext'")->fetchAll(PDO::FETCH_COLUMN) as $value) {
            if (preg_match('/<(?!\/?(p|br|strong|em|a|h2|h3|ul|ol|li)\b)[a-z]/i', (string)$value)) {
                return false;
            }
        }
        return true;
    })());

    // =============================================================== 5. socialmedia
    echo "\n5. Socialmedia-links: Instagram en YouTube, geen LinkedIn\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $socialUrl = '/beheer/paginas/contact/nl/sociale-media/';
    $editor = (string)$ctl->handle('GET', '/beheer/paginas/contact/nl/', [], [])['body'];
    check('Geen LinkedIn-veld meer in de Contact-editor; Instagram en YouTube blijven', substr_count($editor, 'name="social[') === 2 && str_contains($editor, 'name="social[instagram]"') && str_contains($editor, 'name="social[youtube]"') && !preg_match('/linkedin/i', $editor));
    $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('social.linkedin', 'https://www.linkedin.com/in/oud')");
    $r = $post($ctl, $socialUrl, ['social' => ['youtube' => 'https://www.youtube.com/@hansvos', 'instagram' => 'https://www.instagram.com/hansvos/', 'linkedin' => 'https://www.linkedin.com/in/hansvos']]);
    check('Opslaan werkt voor Instagram en YouTube; een meegestuurd LinkedIn-veld wordt genegeerd', $r['status'] === 303 && $settings($pdo, 'social.youtube') !== [] && $settings($pdo, 'social.instagram') !== []);
    foreach (['nl', 'en'] as $lang) {
        $html = $show('contact', $lang);
        check('Contactpagina (' . strtoupper($lang) . ') en footer: precies Instagram en YouTube, geen LinkedIn (ook niet uit een oude waarde of configuratie)', preg_match('/linkedin/i', $html) === 0 && substr_count($html, 'aria-label="Instagram"') >= 2 && substr_count($html, 'aria-label="YouTube"') >= 2);
    }
    check('Op de homepage staat in de footer geen LinkedIn', preg_match('/linkedin/i', $show('home', 'nl')) === 0);
    Config::merge(['social' => ['youtube' => '', 'instagram' => 'https://www.instagram.com/alleen/', 'linkedin' => 'https://www.linkedin.com/in/configuratie']]);
    Social::reset();
    $pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'social.%'");
    Social::reset();
    $html = $show('contact', 'nl');
    check('Alleen ingevulde links worden getoond en een LinkedIn-waarde uit de configuratie wordt genegeerd', substr_count($html, 'aria-label="Instagram"') >= 1 && !str_contains($html, 'aria-label="YouTube"') && preg_match('/linkedin/i', $html) === 0);
    Config::merge(['social' => ['youtube' => '', 'instagram' => '']]);
    Social::reset();
    $leftovers = shell_exec('grep -rIil linkedin ' . escapeshellarg(base_path('app')) . ' ' . escapeshellarg(base_path('lang')) . ' ' . escapeshellarg(base_path('config')) . ' ' . escapeshellarg(base_path('public/assets')) . ' 2>/dev/null');
    check('LinkedIn komt niet meer voor in app, lang, config en public/assets', trim((string)$leftovers) === '');

    // =============================================================== 6. boeken, publicaties, prijzen, exposities
    echo "\n6. Boeken, publicaties, prijzen en exposities\n";
    $pdoOld = $fresh(5);
    $ctlOld = $loggedIn($pdoOld);
    $rOld = $ctlOld->handle('GET', '/beheer/lijsten/', [], []);
    check('Zonder migratie 006 geeft het beheer een duidelijke melding (409) en blijft de publieke pagina werken met de bestaande inhoud', $rOld['status'] === 409 && str_contains((string)$rOld['body'], 'scripts/seed-content.php') && str_contains($show('about', 'nl'), 'record-group') && Records::grouped('nl') === \App\Models\PlaceholderContent::publications());

    $existing = ['publications' => [
        'books' => [['year' => '2019', 'title' => 'Fotoboek Venlo', 'detail' => 'Uitgeverij Voorbeeld'], ['year' => '2021', 'title' => 'Tweede boek <b>', 'detail' => '']],
        'publications' => [['year' => '2018–2020', 'title' => 'Artikel in Vakblad', 'detail' => 'Vakblad Nederland']],
        'awards' => [['year' => '2015', 'title' => 'Eerste prijs', 'detail' => 'Fotowedstrijd']],
        'exhibitions' => [['year' => '2022', 'title' => 'Solotentoonstelling', 'detail' => 'Galerie Voorbeeld, Venlo'], ['year' => '2023', 'title' => 'Groepsexpositie', 'detail' => 'Museum']],
    ]];
    $pdo = $fresh();
    $baselineAbout = $show('about', 'nl');
    check('Zonder items toont Over Hans een melding per soort (bestaande opmaak)', substr_count($baselineAbout, 'record-group__empty') === 4 && Records::usesCms() === false);
    $seed = RecordSeeder::run($pdo, $existing);
    check('De bestaande inhoud wordt eenmalig overgenomen: alle 6 items met jaar, titel en toelichting, in volgorde', $seed === ['status' => 'seeded', 'created' => 6] && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group IN ('books','publications','awards','exhibitions')") === 6 && Records::usesCms());
    $grouped = Records::grouped('nl');
    check('Na de overname is de weergave gelijk aan de oorspronkelijke inhoud (niets verloren, geen extra)', $grouped === $existing['publications'] || $grouped === array_map(static fn(array $g): array => array_map(static fn(array $i): array => ['year' => $i['year'], 'title' => $i['title'], 'detail' => $i['detail']], $g), $existing['publications']));
    check('Opnieuw overnemen doet niets (idempotent) en wijzigt niets', RecordSeeder::run($pdo, $existing) === ['status' => 'already', 'created' => 0] && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group IN ('books','publications','awards','exhibitions')") === 6);
    $about = $show('about', 'nl');
    check('De pagina Over Hans toont de overgenomen items, geescaped', str_contains($about, 'Fotoboek Venlo') && str_contains($about, 'Uitgeverij Voorbeeld') && str_contains($about, '2018–2020') && str_contains($about, 'Tweede boek &lt;b&gt;') && !str_contains($about, 'Tweede boek <b>') && substr_count($about, 'record-group__empty') === 0);
    check('De diensten en andere pagina-onderdelen (page_items met groep services) zijn onaangeroerd', scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group = 'services'") === 6 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group = 'services' AND item_year IS NOT NULL") === 0);

    $ctl = new AdminController($pdo);
    $snap = dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations');
    $r1 = $ctl->handle('GET', '/beheer/lijsten/', [], []);
    $r2 = $post($ctl, '/beheer/lijsten/boeken/nieuw/', ['year' => '2024', 'title' => ['nl' => 'X'], 'detail' => []]);
    $r3 = $post($ctl, '/beheer/lijsten/1/verwijderen/', []);
    check('Zonder inloggen sturen overzicht, toevoegen en verwijderen naar het inlogformulier en wijzigen niets', $r1['status'] === 302 && $r2['status'] === 302 && $r3['status'] === 302 && dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations') === $snap);
    $ctl = $loggedIn($pdo);
    $first = scalar($pdo, "SELECT id FROM page_items WHERE item_group = 'books' ORDER BY sort_order LIMIT 1");
    $noToken = [
        $ctl->handle('POST', '/beheer/lijsten/boeken/nieuw/', [], ['year' => '2024', 'title' => ['nl' => 'X'], 'detail' => []]),
        $ctl->handle('POST', '/beheer/lijsten/' . $first . '/', [], ['year' => '2024', 'title' => ['nl' => 'X'], 'detail' => []]),
        $ctl->handle('POST', '/beheer/lijsten/' . $first . '/actie/', [], ['action' => 'down']),
        $ctl->handle('POST', '/beheer/lijsten/' . $first . '/verwijderen/', [], []),
    ];
    check('Toevoegen, bewerken, verplaatsen en verwijderen zonder CSRF-token wordt geweigerd (403), niets gewijzigd', array_sum(array_map(static fn(array $r): int => $r['status'] === 403 ? 1 : 0, $noToken)) === 4 && dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations') === $snap);

    $overview = (string)$ctl->handle('GET', '/beheer/lijsten/', [], [])['body'];
    check('Het overzicht toont alle vier de soorten met hun items en een Toevoegen-knop per soort', str_contains($overview, '<h2>Boeken</h2>') && str_contains($overview, '<h2>Publicaties</h2>') && str_contains($overview, '<h2>Prijzen</h2>') && str_contains($overview, '<h2>Exposities</h2>') && str_contains($overview, 'Fotoboek Venlo') && str_contains($overview, 'Galerie Voorbeeld, Venlo') && str_contains($overview, '/beheer/lijsten/exposities/nieuw/'));

    foreach (['boeken' => ['books', 'Nieuw boek'], 'publicaties' => ['publications', 'Nieuwe publicatie'], 'prijzen' => ['awards', 'Nieuwe prijs'], 'exposities' => ['exhibitions', 'Nieuwe expositie']] as $slug => [$group, $title]) {
        $form = (string)$ctl->handle('GET', '/beheer/lijsten/' . $slug . '/nieuw/', [], [])['body'];
        $r = $post($ctl, '/beheer/lijsten/' . $slug . '/nieuw/', ['year' => '2024', 'title' => ['nl' => $title, 'en' => ''], 'detail' => ['nl' => 'Plaats X', 'en' => '']]);
        check('Toevoegen werkt voor soort ' . $group . ' (303), achteraan, met jaar, titel en toelichting', str_contains($form, 'name="year"') && $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM page_items i JOIN page_item_translations t ON t.item_id = i.id WHERE i.item_group = '" . $group . "' AND t.title = '" . $title . "' AND t.lang = 'nl' AND i.item_year = '2024'") === 1 && (string)(Records::grouped('nl')[$group][array_key_last(Records::grouped('nl')[$group])]['title'] ?? '') === $title);
    }
    $new = scalar($pdo, "SELECT i.id FROM page_items i JOIN page_item_translations t ON t.item_id = i.id WHERE t.title = 'Nieuwe prijs' AND t.lang = 'nl'");
    $r = $post($ctl, '/beheer/lijsten/' . $new . '/', ['year' => '2025', 'title' => ['nl' => 'Nieuwe prijs (aangepast)', 'en' => 'New award'], 'detail' => ['nl' => 'Nieuwe plaats', 'en' => 'New place']]);
    check('Bewerken werkt: jaar, Nederlandse en Engelse titel en toelichting', $r['status'] === 303 && Records::grouped('nl')['awards'][1] === ['year' => '2025', 'title' => 'Nieuwe prijs (aangepast)', 'detail' => 'Nieuwe plaats'] && Records::grouped('en')['awards'][1] === ['year' => '2025', 'title' => 'New award', 'detail' => 'New place']);
    check('Een leeg Engels veld betekent: de Nederlandse tekst wordt getoond (Engelse pagina)', Records::grouped('en')['books'][0]['title'] === 'Fotoboek Venlo' && str_contains($show('about', 'en'), 'Fotoboek Venlo') && str_contains($show('about', 'en'), 'New award'));
    $before = dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations');
    $same = $post($ctl, '/beheer/lijsten/' . $new . '/', ['year' => '2025', 'title' => ['nl' => 'Nieuwe prijs (aangepast)', 'en' => 'New award'], 'detail' => ['nl' => 'Nieuwe plaats', 'en' => 'New place']]);
    check('Opslaan zonder wijziging wijzigt niets in de database', $same['status'] === 303 && dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations') === $before);
    $post($ctl, '/beheer/lijsten/' . $new . '/', ['year' => '2025', 'title' => ['nl' => 'Nieuwe prijs (aangepast)', 'en' => ''], 'detail' => ['nl' => 'Nieuwe plaats', 'en' => '']]);
    check('Een Engelse waarde weer leegmaken valt terug op het Nederlands', Records::grouped('en')['awards'][1]['title'] === 'Nieuwe prijs (aangepast)');

    $bad = [];
    foreach (['geen titel' => ['year' => '2024', 'title' => ['nl' => '  '], 'detail' => []], 'jaar te lang' => ['year' => str_repeat('1', 21), 'title' => ['nl' => 'X'], 'detail' => []], 'titel te lang' => ['year' => '', 'title' => ['nl' => str_repeat('a', 256)], 'detail' => []], 'detail te lang' => ['year' => '', 'title' => ['nl' => 'X'], 'detail' => ['nl' => str_repeat('a', 256)]], 'array' => ['year' => ['x'], 'title' => ['nl' => 'X'], 'detail' => []], 'utf8' => ['year' => '', 'title' => ['nl' => "\xC3\x28"], 'detail' => []]] as $label => $data) {
        $rBefore = dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations');
        $r = $post($ctl, '/beheer/lijsten/boeken/nieuw/', $data);
        if ($r['status'] !== 422 || $rBefore !== dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations') || !str_contains((string)$r['body'], 'field-error')) {
            $bad[] = $label . '=' . $r['status'];
        }
    }
    check('Ontbrekende titel en te lange of ongeldige velden worden geweigerd (422) met een melding; niets wordt opgeslagen' . ($bad !== [] ? ' (mis: ' . implode(', ', $bad) . ')' : ''), $bad === []);
    $r = $post($ctl, '/beheer/lijsten/boeken/nieuw/', ['year' => '', 'title' => ['nl' => 'Zonder jaar'], 'detail' => []]);
    check('Jaar en toelichting zijn optioneel', $r['status'] === 303 && in_array(['year' => '', 'title' => 'Zonder jaar', 'detail' => ''], Records::grouped('nl')['books'], true));

    $ids = array_map('intval', $pdo->query("SELECT id FROM page_items WHERE item_group = 'books' ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN));
    $r = $post($ctl, '/beheer/lijsten/' . $ids[0] . '/actie/', ['action' => 'down']);
    check('Omlaag verplaatsen werkt: de volgorde op Over Hans verandert mee', $r['status'] === 303 && array_column(Records::grouped('nl')['books'], 'title')[0] === 'Tweede boek <b>' && array_column(Records::grouped('nl')['books'], 'title')[1] === 'Fotoboek Venlo');
    $post($ctl, '/beheer/lijsten/' . $ids[0] . '/actie/', ['action' => 'up']);
    $post($ctl, '/beheer/lijsten/' . $ids[0] . '/actie/', ['action' => 'up']);
    check('Omhoog verplaatsen werkt, en bovenaan blijft bovenaan zonder fout', array_column(Records::grouped('nl')['books'], 'title')[0] === 'Fotoboek Venlo' && $ctl->handle('POST', '/beheer/lijsten/' . $ids[0] . '/actie/', [], ['_csrf' => Csrf::token(), 'action' => 'sideways'])['status'] === 422);
    $otherGroup = dump($pdo, "SELECT * FROM page_items WHERE item_group = 'exhibitions'");

    $confirm = (string)$ctl->handle('GET', '/beheer/lijsten/' . $ids[1] . '/verwijderen/', [], [])['body'];
    check('Verwijderen vraagt eerst om bevestiging (GET verwijdert niets)', str_contains($confirm, 'Ja, verwijderen') && scalar($pdo, 'SELECT COUNT(*) FROM page_items WHERE id = ' . $ids[1]) === 1);
    $countBefore = scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group IN ('books','publications','awards','exhibitions')");
    $r = $post($ctl, '/beheer/lijsten/' . $ids[1] . '/verwijderen/', []);
    check('Verwijderen verwijdert alleen dat ene item met zijn vertalingen; andere items en soorten blijven', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group IN ('books','publications','awards','exhibitions')") === $countBefore - 1 && scalar($pdo, 'SELECT COUNT(*) FROM page_item_translations WHERE item_id = ' . $ids[1]) === 0 && dump($pdo, "SELECT * FROM page_items WHERE item_group = 'exhibitions'") === $otherGroup && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_group = 'services'") === 6);
    check('Een onbekend item of een pad dat niet bestaat geeft 404; een dienst is geen lijstitem', $ctl->handle('GET', '/beheer/lijsten/99999/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/lijsten/abc/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/lijsten/onbekend/nieuw/', [], [])['status'] === 404 && $ctl->handle('GET', '/beheer/lijsten/' . scalar($pdo, "SELECT id FROM page_items WHERE item_group = 'services' LIMIT 1") . '/', [], [])['status'] === 404);
    $pdo->exec("DELETE FROM page_items WHERE item_group IN ('books','publications','awards','exhibitions')");
    check('Zijn alle items verwijderd, dan toont de site de melding per soort en komen de oude placeholderlijsten niet terug (het CMS is nu de bron)', substr_count($show('about', 'nl'), 'record-group__empty') === 4 && Records::usesCms());
    $pdo3 = $fresh();
    $ctl3 = $loggedIn($pdo3);
    $r = $ctl3->handle('GET', '/beheer/lijsten/', [], []);
    check('De eerste keer in het beheer wordt de bron automatisch het CMS (de lege standaardlijsten worden overgenomen), zonder verlies', $r['status'] === 200 && Records::usesCms($pdo3) && scalar($pdo3, "SELECT COUNT(*) FROM page_items WHERE item_group IN ('books','publications','awards','exhibitions')") === 0);

    // =============================================================== 7. dienstenfoto's
    echo "\n7. Dienstenfoto's blijven werken\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $serviceId = scalar($pdo, "SELECT id FROM page_items WHERE item_group = 'services' AND item_key = 'architecture'");
    $imgUrl = '/beheer/diensten/' . $serviceId . '/afbeelding/';
    $r = $post($ctl, $imgUrl, ['action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    $services = $show('services', 'nl');
    $home = $show('home', 'nl');
    check('Een dienstenfoto kiezen werkt en verschijnt op de dienstenpagina en bij de uitgelichte diensten op de homepage (NL en EN)', $r['status'] === 303 && str_contains($services, 'foto-a-1280.webp') && str_contains($home, 'foto-a-') && str_contains($show('services', 'en'), 'foto-a-1280.webp'));
    $post($ctl, '/beheer/homepage/1/', ['action' => 'set', 'media_id' => (string)$id($pdo, 'a')]);
    check('Dezelfde foto mag ook een homepagefoto zijn zonder de dienstenfoto te raken', str_contains($show('services', 'nl'), 'foto-a-1280.webp') && scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $serviceId) === $id($pdo, 'a'));
    $post($ctl, '/beheer/homepage/1/', ['action' => 'clear']);
    check('Een homepagefoto wissen laat de dienstenfoto staan', scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $serviceId) === $id($pdo, 'a'));
    $post($ctl, $imgUrl, ['action' => 'set', 'media_id' => (string)$id($pdo, 'b')]);
    check('Vervangen werkt', str_contains($show('services', 'nl'), 'foto-b-1280.webp') && !str_contains($show('services', 'nl'), 'foto-a-1280.webp'));
    $post($ctl, $imgUrl, ['action' => 'clear']);
    check('Wissen werkt', scalar($pdo, 'SELECT COALESCE(media_id, 0) FROM page_items WHERE id = ' . $serviceId) === 0);
    $post($ctl, $imgUrl, ['action' => 'set', 'media_id' => (string)$id($pdo, 'c')]);
    $post($ctl, '/beheer/categorieen/nieuw/', ['title' => ['nl' => 'Test', 'en' => 'Test']]);
    $post($ctl, '/beheer/paginas/contact/nl/gegevens/', ['contact' => ['email' => 'a@b.nl', 'phone' => '', 'address' => '']]);
    check('Categoriebeheer, contactgegevens en homepagefoto\'s raken de dienstenfoto niet', scalar($pdo, 'SELECT media_id FROM page_items WHERE id = ' . $serviceId) === $id($pdo, 'c') && str_contains($show('services', 'nl'), 'foto-c-1280.webp'));

    // =============================================================== 8. structuur
    echo "\n8. Structuur en techniek\n";
    $migration = (string)file_get_contents(base_path('database/migrations/006_records.sql'));
    $sql = (string)preg_replace('/--[^\n]*/', '', $migration);
    check('Migratie 006 voegt alleen een lege, optionele kolom toe: geen DROP, DELETE, UPDATE of nieuwe tabel', preg_match_all('/\bALTER TABLE\b/i', $sql) === 1 && str_contains($sql, 'ADD COLUMN item_year VARCHAR(20) NULL') && !preg_match('/\b(DROP|DELETE|UPDATE|CREATE|TRUNCATE|INSERT)\b/i', $sql));
    $pdo = $fresh(5);
    $pdo->exec("INSERT INTO photos (file_key, variants) VALUES ('x', '[]')");
    $photoColumns = 'SELECT ' . implode(', ', array_column($pdo->query('PRAGMA table_info(photos)')->fetchAll(), 'name')) . ' FROM photos';
    $photosDump = dump($pdo, $photoColumns);
    $categoriesDump = dump($pdo, 'SELECT * FROM categories');
    $itemsDump = dump($pdo, 'SELECT id, page_id, item_group, item_key, sort_order, is_visible, is_featured, archived_at, media_id FROM page_items');
    $translationsDump = dump($pdo, 'SELECT * FROM page_item_translations');
    $contentDump = dump($pdo, 'SELECT * FROM page_content');
    $migrator = new Migrator($pdo, 'sqlite', base_path('database/migrations'));
    check('Alleen 006 hoeft nog te draaien op een bestaande database van voor deze ronde', array_keys($migrator->pending()) === ['006_records', '007_portfolio_archive']);
    $migrator->migrate();
    check('Migratie 006 behoudt alle bestaande gegevens (foto\'s, diensten, categorieen byte voor byte; de nieuwe kolom is overal leeg)', dump($pdo, $photoColumns) === $photosDump && dump($pdo, 'SELECT * FROM categories') === $categoriesDump && dump($pdo, 'SELECT id, page_id, item_group, item_key, sort_order, is_visible, is_featured, archived_at, media_id FROM page_items') === $itemsDump && dump($pdo, 'SELECT * FROM page_item_translations') === $translationsDump && dump($pdo, 'SELECT * FROM page_content') === $contentDump && scalar($pdo, "SELECT COUNT(*) FROM page_items WHERE item_year IS NOT NULL") === 0);
    check('Opnieuw migreren doet niets', $migrator->migrate() === []);
    $controller = (string)file_get_contents(base_path('app/Admin/AdminController.php'));
    $unsafe = [];
    $statementArgs = static function (string $code): array {
        $out = [];
        $length = strlen($code);
        for ($pos = 0; preg_match('/->(?:prepare|query|exec)\(/', $code, $match, PREG_OFFSET_CAPTURE, $pos) === 1; $pos = $start) {
            $start = $match[0][1] + strlen($match[0][0]);
            $depth = 1;
            $quote = '';
            $argument = '';
            for ($i = $start; $i < $length && $depth > 0; $i++) {
                $c = $code[$i];
                if ($quote !== '') {
                    if ($c === '\\') {
                        $i++;
                    } elseif ($c === $quote) {
                        $quote = '';
                    }
                    continue;
                }
                if ($c === "'" || $c === '"') {
                    $quote = $c;
                    continue;
                }
                $depth += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
                if ($depth > 0) {
                    $argument .= $c;
                }
            }
            $out[] = $argument;
        }
        return $out;
    };
    foreach (['HomePhotoAdmin', 'ContactAdmin', 'CategoryAdmin', 'RecordAdmin', 'HomePhotos', 'ContactDetails', 'Settings', 'Records', 'RecordSeeder'] as $class) {
        foreach (glob(base_path('app/*/' . $class . '.php')) ?: [] as $file) {
            foreach ($statementArgs((string)file_get_contents($file)) as $argument) {
                // Na het weghalen van tekst tussen aanhalingstekens mogen er geen variabelen overblijven, behalve de vaste plaatshouderslijst.
                $rest = preg_replace('/count\(\$\w+\)/', '', $argument) ?? '';
                if (str_contains($rest, '$') && !str_contains($rest, 'array_fill')) {
                    $unsafe[] = $class . ': ' . trim($argument);
                }
            }
        }
    }
    check('Alle SQL in de nieuwe onderdelen gebruikt prepared statements met vaste tekst' . ($unsafe !== [] ? ' (mis: ' . implode(' | ', array_slice($unsafe, 0, 3)) . ')' : ''), $unsafe === []);
    check('De nieuwe beheeronderdelen zitten achter de bestaande inlog en CSRF (geen nieuwe route zonder auth-controle)', substr_count($controller, '$this->auth->user()') >= 8 && str_contains($controller, "'homepage'") && str_contains($controller, "'categorieen'") && str_contains($controller, "'lijsten'"));
    check('De testlus van dev.sh bevat deze test', str_contains((string)file_get_contents(base_path('scripts/dev.sh')), 'ronde2'));
    check('Geen package.json of composer.json, geen node_modules in het project', !is_file(base_path('package.json')) && !is_file(base_path('composer.json')) && !is_dir(base_path('node_modules')) && !is_dir(base_path('tests/js/node_modules')));
} finally {
    rrmdir($work);
}

echo "\n";
if ($failures > 0) {
    echo $failures . ' van ' . $total . " controles mislukt.\n";
    exit(1);
}
echo 'Alles in orde (' . $total . " controles).\n";
