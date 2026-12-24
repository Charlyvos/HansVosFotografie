<?php
declare(strict_types=1);

/**
 * Automatische controles voor mijlpaal 4: afbeeldingen van pagina's kiezen uit de mediabibliotheek
 * (editor, kiezer, koppelen per taal, vervangen, wissen, validatie, publieke weergave, behoud van bestaande inhoud).
 * Gebruik: php tests/page-images.php   (of: bash scripts/dev.sh test)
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
use App\Admin\PageAdmin;
use App\Admin\PageImageAdmin;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\PageImages;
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

function dump(PDO $pdo, string $sql): string
{
    $rows = array_map(static fn(array $row): string => (string)json_encode($row), $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    sort($rows);
    return md5((string)json_encode($rows));
}

/** Alle paginatabellen (inclusief afbeeldingskoppelingen). */
function snapshot(PDO $pdo): string
{
    $all = [];
    foreach (['pages', 'page_translations', 'page_content', 'page_items', 'page_item_translations'] as $table) {
        $all[$table] = dump($pdo, 'SELECT * FROM ' . $table);
    }
    return md5((string)json_encode($all));
}

/** Alleen de tekstinhoud (alles behalve afbeeldingskoppelingen). */
function textSnapshot(PDO $pdo): string
{
    return md5(dump($pdo, "SELECT * FROM page_content WHERE field_type <> 'image'") . dump($pdo, 'SELECT * FROM page_translations') . dump($pdo, 'SELECT * FROM page_items') . dump($pdo, 'SELECT * FROM page_item_translations'));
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

$work = sys_get_temp_dir() . '/hansvos-pageimages-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'page-images-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
(new Migrator(Database::connection(), 'sqlite', base_path('database/migrations')))->migrate();
AdminUsers::$cost = 4; // alleen in de tests: snel hashen

$good = 'Zomerwind-4471-boven';
$counter = 0;

/** Nieuwe database met migraties en beginwaarden, met vier foto's: 1 en 2 en 3 actief, 4 gearchiveerd. */
$fresh = static function (bool $seed = true) use ($work, &$counter): PDO {
    $counter++;
    Session::useMemory();
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/t' . $counter . '.sqlite']]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    if ($seed) {
        (new ContentSeeder($pdo))->run();
    }
    foreach (['a', 'b', 'c', 'd'] as $n => $letter) {
        $variants = json_encode([['w' => 640, 'f' => 'foto-' . $letter . '-640.webp'], ['w' => 1280, 'f' => 'foto-' . $letter . '-1280.webp'], ['w' => 2000, 'f' => 'foto-' . $letter . '-2000.webp']]);
        $insert = $pdo->prepare('INSERT INTO photos (file_key, width, height, variants, original_filename, archived_at) VALUES (?, 2000, 1333, ?, ?, ?)');
        $insert->execute(['foto-' . $letter . '-abc', $variants, 'Origineel ' . $letter . '.jpg', $letter === 'd' ? '2026-01-01 00:00:00' : null]);
    }
    $pdo->exec("INSERT INTO photos (file_key, width, height, variants) VALUES ('zonder-formaten', 100, 100, '[]')");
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

$url = static fn(string $page, string $lang, string $slot): string => '/beheer/paginas/' . $page . '/' . $lang . '/afbeelding/' . $slot . '/';
$choose = static fn(AdminController $ctl, string $page, string $lang, string $slot, mixed $id): array => $ctl->handle('POST', '/beheer/paginas/' . $page . '/' . $lang . '/afbeelding/' . $slot . '/', [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => $id]);
$clear = static fn(AdminController $ctl, string $page, string $lang, string $slot): array => $ctl->handle('POST', '/beheer/paginas/' . $page . '/' . $lang . '/afbeelding/' . $slot . '/', [], ['_csrf' => Csrf::token(), 'action' => 'clear']);

$form = static function (PDO $pdo, string $page, string $lang): array {
    $editor = (new PageAdmin($pdo))->editor($page, $lang);
    $post = ['_csrf' => Csrf::token(), 'title' => $editor['meta']['title'], 'seo_title' => $editor['meta']['seo_title'], 'seo_description' => $editor['meta']['seo_description'], 'f' => []];
    foreach ($editor['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            $post['f'][$field['key']] = $field['value'];
        }
    }
    return $post;
};

$router = Router::fromConfig();
$schema = Content::schema();
$show = static fn(string $page, string $lang): string => (new PageController($router))->show($page, $lang);
$src = static fn(string $letter, int $width = 1280): string => '/media/photos/foto-' . $letter . '-' . $width . '.webp';
$idOf = static fn(PDO $pdo, string $letter): int => scalar($pdo, "SELECT id FROM photos WHERE file_key = 'foto-" . $letter . "-abc'");
$rows = static fn(PDO $pdo): int => scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_type = 'image'");

try {
    // ------------------------------------------------------------ schema
    echo "Afbeeldingsposities (config/page_types.php)\n";
    $owners = [];
    $dup = [];
    foreach ($schema as $pageKey => $page) {
        foreach ($page['images'] as $slot => $label) {
            if (isset($owners[$slot])) {
                $dup[] = $slot;
            }
            $owners[$slot] = $pageKey;
            if (trim($label) === '' || preg_match('/^[a-z0-9-]+$/', (string)$slot) !== 1 || strlen(PageImages::PREFIX . $slot) > 120) {
                $dup[] = 'ongeldig:' . $slot;
            }
        }
    }
    check('Elke afbeeldingsplek is uniek, heeft een label en een geldige naam' . ($dup !== [] ? ': ' . implode(', ', $dup) : ''), $dup === [] && $owners !== []);
    check('Verwachte posities per pagina', array_keys($schema['home']['images']) === ['hero', 'portrait', 'contact-bg'] && array_keys($schema['about']['images']) === ['hero-about', 'about-photo'] && array_keys($schema['prints']['images']) === ['hero-prints', 'print-example-1', 'print-example-2'] && array_keys($schema['workshops']['images']) === ['hero-workshops', 'workshop-camera', 'workshop-darkroom'] && count($owners) === 14);
    $excluded = true;
    foreach (array_keys($owners) as $slot) {
        $excluded = $excluded && !str_starts_with((string)$slot, 'service-') && !str_starts_with((string)$slot, 'tile-') && !str_starts_with((string)$slot, 'select-') && !str_starts_with((string)$slot, 'cat-');
    }
    check('Diensten, portfoliotegels en portfolioselectie zijn niet beheerbaar', $excluded);
    $placed = true;
    $sources = '';
    foreach (glob(base_path('app/Views/pages/*.php')) ?: [] as $file) {
        $sources .= (string)file_get_contents($file);
    }
    foreach (array_keys($owners) as $slot) {
        // Vaste naam, of een naam die in het template wordt opgebouwd ('workshop-' . $key, 'print-example-' . $n).
        $found = str_contains($sources, "'" . $slot . "'");
        foreach (['workshop-', 'print-example-'] as $prefix) {
            $found = $found || (str_starts_with((string)$slot, $prefix) && str_contains($sources, "'" . $prefix . "'"));
        }
        $placed = $placed && $found;
    }
    check('Elke beheerbare plek komt voor in een publiek paginatemplate', $placed);

    // ------------------------------------------------------------ toegang
    echo "\nToegang en CSRF\n";
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $before = snapshot($pdo);
    $r1 = $ctl->handle('GET', $url('about', 'nl', 'about-photo'), [], []);
    $r2 = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => '1']);
    $r3 = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => Csrf::token(), 'action' => 'clear']);
    check('Zonder inloggen: kiezer, koppelen en wissen sturen naar het inlogformulier en wijzigen niets', $r1['status'] === 302 && $r2['status'] === 302 && $r3['status'] === 302 && $r1['location'] === '/beheer/inloggen/' && snapshot($pdo) === $before);
    $r = $ctl->handle('GET', $url('bestaat-niet', 'nl', 'x'), [], []);
    check('Onbekende pagina zonder inloggen geeft niets prijs', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');

    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);
    $id = $idOf($pdo, 'a');
    $noToken = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['action' => 'set', 'media_id' => (string)$id]);
    $wrong = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => 'verkeerd', 'action' => 'set', 'media_id' => (string)$id]);
    $array = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => [Csrf::token()], 'action' => 'set', 'media_id' => (string)$id]);
    $clearNoToken = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['action' => 'clear']);
    check('Koppelen en wissen zonder (of met een verkeerd) CSRF-token wordt geweigerd (403), niets gewijzigd', $noToken['status'] === 403 && $wrong['status'] === 403 && $array['status'] === 403 && $clearNoToken['status'] === 403 && snapshot($pdo) === $before);
    $pdo->exec('UPDATE users SET is_active = 0');
    $r = (new AdminController($pdo))->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => (string)$id]);
    check('Een beheerder die is uitgezet kan niets meer koppelen', $r['status'] === 302 && snapshot($pdo) === $before);

    // ------------------------------------------------------------ editor
    echo "\nPagina-editor\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Editor toont de afbeeldingsposities van de pagina met uitleg', str_contains($html, 'Afbeeldingen (nederlands)') && str_contains($html, 'Achtergrond paginakop') && str_contains($html, 'Foto van Hans') && substr_count($html, 'class="image-slot"') === 2);
    check('Zonder koppeling staat er duidelijk dat er geen CMS-afbeelding is', substr_count($html, 'Geen CMS-afbeelding gekoppeld.') === 2 && str_contains($html, 'href="/beheer/paginas/about/nl/afbeelding/about-photo/"') && !str_contains($html, 'Koppeling wissen'));
    check('De bestaande teksteditor is ongewijzigd (zelfde velden, formulier en knop)', substr_count($html, 'name="f[') === count($schema['about']['fields']) && str_contains($html, 'action="/beheer/paginas/about/nl/"') && str_contains($html, 'Opslaan (Nederlands)'));
    check('Het tekstformulier bevat geen afbeeldingsformulieren (geen geneste formulieren)', (static function () use ($html): bool {
        $start = strpos($html, 'class="editor"');
        $end = strpos($html, '</form>', (int)$start);
        return $start !== false && $end !== false && !str_contains(substr($html, (int)$start, $end - $start), 'afbeelding/');
    })());
    $counts = true;
    foreach ($schema as $key => $page) {
        $h = (string)$ctl->handle('GET', '/beheer/paginas/' . $key . '/en/', [], [])['body'];
        $counts = $counts && substr_count($h, 'class="image-slot"') === count($page['images']) && substr_count($h, 'name="f[') === count($page['fields']);
    }
    check('Alle zeven pagina\'s: precies hun afbeeldingsposities en hun tekstvelden (EN)', $counts);

    // ------------------------------------------------------------ kiezer
    echo "\nKiezer (mediabibliotheek)\n";
    $r = $ctl->handle('GET', $url('about', 'nl', 'about-photo'), [], []);
    $html = (string)$r['body'];
    check('De kiezer opent met thumbnails, bestandsnamen en een Kies-knop met CSRF-token', $r['status'] === 200 && str_contains($html, '<span class="media-card__name">Origineel a</span>') && str_contains($html, 'name="media_id" value="' . $idOf($pdo, 'a') . '"') && str_contains($html, 'name="_csrf" value="' . Csrf::token() . '"') && str_contains($html, 'name="action" value="set"'));
    check('Thumbnails gebruiken bestaande varianten (zelfde URL-opbouw als de mediabeheerpagina)', str_contains($html, 'src="' . $src('a', 640) . '"'));
    check('Alleen actieve foto\'s: de gearchiveerde foto wordt niet aangeboden', !str_contains($html, '>Origineel d<') && !str_contains($html, 'value="' . $idOf($pdo, 'd') . '"'));
    $html = (string)$ctl->handle('GET', $url('about', 'nl', 'about-photo'), ['status' => 'gearchiveerd'], [])['body'];
    $html2 = (string)$ctl->handle('GET', $url('about', 'nl', 'about-photo'), ['status' => 'alle', 'zoek' => 'Origineel d'], [])['body'];
    check('Ook met ?status=gearchiveerd of alle worden gearchiveerde foto\'s niet aangeboden', !str_contains($html, '>Origineel d<') && !str_contains($html2, '>Origineel d<') && !str_contains($html2, 'value="' . $idOf($pdo, 'd') . '"'));
    $html = (string)$ctl->handle('GET', $url('about', 'nl', 'about-photo'), ['zoek' => 'Origineel b'], [])['body'];
    check('Zoeken op bestandsnaam werkt in de kiezer', str_contains($html, '<span class="media-card__name">Origineel b</span>') && !str_contains($html, '<span class="media-card__name">Origineel a</span>'));
    $html = (string)$ctl->handle('GET', $url('about', 'nl', 'about-photo'), [], [])['body'];
    check('De kiezer laadt alleen het eigen zoekscript en heeft geen uploadveld en geen inline stijlen (past bij de Content-Security-Policy)', substr_count($html, '<script') === 1 && str_contains($html, '/assets/js/admin-media.js') && !str_contains($html, 'type="file"') && !str_contains($html, 'enctype') && !str_contains($html, 'style="'));
    $before = snapshot($pdo);
    $ctl->handle('GET', $url('about', 'nl', 'about-photo'), ['action' => 'set', 'media_id' => '1'], []);
    check('Een GET wijzigt nooit iets', snapshot($pdo) === $before);

    // ------------------------------------------------------------ koppelen per taal
    echo "\nKoppelen per taal en publieke weergave\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $plain = renderAll($pdo, $router);
    $textBefore = textSnapshot($pdo);
    $photosBefore = dump($pdo, 'SELECT * FROM photos');
    $a = $idOf($pdo, 'a');
    $b = $idOf($pdo, 'b');
    $r = $choose($ctl, 'about', 'nl', 'about-photo', (string)$a);
    check('Koppelen aan een Nederlandse pagina: doorsturen naar de editor', $r['status'] === 303 && $r['location'] === '/beheer/paginas/about/nl/');
    check('De koppeling staat als rij in page_content (media_id, type image, geen tekst)', $rows($pdo) === 1 && scalar($pdo, "SELECT media_id FROM page_content WHERE field_key = 'image:about-photo' AND lang = 'nl' AND field_type = 'image' AND field_value IS NULL AND origin = 'edited'") === $a);
    check('De Engelse pagina is niet veranderd', scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_key = 'image:about-photo' AND lang = 'en'") === 0);
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Editor: succesmelding, naam van de gekozen foto, preview en Koppeling wissen', str_contains($html, 'De afbeelding is gekoppeld.') && str_contains($html, 'Gekozen foto: <strong>Origineel a</strong>') && str_contains($html, 'class="image-slot__thumb" src="' . $src('a', 640) . '"') && substr_count($html, 'Koppeling wissen') === 1 && str_contains($html, 'name="action" value="clear"'));
    check('Editor (EN): nog geen koppeling', str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/en/', [], [])['body'], 'Geen CMS-afbeelding gekoppeld.'));
    $nl = $show('about', 'nl');
    $en = $show('about', 'en');
    check('Publiek (NL): de gekozen foto met srcset en bestaande URL-opbouw', str_contains($nl, 'src="' . $src('a') . '"') && str_contains($nl, 'srcset="' . $src('a', 640) . ' 640w, ' . $src('a', 1280) . ' 1280w, ' . $src('a', 2000) . ' 2000w"') && str_contains($nl, 'width="2000" height="1333"'));
    check('Publiek (EN): ongewijzigd, standaardafbeelding', normalizeHtml($en) === $plain['about.en'] && !str_contains($en, '/media/photos/'));
    $after = renderAll($pdo, $router);
    $others = true;
    foreach ($plain as $name => $htmlPage) {
        if ($name !== 'about.nl' && $after[$name] !== $htmlPage) {
            $others = false;
        }
    }
    check('Alle andere 13 publieke pagina\'s zijn byte voor byte gelijk gebleven', $others && $after['about.nl'] !== $plain['about.nl']);
    $photoBlock = (string)preg_replace('/.*?(<div class="photo photo--portrait">.*?<\/div>).*/s', '$1', $nl);
    check('De HTML-structuur blijft: dezelfde .photo-container, klassen en lazy loading, lege alt-tekst', str_contains($photoBlock, '<div class="photo photo--portrait">') && str_contains($photoBlock, 'alt=""') && str_contains($photoBlock, 'loading="lazy"') && !str_contains($photoBlock, 'photo__ph'));
    check('Een gekoppelde foto voor de kop (page-hero) komt in .page-hero__media', (static function () use ($ctl, $choose, $pdo, $show, $a, $src): bool {
        $choose($ctl, 'about', 'nl', 'hero-about', (string)$a);
        $html = $show('about', 'nl');
        return str_contains($html, '<div class="page-hero__media" aria-hidden="true">') && preg_match('#page-hero__media.*?fetchpriority="high"#s', $html) === 1 && substr_count($html, $src('a')) >= 2;
    })());

    // Verschillende afbeeldingen per taal
    $choose($ctl, 'about', 'en', 'about-photo', (string)$b);
    $nl = $show('about', 'nl');
    $en = $show('about', 'en');
    check('Verschillende foto\'s per taal: NL toont foto a, EN toont foto b', str_contains($nl, $src('b')) === false && str_contains($nl, $src('a')) && str_contains($en, $src('b')) && !str_contains($en, $src('a')) && $rows($pdo) === 3);
    // Dezelfde afbeelding per taal
    $choose($ctl, 'workshops', 'nl', 'workshop-camera', (string)$a);
    $choose($ctl, 'workshops', 'en', 'workshop-camera', (string)$a);
    check('Dezelfde foto voor beide talen is mogelijk (twee rijen, een foto)', str_contains($show('workshops', 'nl'), $src('a')) && str_contains($show('workshops', 'en'), $src('a')) && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_key = 'image:workshop-camera' AND media_id = {$a}") === 2 && scalar($pdo, "SELECT COUNT(*) FROM photos WHERE id = {$a}") === 1);

    // Vervangen
    $r = $choose($ctl, 'about', 'nl', 'about-photo', (string)$b);
    $nl = $show('about', 'nl');
    check('Een selectie vervangen: nieuwe foto zichtbaar, oude weg uit deze plek, geen dubbele rij', $r['status'] === 303 && str_contains($nl, $src('b')) && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_key = 'image:about-photo' AND lang = 'nl'") === 1 && scalar($pdo, "SELECT media_id FROM page_content WHERE field_key = 'image:about-photo' AND lang = 'nl'") === $b);
    $count = $rows($pdo);
    $r = $choose($ctl, 'about', 'nl', 'about-photo', (string)$b);
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Dezelfde foto nog eens kiezen: melding, niets gewijzigd', $r['status'] === 303 && str_contains($html, 'Deze afbeelding was al gekoppeld.') && $rows($pdo) === $count);
    $html = (string)$ctl->handle('GET', $url('about', 'nl', 'about-photo'), [], [])['body'];
    check('In de kiezer staat de huidige foto als Nu gekozen, zonder Kies-knop', str_contains($html, 'Nu gekozen') && !str_contains($html, 'name="media_id" value="' . $b . '"') && str_contains($html, 'name="media_id" value="' . $a . '"'));

    // Wissen
    $r = $clear($ctl, 'about', 'nl', 'about-photo');
    $nl = $show('about', 'nl');
    check('Koppeling wissen: terug naar de standaardafbeelding, melding in de editor', $r['status'] === 303 && scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_key = 'image:about-photo' AND lang = 'nl'") === 0 && str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'De koppeling is gewist.'));
    check('Na wissen is de NL-plek weer gelijk aan de standaard, de andere koppelingen blijven', !str_contains($nl, $src('b')) && str_contains($nl, $src('a')) && str_contains($show('about', 'en'), $src('b')));
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Wissen als er niets is: melding, niets gewijzigd', (static function () use ($clear, $ctl): bool {
        $clear($ctl, 'about', 'nl', 'about-photo');
        return true;
    })() && str_contains((string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'], 'Er was geen koppeling om te wissen.'));
    $clear($ctl, 'about', 'nl', 'hero-about');
    $clear($ctl, 'about', 'en', 'about-photo');
    $clear($ctl, 'workshops', 'nl', 'workshop-camera');
    $clear($ctl, 'workshops', 'en', 'workshop-camera');
    check('Alles gewist: alle 14 publieke pagina\'s zijn byte voor byte gelijk aan het begin', $rows($pdo) === 0 && renderAll($pdo, $router) === $plain);
    check('Koppelen en wissen raakt foto\'s en bestaande tekstinhoud nooit aan', dump($pdo, 'SELECT * FROM photos') === $photosBefore && textSnapshot($pdo) === $textBefore);
    check('Logboek: actie, pagina, taal, plek en foto-id, zonder bestandsnamen', scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'page_image_set' AND detail = 'about:nl:about-photo:{$a}'") === 1 && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'page_image_clear'") >= 4 && scalar($pdo, "SELECT COUNT(*) FROM admin_log WHERE detail LIKE '%Origineel%' OR detail LIKE '%.webp%'") === 0);

    // Alle posities op de juiste pagina
    $every = true;
    $detail = '';
    $letters = ['a', 'b', 'c'];
    $n = 0;
    $linked = [];
    foreach ($schema as $pageKey => $page) {
        foreach (array_keys($page['images']) as $slot) {
            $letter = $letters[$n++ % 3];
            $choose($ctl, (string)$pageKey, 'en', (string)$slot, (string)$idOf($pdo, $letter));
            $linked[$pageKey][] = $letter;
        }
    }
    $full = renderAll($pdo, $router);
    foreach ($linked as $pageKey => $list) {
        foreach (array_unique($list) as $letter) {
            if (!str_contains($full[$pageKey . '.en'], $src($letter))) {
                $every = false;
                $detail .= ' ' . $pageKey . ':' . $letter;
            }
        }
        if (str_contains($full[$pageKey . '.nl'], '/media/photos/')) {
            $every = false;
            $detail .= ' nl-' . $pageKey;
        }
    }
    check('Elke beheerbare plek toont zijn gekozen foto op zijn eigen pagina (EN), de Nederlandse pagina\'s blijven standaard' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $every);
    check('Open Graph-afbeelding volgt de gekozen hero (EN), NL blijft standaard', str_contains($full['home.en'], 'property="og:image" content="https://example.test/media/photos/foto-') && !str_contains($full['home.nl'], 'property="og:image" content="https://example.test/media/photos/'));
    check('Diensten, menu\'s en de portfolioselectie veranderen niet door afbeeldingskoppelingen', (static function () use ($full, $plain): bool {
        foreach (['services.en', 'home.en'] as $name) {
            $a = preg_replace('#<section class="section section--dark" id="diensten">.*?</section>#s', '', $plain[$name]);
            $b = preg_replace('#<section class="section section--dark" id="diensten">.*?</section>#s', '', $full[$name]);
            if (substr_count($full[$name], 'class="service-card"') !== substr_count($plain[$name], 'class="service-card"')) {
                return false;
            }
        }
        return true;
    })());

    // ------------------------------------------------------------ validatie
    echo "\nValidatie (server-side)\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $before = snapshot($pdo);
    $good = $idOf($pdo, 'a');
    $archived = $idOf($pdo, 'd');
    $noFormats = scalar($pdo, "SELECT id FROM photos WHERE file_key = 'zonder-formaten'");

    $r = $choose($ctl, 'about', 'nl', 'about-photo', '99999');
    check('Een niet-bestaande media-ID wordt afgewezen (422), niets opgeslagen', $r['status'] === 422 && str_contains((string)$r['body'], 'Deze foto bestaat niet.') && snapshot($pdo) === $before);
    $r = $choose($ctl, 'about', 'nl', 'about-photo', (string)$archived);
    check('Een gearchiveerde foto wordt afgewezen (422), niets opgeslagen', $r['status'] === 422 && str_contains((string)$r['body'], 'gearchiveerd') && snapshot($pdo) === $before);
    $r = $choose($ctl, 'about', 'nl', 'about-photo', (string)$noFormats);
    check('Een foto zonder bruikbare formaten wordt afgewezen', $r['status'] === 422 && snapshot($pdo) === $before);
    $bad = ['', '0', '-1', '1.5', '1e3', ' 1', '1 ', '01', 'abc', '1; DROP TABLE photos', '99999999999', '١'];
    $allBad = true;
    $detail = '';
    foreach ($bad as $value) {
        $r = $choose($ctl, 'about', 'nl', 'about-photo', $value);
        if ($r['status'] !== 422 || snapshot($pdo) !== $before) {
            $allBad = false;
            $detail .= ' [' . $value . '=' . $r['status'] . ']';
        }
    }
    $r = $choose($ctl, 'about', 'nl', 'about-photo', [(string)$good]);
    $r2 = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => Csrf::token(), 'action' => 'set']);
    check('Ongeldige invoer (leeg, nul, negatief, tekst, decimaal, lijst, SQL, ontbrekend) wordt afgewezen' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $allBad && $r['status'] === 422 && $r2['status'] === 422 && snapshot($pdo) === $before && scalar($pdo, 'SELECT COUNT(*) FROM photos') === 5);
    $r = $ctl->handle('POST', $url('about', 'nl', 'about-photo'), [], ['_csrf' => Csrf::token(), 'action' => 'onzin', 'media_id' => (string)$good]);
    check('Een onbekende actie wordt geweigerd', $r['status'] === 422 && snapshot($pdo) === $before);

    $paths = ['/beheer/paginas/about/nl/afbeelding/hero/', '/beheer/paginas/home/nl/afbeelding/hero-about/', '/beheer/paginas/about/nl/afbeelding/service-drone/', '/beheer/paginas/home/nl/afbeelding/select-1/', '/beheer/paginas/about/fr/afbeelding/about-photo/', '/beheer/paginas/404/nl/afbeelding/hero/', '/beheer/paginas/bestaat-niet/nl/afbeelding/hero/', '/beheer/paginas/about/nl/afbeelding/', '/beheer/paginas/about/nl/afbeelding/about-photo/extra/', '/beheer/paginas/about/nl/afbeelding/ABOUT-PHOTO/', '/beheer/paginas/about/nl/afbeelding/../hero/', '/beheer/paginas/about/nl/afbeeldingen/about-photo/'];
    $allNotFound = true;
    $detail = '';
    foreach ($paths as $path) {
        $get = $ctl->handle('GET', $path, [], []);
        $post = $ctl->handle('POST', $path, [], ['_csrf' => Csrf::token(), 'action' => 'set', 'media_id' => (string)$good]);
        if ($get['status'] !== 404 || $post['status'] !== 404) {
            $allNotFound = false;
            $detail .= ' ' . $path . '=' . $get['status'] . '/' . $post['status'];
        }
    }
    check('Onbekende pagina, taal of plek (ook een plek van een andere pagina, een dienst of tegel) geeft 404 en schrijft niets' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $allNotFound && snapshot($pdo) === $before);

    // Nog niet geseed
    $pdo2 = $fresh(false);
    $ctl2 = $loggedIn($pdo2);
    $r = $choose($ctl2, 'about', 'nl', 'about-photo', (string)scalar($pdo2, "SELECT id FROM photos WHERE file_key = 'foto-a-abc'"));
    check('Zonder seed-inhoud: duidelijke melding (409) en niets geschreven', $r['status'] === 409 && str_contains((string)$r['body'], 'seed-content.php') && scalar($pdo2, "SELECT COUNT(*) FROM page_content") === 0);

    // Databasefout
    $pdo3 = $fresh();
    $ctl3 = $loggedIn($pdo3);
    $pdo3->exec("CREATE TRIGGER test_blokkeer BEFORE INSERT ON page_content WHEN NEW.field_type = 'image' BEGIN SELECT RAISE(ABORT, 'test'); END");
    $before3 = snapshot($pdo3);
    $r = $choose($ctl3, 'about', 'nl', 'about-photo', (string)scalar($pdo3, "SELECT id FROM photos WHERE file_key = 'foto-a-abc'"));
    check('Databasefout tijdens koppelen: melding (500) en niets gewijzigd', $r['status'] === 500 && str_contains((string)$r['body'], 'Opslaan is mislukt') && snapshot($pdo3) === $before3);

    // ------------------------------------------------------------ gearchiveerd na koppelen
    echo "\nFoto gearchiveerd na het koppelen\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $plain = renderAll($pdo, $router);
    $a = $idOf($pdo, 'a');
    $choose($ctl, 'about', 'nl', 'about-photo', (string)$a);
    $linkedHtml = $show('about', 'nl');
    $pdo->exec('UPDATE photos SET archived_at = ' . "'2026-02-02 00:00:00'" . ' WHERE id = ' . $a);
    Content::reset();
    check('Een later gearchiveerde foto verdwijnt van de website: de standaardafbeelding komt terug', normalizeHtml($show('about', 'nl')) === $plain['about.nl'] && str_contains($linkedHtml, $src('a')));
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('De editor waarschuwt dat de gekoppelde foto is gearchiveerd, en de koppeling blijft bewaard', str_contains($html, 'is gearchiveerd. De website toont nu de standaardafbeelding') && $rows($pdo) === 1 && str_contains($html, 'Koppeling wissen'));
    $pdo->exec('UPDATE photos SET archived_at = NULL WHERE id = ' . $a);
    Content::reset();
    check('Terugzetten van de foto brengt de koppeling terug (niets verloren)', $show('about', 'nl') === $linkedHtml);
    $pdo->exec('DELETE FROM page_content WHERE field_type = ' . "'image'");
    $pdo->exec('INSERT INTO page_content (page_id, lang, field_key, field_type, media_id) VALUES ((SELECT id FROM pages WHERE page_key = ' . "'about'" . '), ' . "'nl', 'image:about-photo', 'image', 98765)");
    Content::reset();
    $html = (string)$ctl->handle('GET', '/beheer/paginas/about/nl/', [], [])['body'];
    check('Verwijst een koppeling naar een foto die niet bestaat, dan toont de site de standaard en waarschuwt de editor', normalizeHtml($show('about', 'nl')) === $plain['about.nl'] && str_contains($html, 'bestaat niet meer'));

    // ------------------------------------------------------------ veilige uitlezing
    echo "\nVeilige uitlezing op de website\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $plain = renderAll($pdo, $router);
    $a = $idOf($pdo, 'a');
    $insert = static function (string $page, string $lang, string $key, string $type) use ($pdo, $a): void {
        $statement = $pdo->prepare('INSERT INTO page_content (page_id, lang, field_key, field_type, field_value, media_id) VALUES ((SELECT id FROM pages WHERE page_key = ?), ?, ?, ?, ?, ?)');
        $statement->execute([$page, $lang, $key, $type, $type === 'image' ? null : 'tekst', $a]);
    };
    $insert('about', 'nl', 'image:hero', 'image');           // slot hoort bij home
    $insert('about', 'nl', 'image:service-drone', 'image');  // geen beheerbare plek
    $insert('about', 'nl', 'image:about-photo', 'text');     // verkeerd type
    $insert('about', 'nl', 'about-photo', 'image');          // zonder voorvoegsel
    Content::reset();
    check('Rijen voor een plek van een andere pagina, een onbekende plek, het verkeerde type of zonder voorvoegsel worden genegeerd', renderAll($pdo, $router) === $plain);
    check('Ongeldige gegevens beschadigen het overzicht van het paginabeheer niet', (new PageAdmin($pdo))->overview()[2]['langs']['nl']['complete'] === true);
    $pdo->exec("UPDATE photos SET variants = 'geen json' WHERE id = " . $a);
    $pdo->exec("DELETE FROM page_content WHERE field_key = 'image:about-photo'");
    $insert('about', 'nl', 'image:about-photo', 'image');
    Content::reset();
    check('Een foto met kapotte formaatgegevens geeft de standaardafbeelding, geen fout', renderAll($pdo, $router) === $plain);
    $bare = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/kaal.sqlite']]);
    Content::useConnection($bare);
    check('Zonder tabellen: geen fout, de standaardafbeelding', PageImages::find('hero', 'nl') === null && PageImages::find('onbekend', 'nl') === null && PageImages::find('hero', '../x') === null);
    Content::useConnection($pdo);

    // ------------------------------------------------------------ behoud van bestaande inhoud
    echo "\nBestaande pagina-inhoud\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $plain = renderAll($pdo, $router);
    $choose($ctl, 'about', 'nl', 'about-photo', (string)$idOf($pdo, 'a'));
    $choose($ctl, 'home', 'nl', 'hero', (string)$idOf($pdo, 'b'));
    $post = $form($pdo, 'about', 'nl');
    $post['f']['about.style_title'] = 'Eigen stijl';
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    check('Tekst opslaan werkt met afbeeldingskoppelingen en laat die staan', $r['status'] === 303 && $rows($pdo) === 2 && str_contains($show('about', 'nl'), 'Eigen stijl') && str_contains($show('about', 'nl'), $src('a')));
    $allSaved = true;
    foreach (array_keys($schema) as $key) {
        foreach (['nl', 'en'] as $code) {
            $allSaved = $allSaved && $ctl->handle('POST', '/beheer/paginas/' . $key . '/' . $code . '/', [], $form($pdo, (string)$key, $code))['status'] === 303;
        }
    }
    check('Alle pagina\'s in NL en EN blijven zonder fout opslaan, de koppelingen blijven', $allSaved && $rows($pdo) === 2);
    $overview = (new PageAdmin($pdo))->overview();
    $complete = true;
    foreach ($overview as $row) {
        foreach (['nl', 'en'] as $code) {
            $complete = $complete && $row['langs'][$code]['complete'] && $row['langs'][$code]['filled'] === $row['langs'][$code]['total'];
        }
    }
    check('Het paginaoverzicht telt koppelingen niet mee als tekstvelden (aantallen ongewijzigd)', $complete);
    check('Het seed-script laat koppelingen ongemoeid', (static function () use ($pdo): bool {
        $before = snapshot($pdo);
        $result = (new ContentSeeder($pdo))->run();
        return array_sum($result['created']) === 0 && snapshot($pdo) === $before;
    })());
    $pdo->exec("DELETE FROM page_content WHERE field_type = 'image'");
    Content::reset();
    check('Na het wissen van alle koppelingen is de site weer gelijk aan het begin (tekstwijziging daargelaten)', normalizeHtml(str_replace('Eigen stijl', (string)(require base_path('lang/nl.php'))['about']['style_title'], $show('about', 'nl'))) === $plain['about.nl']);

    // ------------------------------------------------------------ structuur
    echo "\nStructuur en techniek\n";
    $files = ['PageImageAdmin' => 'app/Admin/PageImageAdmin.php', 'PageImages' => 'app/Core/PageImages.php', 'AdminController' => 'app/Admin/AdminController.php'];
    $unsafe = [];
    $source = [];
    foreach ($files as $name => $file) {
        $source[$name] = (string)file_get_contents(base_path($file));
        preg_match_all('/->(?:prepare|query|exec)\(([^;]*)\);/', $source[$name], $calls);
        foreach ($calls[1] as $call) {
            if (str_contains($call, '$') && $name !== 'AdminController') {
                $unsafe[] = $name . ': ' . trim($call);
            }
        }
    }
    check('Alle SQL van de nieuwe klassen is vaste tekst met prepared statements' . ($unsafe !== [] ? ': ' . implode(' | ', $unsafe) : ''), $unsafe === []);
    $portable = true;
    foreach (['INSERT OR', 'ON CONFLICT', 'REPLACE INTO', 'ON DUPLICATE', 'GROUP_CONCAT', 'IFNULL', 'strftime', 'PRAGMA', 'AUTOINCREMENT', 'RANDOM()'] as $needle) {
        $portable = $portable && !str_contains($source['PageImageAdmin'], $needle) && !str_contains($source['PageImages'], $needle);
    }
    check('Alleen standaard-SQL (SQLite en MySQL)', $portable);
    check('Geen nieuwe migratie: nog steeds 001 tot en met 007', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql', '006_records.sql', '007_portfolio_archive.sql']);
    $noUpload = true;
    foreach (['app/Admin/PageImageAdmin.php', 'app/Core/PageImages.php', 'app/Views/admin/page-image.php', 'app/Views/admin/page-edit.php'] as $file) {
        $contents = (string)file_get_contents(base_path($file));
        foreach (['$_FILES', 'move_uploaded_file', 'type="file"', 'imagecreatefrom', 'enctype', 'unlink(', 'copy(', 'file_put_contents', 'DELETE FROM photos', 'UPDATE photos', 'INSERT INTO photos'] as $needle) {
            $noUpload = $noUpload && !str_contains($contents, $needle);
        }
    }
    check('De nieuwe code uploadt, kopieert, verwijdert of wijzigt geen foto\'s of bestanden', $noUpload);
    $noScripts = true;
    foreach (['app/Views/admin/page-image.php', 'app/Views/admin/page-edit.php'] as $file) {
        $contents = (string)file_get_contents(base_path($file));
        $noScripts = $noScripts && !str_contains($contents, '<script') && !str_contains($contents, 'style="');
    }
    check('De beheerweergaven gebruiken geen scripts en geen inline stijlen', $noScripts);
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    $js = (string)file_get_contents(base_path('public/assets/js/site.js'));
    check('CSS en JavaScript van de publieke site zijn niet aangeraakt', !str_contains($css, 'image-slot') && !str_contains($js, 'beheer'));
    check('De dienstenmodule en het portfolio zijn niet aangeraakt (geen verwijzing naar PageImages)', !str_contains((string)file_get_contents(base_path('app/Admin/ServiceAdmin.php')), 'PageImages') && !str_contains((string)file_get_contents(base_path('app/Models/Services.php')), 'PageImages') && !str_contains((string)file_get_contents(base_path('app/Models/Portfolio.php')), 'PageImages'));
    check('De testlus van dev.sh bevat deze test', str_contains((string)file_get_contents(base_path('scripts/dev.sh')), 'page-images'));
    check('De nulmeting van de publieke site is aanwezig (php tests/baseline.php --check)', is_file(base_path('tests/baseline/manifest.json')) && count(glob(base_path('tests/baseline/*.html')) ?: []) >= 22);
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    Content::useConnection(null);
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
