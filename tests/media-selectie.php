<?php
declare(strict_types=1);

/**
 * Meerdere foto's selecteren, bulk aan een categorie toevoegen en fototitels in het beheer. Tijdelijke SQLite-database.
 * MySQL/MariaDB: zet HV_TEST_MYSQL="host;database;gebruiker;wachtwoord" met een LEGE testdatabase (nooit de echte).
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\CategoryAdmin;
use App\Admin\MediaAdmin;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Session;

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
$file = sys_get_temp_dir() . '/hv-selectie-' . bin2hex(random_bytes(4)) . '.sqlite';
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
Session::useMemory();
AdminUsers::$cost = 4;
AdminUsers::create($pdo, 'beheer', 'Een-lang-wachtwoord-123', '', true);

// 1 met titel, 2 zonder titel met code in de sleutel, 3 cameranaam, 4 HTML in titel, 5 gearchiveerd.
$photos = [
    1 => ['prefab-bouw-b63fccf3353e', null, 'Prefab bouw in Venray'],
    2 => ['prefab-bouw-0a1b2c3d4e5f', null, null],
    3 => ['img-0012-aaaabbbb1111', 'IMG_0012.JPG', null],
    4 => ['html-abcdef123456', 'x.jpg', '<b>Vet</b>'],
    5 => ['oud-abcdef123456', 'Oude_haven-scaled.jpg', null],
];
foreach ($photos as $id => [$key, $original, $title]) {
    $pdo->prepare('INSERT INTO photos (id, file_key, original_filename) VALUES (?, ?, ?)')->execute([$id, $key, $original]);
    if ($title !== null) {
        $pdo->prepare("INSERT INTO photo_translations (photo_id, lang, title, alt_text, location) VALUES (?, 'nl', ?, 'Alt', 'Venlo')")->execute([$id, $title]);
    }
}
$pdo->exec("UPDATE photos SET archived_at = '2026-01-01 00:00:00' WHERE id = 5");
foreach ([1 => 1, 2 => 1, 3 => 0] as $id => $visible) {
    $pdo->prepare('INSERT INTO categories (id, sort_order, is_visible) VALUES (?, ?, ?)')->execute([$id, $id, $visible]);
    $pdo->prepare("INSERT INTO category_translations (category_id, lang, title, slug) VALUES (?, 'nl', ?, ?)")->execute([$id, 'Categorie ' . $id, 'cat-' . $id]);
}
foreach ([[1, 1, 7], [2, 2, 4], [4, 1, 3]] as $link) {
    $pdo->prepare('INSERT INTO photo_category (photo_id, category_id, sort_order) VALUES (?, ?, ?)')->execute($link);
}

$rows = static fn(string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
$links = static fn(): array => array_map(static fn(array $r): string => implode('-', array_map('intval', $r)), $rows('SELECT photo_id, category_id, sort_order FROM photo_category ORDER BY photo_id, category_id'));
$others = static fn(): array => [$rows('SELECT * FROM photos ORDER BY id'), $rows('SELECT * FROM photo_translations ORDER BY photo_id, lang'), $rows('SELECT * FROM categories ORDER BY id')];
$start = $links();
$startOthers = $others();

$admin = static fn(): AdminController => new AdminController($pdo);
$send = static fn(array $data): array => $admin()->handle('POST', '/beheer/media/bulk-categorie/', [], $data);
$bulk = static fn(array $photos, string $category, string $confirmed = '1', string $back = ''): array
    => ['_csrf' => Csrf::token(), 'foto' => $photos, 'doelcategorie' => $category, 'bevestigd' => $confirmed, 'terug' => $back];

// ---- autorisatie en CSRF
$r = $send($bulk(['1'], '2'));
check('Zonder inloggen: naar het inlogscherm, niets gewijzigd', $r['status'] === 302 && $links() === $start);
$admin()->handle('GET', '/beheer/inloggen/', [], []);
$admin()->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'beheer', 'password' => 'Een-lang-wachtwoord-123']);
check('Zonder of met fout CSRF-token: 403', $send(['_csrf' => 'fout'] + $bulk(['1'], '2'))['status'] === 403
    && $send(array_diff_key($bulk(['1'], '2'), ['_csrf' => 1]))['status'] === 403 && $links() === $start);
check('Alleen POST', $admin()->handle('GET', '/beheer/media/bulk-categorie/', [], [])['status'] === 405);

// ---- validatie
$invalid = [
    'geen foto\'s' => $bulk([], '2'), 'foto geen lijst' => ['foto' => '1'] + $bulk(['1'], '2'), 'tekst als id' => $bulk(['1', 'abc'], '2'),
    'nul' => $bulk(['0'], '2'), 'geneste lijst' => ['foto' => [['1']]] + $bulk(['1'], '2'), 'te veel' => $bulk(array_map('strval', range(1, 101)), '2'),
    'geen categorie' => $bulk(['1'], ''), 'onbekende categorie' => $bulk(['1'], '99'), 'niet bevestigd' => $bulk(['1'], '2', '0'),
    'onbekende foto tussen geldige' => $bulk(['1', '3', '999'], '2'),
];
foreach ($invalid as $label => $data) {
    check("Geweigerd ({$label}): 422 en niets gewijzigd", $send($data)['status'] === 422 && $links() === $start);
}

// ---- transactie: een fout halverwege draait alles terug
if ($driver === 'sqlite') {
    $pdo->exec("CREATE TRIGGER breek BEFORE INSERT ON photo_category WHEN NEW.photo_id = 3 BEGIN SELECT RAISE(ABORT, 'test'); END");
} else {
    $pdo->exec("CREATE TRIGGER breek BEFORE INSERT ON photo_category FOR EACH ROW BEGIN IF NEW.photo_id = 3 THEN SIGNAL SQLSTATE '45000'; END IF; END");
}
$log = ini_set('error_log', '/dev/null');
check('Databasefout bij de derde foto: 500 en ook de eerste is niet gekoppeld', $send($bulk(['1', '3'], '2'))['status'] === 500 && $links() === $start);
ini_set('error_log', (string)$log);
$pdo->exec('DROP TRIGGER breek');

// ---- uitvoeren
$r = $send($bulk(['1', '2', '3', '5'], '2', '1', '?zoek=prefab&status=alle&pagina=2'));
check('Toewijzen stuurt terug naar dezelfde filters', $r['status'] === 303 && $r['location'] === '/beheer/media/?zoek=prefab&status=alle&pagina=2');
check('Drie nieuwe koppelingen achteraan; bestaande koppelingen en volgorde ongewijzigd', $links() === ['1-1-7', '1-2-5', '2-2-4', '3-2-6', '4-1-3', '5-2-7']);
check('Foto\'s, teksten, archiefstatus en categorieen ongewijzigd', $others() === $startOthers);
check('Melding noemt het aantal aangepaste foto\'s', Session::pull('flash_media') === '3 foto\'s zijn aan de categorie toegevoegd. 1 stond er al in.');
check('Verborgen categorie kan, net als per foto', $send($bulk(['1'], '3'))['status'] === 303 && in_array('1-3-1', $links(), true));
Session::pull('flash_media');
$send($bulk(['1'], '3'));
check('Nogmaals toewijzen geeft geen dubbele koppeling', Session::pull('flash_media') === '0 foto\'s zijn aan de categorie toegevoegd. 1 stond er al in.');
check('Een vreemd terugadres kan niet buiten het mediaoverzicht leiden', $send($bulk(['1'], '2', '1', 'https://example.com/?zoek=a'))['location'] === '/beheer/media/');
(new CategoryAdmin($pdo))->setPhotoCategories(1, [1]);
check('Per foto wijzigen werkt zoals voorheen', (new CategoryAdmin($pdo))->photoCategoryIds(1) === [1]);

// ---- titels
$keys = $rows('SELECT file_key, original_filename FROM photos ORDER BY id');
$names = array_column((new MediaAdmin($pdo))->listing(['status' => 'alle'])['rows'], 'name', 'id');
check('Ingevulde Nederlandse titel', $names[1] === 'Prefab bouw in Venray');
check('Zonder titel: sleutel zonder technische code', $names[2] === 'Prefab bouw');
check('Cameranaam: nette tekst', $names[3] === 'Foto zonder titel');
check('Zonder extensie en WordPress-toevoeging', $names[5] === 'Oude haven');
check('Gewone woorden en jaartallen blijven', MediaAdmin::displayName('', 'facade-effaced-2024.jpg', 'k') === 'Facade effaced 2024'
    && MediaAdmin::displayName('', '', 'haven-1024x683-abcdef123456') === 'Haven');
check('Detail en overzicht gebruiken dezelfde naam', (new MediaAdmin($pdo))->find(2)['name'] === 'Prefab bouw');
$found = static fn(string $q): array => array_column((new MediaAdmin($pdo))->listing(['zoek' => $q])['rows'], 'id');
check('Zoeken op titel', $found('venray') === [1]);
check('Zoeken op de getoonde terugvalnaam', $found('prefab bouw') === [2, 1]);
check('Zoeken op bestandsnaam en sleutel blijft werken', $found('IMG_0012') === [3] && $found('b63fccf3353e') === [1]);
check('Weergeven wijzigt geen bestandsnaam of sleutel', $rows('SELECT file_key, original_filename FROM photos ORDER BY id') === $keys);

$body = (string)$admin()->handle('GET', '/beheer/media/', [], [])['body'];
check('Overzicht toont titels, niet de sleutels', str_contains($body, '>Prefab bouw in Venray</span>') && !str_contains($body, '>prefab-bouw-b63fccf3353e<'));
check('HTML in een titel wordt geescaped', !str_contains($body, '<b>Vet</b>') && str_contains($body, '&lt;b&gt;Vet&lt;/b&gt;'));
check('Elke foto heeft een (zonder JavaScript verborgen) selectievakje', substr_count($body, 'name="foto[]"') === 4 && substr_count($body, 'data-bulk-item hidden') === 4);
check('Actiebalk met CSRF, categorieen en bevestiging, standaard verborgen', preg_match('/<form[^>]*id="bulk-form"[^>]*data-bulk-bar hidden>/', $body) === 1
    && str_contains($body, 'name="doelcategorie"') && str_contains($body, 'Categorie 3 (verborgen)') && str_contains($body, 'data-bulk-confirm hidden'));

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
