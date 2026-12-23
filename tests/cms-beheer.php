<?php
declare(strict_types=1);

/**
 * Fototeksten, volgorde, zichtbaarheid van categorieen en dashboard. Draait standaard op een tijdelijke SQLite-database.
 * MySQL/MariaDB: zet HV_TEST_MYSQL="host;database;gebruiker;wachtwoord" met een LEGE testdatabase (nooit de echte).
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\CategoryAdmin;
use App\Admin\MediaAdmin;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\PageImages;
use App\Core\Session;
use App\Models\Portfolio;

$failed = 0;
$total = 0;
function check(string $name, bool $ok): void
{
    global $failed, $total;
    $total++;
    if (!$ok) {
        $failed++;
        echo "  MISLUKT: {$name}\n";
    }
}

$mysql = (string)getenv('HV_TEST_MYSQL');
$file = sys_get_temp_dir() . '/hv-beheer-' . bin2hex(random_bytes(4)) . '.sqlite';
if ($mysql !== '') {
    [$host, $name, $user, $password] = explode(';', $mysql);
    $driver = 'mysql';
    $pdo = Database::connect(['driver' => 'mysql', 'mysql' => ['host' => $host, 'name' => $name, 'user' => $user, 'password' => $password]]);
    if ($pdo->query('SHOW TABLES')->fetchAll() !== []) {
        exit("De MySQL-testdatabase is niet leeg. Er is niets gedaan.\n");
    }
} else {
    $driver = 'sqlite';
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $file]]);
}
(new Migrator($pdo, $driver, base_path('database/migrations')))->migrate();
(new ContentSeeder($pdo))->run();
Content::useConnection($pdo);
(new ReflectionProperty(Database::class, 'connection'))->setValue(null, $pdo);
Session::useMemory();
AdminUsers::$cost = 4;
AdminUsers::create($pdo, 'beheer', 'Een-lang-wachtwoord-123', '', true);

// Zes foto's; categorie 1 en 2 zichtbaar, 3 is websitebeelden (verborgen).
foreach ([1 => 'oude-haven', 2 => 'brug', 3 => 'toren', 4 => 'kade', 5 => 'hal', 6 => 'sfeerbeeld'] as $id => $base) {
    $variants = json_encode([['w' => 640, 'f' => $base . '-640.webp'], ['w' => 1280, 'f' => $base . '-1280.webp']]);
    $pdo->prepare('INSERT INTO photos (id, file_key, width, height, variants, original_filename) VALUES (?, ?, 1280, 853, ?, ?)')
        ->execute([$id, $base . '-abcdef123456', $variants, $base . '.jpg']);
    foreach (['nl', 'en'] as $lang) {
        $pdo->prepare('INSERT INTO photo_translations (photo_id, lang, title, alt_text, location) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $lang, ucfirst(str_replace('-', ' ', $base)), ucfirst(str_replace('-', ' ', $base)), 'Lelystad']);
    }
}
foreach ([[1, 1, 'Eerste', 'First'], [2, 1, 'Tweede', 'Second'], [3, 0, 'Websitebeelden', 'Website images']] as [$id, $visible, $nl, $en]) {
    $pdo->prepare('INSERT INTO categories (id, sort_order, is_visible) VALUES (?, ?, ?)')->execute([$id, $id * 10, $visible]);
    foreach (['nl' => $nl, 'en' => $en] as $lang => $title) {
        $pdo->prepare('INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, ?, ?, ?)')
            ->execute([$id, $lang, $title, strtolower(str_replace(' ', '-', $title))]);
    }
}
foreach ([[1, 1, 1], [2, 1, 2], [3, 1, 3], [4, 1, 4], [5, 2, 1], [6, 3, 1]] as $link) {
    $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute($link);
}

$admin = static fn(): AdminController => new AdminController($pdo);
$get = static fn(string $path, array $query = []): array => $admin()->handle('GET', '/beheer/' . $path, $query, []);
$post = static fn(string $path, array $data): array => $admin()->handle('POST', '/beheer/' . $path, [], $data + ['_csrf' => Csrf::token()]);
$media = new MediaAdmin($pdo);
$categories = new CategoryAdmin($pdo);
$ids = static fn(string $lang = 'nl', int $tab = 0): array => array_column(Portfolio::tabs($lang, $pdo)[$tab]['photos'] ?? [], 'id');

check('Zonder inloggen geen volgorde-scherm', $get('portfolio/volgorde/1/')['status'] === 302);
$admin()->handle('GET', '/beheer/inloggen/', [], []);
check('Inloggen', $post('inloggen/', ['username' => 'beheer', 'password' => 'Een-lang-wachtwoord-123'])['status'] === 303);

// ---- fototeksten
check('Automatische alt-tekst wordt herkend', in_array(['lang' => 'nl', 'issue' => 'auto'], $media->textIssues()[1] ?? [], true));
$texts = ['title' => ['nl' => 'De oude haven', 'en' => 'The old harbour'], 'alt' => ['nl' => 'Boten aan de kade', 'en' => 'Boats along the quay']];
check('Opslaan zonder CSRF-token wordt geweigerd', $admin()->handle('POST', '/beheer/media/1/teksten/', [], $texts)['status'] === 403);
check('Te lange titel: 422 en niets gewijzigd', $post('media/1/teksten/', ['title' => ['nl' => str_repeat('a', 256), 'en' => ''], 'alt' => ['nl' => '', 'en' => '']])['status'] === 422
    && $media->find(1)['texts']['nl']['title'] === 'Oude haven');
check('NL en EN opslaan', $post('media/1/teksten/', $texts)['status'] === 303);
$saved = $media->find(1)['texts'];
check('NL en EN apart bewaard, locatie ongemoeid', $saved['nl'] === ['title' => 'De oude haven', 'alt' => 'Boten aan de kade', 'location' => 'Lelystad']
    && $saved['en'] === ['title' => 'The old harbour', 'alt' => 'Boats along the quay', 'location' => 'Lelystad']);
check('Na opslaan geen aandachtspunt meer', !isset($media->textIssues()[1]));
check('Filter teksten=aandacht laat de beschreven foto weg', !in_array(1, array_column($media->listing(['teksten' => 'aandacht'])['rows'], 'id'), true));
check('Portfolio toont titel en alt per taal', Portfolio::tabs('en', $pdo)[0]['photos'][0]['alt'] === 'Boats along the quay' && Portfolio::tabs('nl', $pdo)[0]['photos'][0]['title'] === 'De oude haven');
$html = partial('photo', ['image' => Portfolio::images([1], $pdo, 'en')[1], 'alt' => '', 'label' => 'x']);
check('Alt-tekst uit de bibliotheek in het img-attribuut', str_contains($html, 'alt="Boats along the quay"'));
$html = partial('photo', ['image' => Portfolio::images([1], $pdo, 'en')[1], 'alt' => '', 'label' => 'x', 'decorative' => true]);
check('Decoratieve achtergrond blijft zonder alt-tekst', str_contains($html, 'alt=""'));
$html = partial('photo', ['image' => Portfolio::images([1], $pdo)[1], 'alt' => 'Eigen tekst', 'label' => 'x']);
check('Een meegegeven alt-tekst gaat voor', str_contains($html, 'alt="Eigen tekst"'));
$post('media/1/teksten/', ['title' => ['nl' => 'De oude haven', 'en' => ''], 'alt' => ['nl' => 'Boten aan de kade', 'en' => '']]);
check('Leeg Engels valt terug op Nederlands', Portfolio::tabs('en', $pdo)[0]['photos'][0]['alt'] === 'Boten aan de kade'
    && in_array(['lang' => 'en', 'issue' => 'alt'], $media->textIssues()[1] ?? [], true));

// ---- fotoverwijzingen
$pageId = (int)$pdo->query("SELECT id FROM pages WHERE page_key = 'about'")->fetchColumn();
$pdo->prepare("INSERT INTO page_content (page_id, lang, field_key, field_type, media_id) VALUES (?, 'nl', 'image:about-photo', 'image', 1)")->execute([$pageId]);
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('home.photo.1', '1')");
PageImages::reset();
check('Pagina-afbeelding krijgt de beheerde alt-tekst', (PageImages::find('about-photo', 'nl')['alt'] ?? '') === 'Boten aan de kade');
$references = static fn(): array => [
    $pdo->query('SELECT media_id, field_key FROM page_content WHERE media_id IS NOT NULL ORDER BY field_key')->fetchAll(),
    $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'home.photo.1'")->fetchAll(),
    $pdo->query('SELECT id, file_key, variants FROM photos ORDER BY id')->fetchAll(),
    $pdo->query('SELECT photo_id, category_id FROM photo_category ORDER BY photo_id, category_id')->fetchAll(),
];
$before = $references();

// ---- volgorde van foto's
check('Beginvolgorde', $ids() === [1, 2, 3, 4]);
$pdo->exec("UPDATE photos SET portfolio_archived_at = '2026-01-01 00:00:00' WHERE id = 2");
check('Volgorde-scherm laadt', $get('portfolio/volgorde/1/')['status'] === 200);
check('Nieuwe volgorde opslaan', $post('portfolio/volgorde/1/', ['volgorde' => '4,1,3'])['status'] === 303);
check('Publieke site volgt de volgorde in beide talen', $ids() === [4, 1, 3] && $ids('en') === [4, 1, 3]);
$pdo->exec('UPDATE photos SET portfolio_archived_at = NULL WHERE id = 2');
check('Teruggezette foto staat op zijn oude plek', $ids() === [4, 2, 1, 3]);
$post('portfolio/volgorde/1/', ['volgorde' => '4,2,1,3', 'omhoog' => '3']);
check('Pijl omhoog werkt zonder JavaScript', $ids() === [4, 2, 3, 1]);
check('Onvolledige of vreemde lijst: 409 en niets gewijzigd', $post('portfolio/volgorde/1/', ['volgorde' => '4,2,3'])['status'] === 409
    && $post('portfolio/volgorde/1/', ['volgorde' => '4,2,3,5'])['status'] === 409 && $ids() === [4, 2, 3, 1]);
check('Ongeldige invoer: 422', $post('portfolio/volgorde/1/', ['volgorde' => '4,4'])['status'] === 422);
check('Websitebeelden heeft geen volgorde-scherm', $get('portfolio/volgorde/3/')['status'] === 404);
check('Volgorde verandert geen koppelingen, bestanden of verwijzingen', $references() === $before);

// ---- categorieen
$titles = static fn(): array => array_column(Portfolio::categories('nl', false, $pdo), 'title');
check('Beginvolgorde categorieen', $titles() === ['Eerste', 'Tweede']);
check('Categorievolgorde opslaan', $post('categorieen/volgorde/', ['volgorde' => '2,1,3'])['status'] === 303 && $titles() === ['Tweede', 'Eerste']);
check('Onvolledige categorielijst: 409', $post('categorieen/volgorde/', ['volgorde' => '2,1'])['status'] === 409);
check('Verbergen', $post('categorieen/2/zichtbaarheid/', ['zichtbaar' => '0'])['status'] === 303 && $titles() === ['Eerste']);
check('Verbergen archiveert geen foto en houdt de koppeling', (int)$pdo->query('SELECT COUNT(*) FROM photos WHERE id = 5 AND archived_at IS NULL')->fetchColumn() === 1 && $references() === $before);
check('Verborgen categorie kan hernoemd worden', $post('categorieen/2/', ['title' => ['nl' => 'Twee', 'en' => 'Two']])['status'] === 303);
$post('categorieen/1/zichtbaarheid/', ['zichtbaar' => '0']);
check('Alles verborgen: geen voorbeeldcategorieen op de site', Portfolio::categories('nl', false, $pdo) === [] && Portfolio::tabs('nl', $pdo) === []);
$post('categorieen/1/zichtbaarheid/', ['zichtbaar' => '1']);
$post('categorieen/2/zichtbaarheid/', ['zichtbaar' => '1']);
check('Weer tonen', $titles() === ['Twee', 'Eerste']);
check('Websitebeelden kan niet zichtbaar worden', $post('categorieen/3/zichtbaarheid/', ['zichtbaar' => '1'])['status'] === 403 && !$categories->find(3)['visible']);
check('Websitebeelden blijft vergrendeld', $categories->find(3)['locked'] && !$categories->find(3)['deletable'] && $post('categorieen/3/', ['title' => ['nl' => 'X', 'en' => 'X']])['status'] === 403);
check('Foto in websitebeelden blijft bruikbaar', isset(Portfolio::images([6], $pdo)[6]));
check('Gebruikte categorie niet verwijderbaar', !$categories->find(2)['deletable']);

// ---- dashboard en schermen
$dashboard = $get('');
check('Dashboard laadt met cijfers, aandachtspunten en wijzigingen', $dashboard['status'] === 200
    && str_contains($dashboard['body'], 'Actieve foto') && str_contains($dashboard['body'], '?teksten=aandacht')
    && str_contains($dashboard['body'], 'Volgorde van categorieën gewijzigd'));
foreach (['media/', 'media/1/', 'portfolio/', 'categorieen/'] as $path) {
    check("Scherm {$path} laadt", $get($path)['status'] === 200);
}

if ($mysql === '') {
    @unlink($file);
} else {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec("DROP TABLE `{$table}`");
    }
}
echo ($failed === 0 ? 'Alles in orde' : $failed . ' MISLUKT') . " ({$total} controles, {$driver}).\n";
exit($failed === 0 ? 0 : 1);
