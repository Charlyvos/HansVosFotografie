<?php
declare(strict_types=1);

/**
 * Automatische controles voor mijlpaal 2a: migratie 003, paginatypen, seed-script, Content-klasse en de koppeling
 * met de publieke pagina's (terugval, veiligheid, ongewijzigde uitvoer).
 * Gebruik: php tests/content.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database: alles gebeurt in een tijdelijke map.
 * De vergelijking met de nulmeting van de oorspronkelijke site doe je met: php tests/baseline.php --check
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Database;
use App\Core\Lang;
use App\Core\Migrator;
use App\Core\Router;
use App\Models\PlaceholderContent;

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

function newDb(string $path, bool $migrate = true): PDO
{
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $path]]);
    if ($migrate) {
        (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    }
    return $pdo;
}

function normalize(string $html): string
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
            $out[$key . '.' . $lang] = normalize($pages->show((string)$key, $lang));
        }
    }
    $out['404.nl'] = normalize($pages->notFound('nl'));
    $out['404.en'] = normalize($pages->notFound('en'));
    return $out;
}

function setField(PDO $pdo, string $page, string $lang, string $key, string $value): void
{
    $statement = $pdo->prepare(
        "UPDATE page_content SET field_value = ?, origin = 'edited' "
        . 'WHERE page_id = (SELECT id FROM pages WHERE page_key = ?) AND lang = ? AND field_key = ?'
    );
    $statement->execute([$value, $page, $lang, $key]);
    Content::reset();
}

function scalar(PDO $pdo, string $sql): int
{
    return (int)$pdo->query($sql)->fetchColumn();
}

$work = sys_get_temp_dir() . '/hansvos-content-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'content-test-secret-0123456789'],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
(new Migrator(Database::connection(), 'sqlite', base_path('database/migrations')))->migrate();

$counter = 0;
$fresh = static function (bool $seed = false) use ($work, &$counter): PDO {
    $counter++;
    $pdo = newDb($work . '/t' . $counter . '.sqlite');
    if ($seed) {
        (new ContentSeeder($pdo))->run();
    }
    Content::useConnection($pdo);
    return $pdo;
};

$lang = [
    'nl' => (array)require base_path('lang/nl.php'),
    'en' => (array)require base_path('lang/en.php'),
];
$dig = static function (array $messages, string $key): mixed {
    $value = $messages;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return null;
        }
        $value = $value[$part];
    }
    return $value;
};
$placeholder = (array)require base_path('config/placeholder_content.php');
$router = Router::fromConfig();
$routes = (array)require base_path('config/routes.php');

try {
    // ------------------------------------------------------------ migratie
    echo "Migratie 003\n";
    $pdo = $fresh();
    $columns = static fn(string $table): array => array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    check('Tabellen page_content, page_items en page_item_translations bestaan', count(array_intersect(['page_content', 'page_items', 'page_item_translations'], $tables)) === 3);
    check('pages heeft page_type, is_system en sort_order', count(array_intersect(['page_type', 'is_system', 'sort_order'], $columns('pages'))) === 3);
    check('page_translations heeft slug en is_published', count(array_intersect(['slug', 'is_published'], $columns('page_translations'))) === 2);
    check('Er is ruimte voor media: media_id in page_content en page_items (nog ongebruikt)', in_array('media_id', $columns('page_content'), true) && in_array('media_id', $columns('page_items'), true));
    check('Bestaande tabellen zijn onaangeroerd (foto\'s, categorieën, gebruikers)', count(array_intersect(['photos', 'categories', 'users', 'redirects', 'admin_log'], $tables)) === 5);

    // ------------------------------------------------------------ paginatypen
    echo "\nPaginatypen (config/page_types.php)\n";
    $schema = Content::schema();
    check('Zeven pagina\'s, dezelfde als de routes, geen 404-pagina', array_keys($schema) === array_keys($routes) && count($schema) === 7 && !isset($schema['404']));
    $allKeys = [];
    $duplicates = [];
    $missingKeys = [];
    $badTypes = [];
    foreach ($schema as $pageKey => $page) {
        foreach ($page['fields'] as $fieldKey => $definition) {
            if (isset($allKeys[$fieldKey])) {
                $duplicates[] = $fieldKey;
            }
            $allKeys[$fieldKey] = $pageKey;
            if (!in_array($definition['type'], ['text', 'longtext'], true)) {
                $badTypes[] = $fieldKey;
            }
            foreach (['nl', 'en'] as $code) {
                $value = $dig($lang[$code], $fieldKey);
                if (!is_string($value) || trim($value) === '') {
                    $missingKeys[] = $code . ':' . $fieldKey;
                }
            }
        }
        foreach (['nl', 'en'] as $code) {
            foreach (['nav.', 'meta.'] as $prefix) {
                if (!is_string($dig($lang[$code], $prefix . $pageKey))) {
                    $missingKeys[] = $code . ':' . $prefix . $pageKey;
                }
            }
        }
    }
    check('Elke veldsleutel is uniek over alle pagina\'s' . ($duplicates !== [] ? ': ' . implode(', ', $duplicates) : ''), $duplicates === []);
    check('Elk veld bestaat in het Nederlandse én het Engelse taalbestand' . ($missingKeys !== [] ? ': ' . implode(', ', array_slice($missingKeys, 0, 5)) : ''), $missingKeys === []);
    check('Alleen bekende veldtypen (text, longtext)', $badTypes === []);
    check('Home en Contact zijn vergrendelde systeempagina\'s, de rest niet', $schema['home']['locked'] && $schema['contact']['locked'] && !$schema['about']['locked'] && !$schema['services']['locked']);
    check('Paginatypen verschillen: de homepage heeft andere velden dan Diensten', isset($schema['home']['fields']['home.hero.line1']) && !isset($schema['services']['fields']['home.hero.line1']) && count($schema['home']['sections']) > count($schema['services']['sections']));

    // ------------------------------------------------------------ seed-script
    echo "\nSeed-script\n";
    $fieldCount = 0;
    foreach ($schema as $page) {
        $fieldCount += count($page['fields']);
    }
    $dry = $fresh();
    $dryResult = (new ContentSeeder($dry))->run(true);
    check('Proefrun schrijft niets', scalar($dry, 'SELECT COUNT(*) FROM pages') === 0 && scalar($dry, 'SELECT COUNT(*) FROM page_content') === 0 && scalar($dry, 'SELECT COUNT(*) FROM page_items') === 0);
    check('Proefrun meldt wel wat er zou gebeuren', $dryResult['created']['pages'] === 7 && $dryResult['created']['fields'] === $fieldCount * 2);

    $pdo = $fresh();
    $first = (new ContentSeeder($pdo))->run();
    check('Eerste run: 7 pagina\'s, 14 paginavertalingen', $first['created']['pages'] === 7 && $first['created']['translations'] === 14);
    check('Eerste run: alle velden in NL en EN (' . ($fieldCount * 2) . ')', $first['created']['fields'] === $fieldCount * 2 && scalar($pdo, 'SELECT COUNT(*) FROM page_content') === $fieldCount * 2);
    check('Eerste run: zes diensten met NL- en EN-vertaling', $first['created']['items'] === 6 && $first['created']['item_translations'] === 12);
    check('Niets ontbrekend in de taalbestanden', $first['missing'] === []);

    $second = (new ContentSeeder($pdo))->run();
    check('Tweede run doet niets (herhaalbaar)', array_sum($second['created']) === 0 && $second['existing']['fields'] === $fieldCount * 2 && scalar($pdo, 'SELECT COUNT(*) FROM page_content') === $fieldCount * 2);

    $titles = $pdo->query("SELECT t.lang, t.title, t.slug, t.seo_description FROM page_translations t JOIN pages p ON p.id = t.page_id WHERE p.page_key = 'prints'")->fetchAll();
    $byLang = [];
    foreach ($titles as $row) {
        $byLang[$row['lang']] = $row;
    }
    check('Engelse inhoud is overgenomen (titel, beschrijving en adres van Fotoprints)', ($byLang['en']['title'] ?? '') === $lang['en']['nav']['prints'] && ($byLang['en']['seo_description'] ?? '') === $lang['en']['meta']['prints'] && ($byLang['en']['slug'] ?? '') === 'prints');
    check('Nederlandse inhoud is overgenomen (titel en adres van Fotoprints)', ($byLang['nl']['title'] ?? '') === $lang['nl']['nav']['prints'] && ($byLang['nl']['slug'] ?? '') === 'fotoprints');
    $heroEn = $pdo->query("SELECT field_value FROM page_content c JOIN pages p ON p.id = c.page_id WHERE p.page_key = 'home' AND c.lang = 'en' AND c.field_key = 'home.hero.text'")->fetchColumn();
    check('Een Engels tekstveld is letterlijk overgenomen', $heroEn === $lang['en']['home']['hero']['text']);
    check('Home en Contact zijn als systeempagina opgeslagen', scalar($pdo, "SELECT COUNT(*) FROM pages WHERE is_system = 1") === 2 && scalar($pdo, "SELECT COUNT(*) FROM pages WHERE is_system = 1 AND page_key IN ('home', 'contact')") === 2);
    check('Diensten: sleutel, anker en titel komen overeen met de bestaande configuratie', (static function () use ($pdo, $placeholder): bool {
        $rows = $pdo->query("SELECT i.item_key, t.slug, t.title FROM page_items i JOIN page_item_translations t ON t.item_id = i.id WHERE t.lang = 'nl' ORDER BY i.sort_order")->fetchAll();
        if (count($rows) !== count($placeholder['services'])) {
            return false;
        }
        foreach ($placeholder['services'] as $i => $service) {
            if ($rows[$i]['item_key'] !== $service['key'] || $rows[$i]['slug'] !== $service['slug']['nl'] || $rows[$i]['title'] !== $service['title']['nl']) {
                return false;
            }
        }
        return true;
    })());

    // bestaande inhoud nooit overschrijven
    setField($pdo, 'home', 'nl', 'home.hero.cta', 'AANGEPAST DOOR BEHEERDER');
    $pdo->exec("UPDATE page_translations SET title = 'Mijn eigen titel' WHERE lang = 'nl' AND page_id = (SELECT id FROM pages WHERE page_key = 'about')");
    $pdo->exec("UPDATE page_item_translations SET title = 'Eigen dienst' WHERE lang = 'nl' AND item_id = (SELECT id FROM page_items WHERE item_key = 'drone')");
    (new ContentSeeder($pdo))->run();
    check('Opnieuw seeden overschrijft een aangepast veld niet', $pdo->query("SELECT field_value FROM page_content WHERE field_key = 'home.hero.cta' AND lang = 'nl'")->fetchColumn() === 'AANGEPAST DOOR BEHEERDER');
    check('Opnieuw seeden overschrijft een aangepaste paginatitel niet', $pdo->query("SELECT t.title FROM page_translations t JOIN pages p ON p.id = t.page_id WHERE p.page_key = 'about' AND t.lang = 'nl'")->fetchColumn() === 'Mijn eigen titel');
    check('Opnieuw seeden overschrijft een aangepaste dienst niet', $pdo->query("SELECT title FROM page_item_translations WHERE lang = 'nl' AND item_id = (SELECT id FROM page_items WHERE item_key = 'drone')")->fetchColumn() === 'Eigen dienst');
    $pdo->exec("DELETE FROM page_content WHERE field_key = 'home.hero.cta' AND lang = 'en'");
    $repair = (new ContentSeeder($pdo))->run();
    check('Een ontbrekend veld wordt wel weer aangevuld, zonder de rest te raken', $repair['created']['fields'] === 1 && $pdo->query("SELECT field_value FROM page_content WHERE field_key = 'home.hero.cta' AND lang = 'nl'")->fetchColumn() === 'AANGEPAST DOOR BEHEERDER');

    // ------------------------------------------------------------ Content en Lang
    echo "\nContent en terugval\n";
    $pdo = $fresh(true);
    check('Met gevulde database geeft Lang dezelfde tekst als het taalbestand (NL en EN)', Lang::get('home.hero.line2', 'nl') === $lang['nl']['home']['hero']['line2'] && Lang::get('home.hero.line2', 'en') === $lang['en']['home']['hero']['line2'] && Lang::get('nav.about', 'en') === $lang['en']['nav']['about'] && Lang::get('meta.about', 'nl') === $lang['nl']['meta']['about']);

    setField($pdo, 'home', 'nl', 'home.hero.cta', 'Nieuwe knoptekst');
    check('Een wijziging in de database wordt gebruikt, alleen in die taal', Lang::get('home.hero.cta', 'nl') === 'Nieuwe knoptekst' && Lang::get('home.hero.cta', 'en') === $lang['en']['home']['hero']['cta']);

    setField($pdo, 'home', 'nl', 'home.hero.cta', "   ");
    check('Een lege waarde valt terug op het taalbestand (nooit een lege knop)', Lang::get('home.hero.cta', 'nl') === $lang['nl']['home']['hero']['cta']);

    setField($pdo, 'home', 'nl', 'home.hero.cta', "x'); DROP TABLE pages;--");
    check('Aanhalingstekens en SQL in een waarde worden gewoon als tekst bewaard', Lang::get('home.hero.cta', 'nl') === "x'); DROP TABLE pages;--" && scalar($pdo, 'SELECT COUNT(*) FROM pages') === 7);
    setField($pdo, 'home', 'nl', 'home.hero.cta', $lang['nl']['home']['hero']['cta']);

    $printsId = (int)$pdo->query("SELECT id FROM pages WHERE page_key = 'prints'")->fetchColumn();
    $homeId = (int)$pdo->query("SELECT id FROM pages WHERE page_key = 'home'")->fetchColumn();
    $pdo->prepare("INSERT INTO page_content (page_id, lang, field_key, field_value) VALUES (?, 'nl', 'home.hero.line1', 'FOUTE PAGINA')")->execute([$printsId]);
    $pdo->prepare("INSERT INTO page_content (page_id, lang, field_key, field_value) VALUES (?, 'nl', 'nav_label', 'GEHACKT')")->execute([$homeId]);
    $pdo->prepare("INSERT INTO page_content (page_id, lang, field_key, field_value) VALUES (?, 'nl', 'niet.bestaand', 'ONBEKEND')")->execute([$homeId]);
    Content::reset();
    check('Een veld van een andere pagina wordt genegeerd', Lang::get('home.hero.line1', 'nl') === $lang['nl']['home']['hero']['line1']);
    check('Een sleutel buiten de paginatypen (menutekst) wordt nooit overschreven', Lang::get('nav_label', 'nl') === $lang['nl']['nav_label'] && Lang::get('niet.bestaand', 'nl') === 'niet.bestaand');

    $bare = newDb($work . '/bare.sqlite', false);
    Content::useConnection($bare);
    check('Database zonder tabellen: geen fout, Lang gebruikt het taalbestand', Lang::get('home.hero.line1', 'nl') === $lang['nl']['home']['hero']['line1'] && Content::override('home.hero.line1', 'nl') === null);
    $empty = $fresh();
    check('Database zonder inhoud: Lang gebruikt het taalbestand', Lang::get('about.intro_1', 'en') === $lang['en']['about']['intro_1'] && Content::override('about.intro_1', 'en') === null);
    check('Ongeldige taalcode geeft geen database-aanroep en geen fout', Content::override('home.hero.line1', '../x') === null);

    // ------------------------------------------------------------ diensten
    echo "\nDiensten (herhaalde onderdelen)\n";
    $configTitles = static fn(string $code): array => array_map(static fn(array $s): string => $s['title'][$code], $placeholder['services']);
    $pdo = $fresh(true);
    check('Diensten uit de database: zes, in de oorspronkelijke volgorde, met tekst', count(PlaceholderContent::services('nl')) === 6 && array_column(PlaceholderContent::services('nl'), 'title') === $configTitles('nl') && PlaceholderContent::services('nl')[0]['text'] === $lang['nl']['services']['items']['architecture']['text']);
    $pdo->exec("UPDATE page_item_translations SET title = 'Architectuur NIEUW' WHERE lang = 'nl' AND item_id = (SELECT id FROM page_items WHERE item_key = 'architecture')");
    Content::reset();
    check('Een gewijzigde dienst verschijnt (alleen in die taal)', PlaceholderContent::services('nl')[0]['title'] === 'Architectuur NIEUW' && PlaceholderContent::services('en')[0]['title'] === $configTitles('en')[0]);
    $pdo->exec("UPDATE page_items SET is_visible = 0 WHERE item_key = 'drone'");
    Content::reset();
    check('Een onzichtbare dienst verdwijnt uit de lijst', count(PlaceholderContent::services('nl')) === 5 && !in_array('drone', array_column(PlaceholderContent::services('nl'), 'key'), true));
    $pdo->exec("UPDATE page_items SET is_visible = 1");
    $pdo->exec("DELETE FROM page_item_translations WHERE lang = 'en' AND item_id = (SELECT id FROM page_items WHERE item_key = 'corporate')");
    Content::reset();
    // Gewijzigd in mijlpaal 2c: de database is de enige bron zodra er diensten in staan. Een dienst zonder vertaling
    // in een taal wordt in die taal overgeslagen; de lijst valt niet meer terug op de standaardlijst (die zou
    // gearchiveerde of verwijderde diensten terugbrengen).
    check('Is een dienst voor een taal niet compleet, dan ontbreekt alleen die dienst in die taal (geen terugval op de standaardlijst)', count(PlaceholderContent::services('en')) === 5 && !in_array('corporate', array_column(PlaceholderContent::services('en'), 'key'), true) && count(PlaceholderContent::services('nl')) === 6);
    $empty = $fresh();
    check('Zonder diensten in de database: de standaardlijst uit de configuratie', array_column(PlaceholderContent::services('nl'), 'title') === $configTitles('nl'));

    // ------------------------------------------------------------ koppeling met de publieke pagina's
    echo "\nPublieke pagina's\n";
    $plain = renderAll($fresh(), $router);
    $seeded = renderAll($fresh(true), $router);
    $nodb = renderAll(newDb($work . '/nodb.sqlite', false), $router);

    $diff = static function (array $a, array $b): array {
        $names = [];
        foreach ($a as $name => $html) {
            if (($b[$name] ?? null) !== $html) {
                $names[] = $name;
            }
        }
        return $names;
    };
    $d = $diff($plain, $seeded);
    check('Gevulde database: alle pagina\'s (NL en EN, ' . count($plain) . ') zijn identiek aan de terugval' . ($d !== [] ? ' - afwijkend: ' . implode(', ', $d) : ''), $d === [] && count($plain) === 16);
    $d = $diff($plain, $nodb);
    check('Database zonder tabellen: alle pagina\'s zijn identiek' . ($d !== [] ? ' - afwijkend: ' . implode(', ', $d) : ''), $d === []);

    $pdo = $fresh(true);
    $pages = new PageController($router);

    setField($pdo, 'home', 'nl', 'home.hero.line1', '<script>alert(1)</script>');
    $html = $pages->show('home', 'nl');
    check('Opgeslagen tekst met HTML wordt veilig weergegeven (geen XSS)', str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html, '<script>alert(1)'));
    setField($pdo, 'home', 'nl', 'home.hero.line1', $lang['nl']['home']['hero']['line1']);

    setField($pdo, 'about', 'nl', 'about.style_text', 'Een eigen stijltekst van Hans.');
    check('Een bewerkt veld verschijnt op de publieke pagina (Over Hans, NL)', str_contains($pages->show('about', 'nl'), 'Een eigen stijltekst van Hans.') && !str_contains($pages->show('about', 'en'), 'Een eigen stijltekst van Hans.'));

    $pdo->exec("UPDATE page_translations SET title = 'Foto-afdrukken' WHERE lang = 'nl' AND page_id = (SELECT id FROM pages WHERE page_key = 'prints')");
    Content::reset();
    $html = $pages->show('prints', 'nl');
    check('Een gewijzigde paginatitel werkt door in kop, titel en menu', str_contains($html, '<h1 class="page-hero__title">Foto-afdrukken</h1>') && str_contains($html, '<title>Foto-afdrukken | Hans Vos Fotografie</title>') && str_contains($pages->show('home', 'nl'), '>Foto-afdrukken</a>'));

    $pdo->exec("UPDATE page_translations SET seo_description = 'Eigen beschrijving voor Google.' WHERE lang = 'en' AND page_id = (SELECT id FROM pages WHERE page_key = 'workshops')");
    Content::reset();
    check('Een gewijzigde meta description werkt door', str_contains($pages->show('workshops', 'en'), '<meta name="description" content="Eigen beschrijving voor Google.">'));

    check('Zonder eigen SEO-titel blijft de standaardtitel', str_contains($pages->show('contact', 'nl'), '<title>Contact | Hans Vos Fotografie</title>'));
    $pdo->exec("UPDATE page_translations SET seo_title = 'Contact opnemen met Hans Vos' WHERE lang = 'nl' AND page_id = (SELECT id FROM pages WHERE page_key = 'contact')");
    Content::reset();
    check('Een eigen SEO-titel vervangt de standaardtitel (alleen in die taal)', str_contains($pages->show('contact', 'nl'), '<title>Contact opnemen met Hans Vos</title>') && str_contains($pages->show('contact', 'en'), '<title>Contact | Hans Vos Fotografie</title>'));

    $pdo->exec("UPDATE page_item_translations SET title = 'Dronebeelden' WHERE lang = 'nl' AND item_id = (SELECT id FROM page_items WHERE item_key = 'drone')");
    Content::reset();
    $services = $pages->show('services', 'nl');
    $home = $pages->show('home', 'nl');
    check('Een gewijzigde dienst werkt door op de dienstenpagina en in het menu, het anker blijft', str_contains($services, '>Dronebeelden</h3>') && str_contains($services, 'id="dronefotografie"') && str_contains($home, '>Dronebeelden</a>'));

    $routeOk = true;
    foreach (['/', '/en/', '/portfolio/', '/over-hans/', '/en/about/', '/diensten/', '/fotoprints/', '/en/prints/', '/workshops/', '/contact/', '/en/contact/'] as $path) {
        $routeOk = $routeOk && $router->match($path)['status'] === 200;
    }
    $legacy = $router->match('/afdrukken/');
    check('Alle bestaande adressen werken nog, ook de oude WordPress-adressen', $routeOk && $legacy['status'] === 301 && $legacy['location'] === '/fotoprints/');
    check('Adressen komen nog uit config/routes.php (slugs uit de database worden pas in 2b gebruikt)', $router->url('prints', 'nl') === '/fotoprints/' && $router->url('about', 'en') === '/en/about/');

    // ------------------------------------------------------------ seed-script: proefrun en migraties
    echo "\nSeed-script: proefrun zonder migraties of wijzigingen\n";
    $script = base_path('scripts/seed-content.php');
    $runScript = static function (array $arguments) use ($script): array {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        $lines = [];
        $code = 0;
        exec($command . ' 2>&1', $lines, $code);
        return ['code' => $code, 'out' => implode("\n", $lines)];
    };
    $fingerprint = static function (string $path): string {
        clearstatcache(true, $path);
        return is_file($path) ? hash_file('sha256', $path) . '|' . filesize($path) . '|' . filemtime($path) : 'ontbreekt';
    };
    $oldMigrations = $work . '/old-migrations';
    mkdir($oldMigrations, 0755, true);
    foreach (['001_initial.sql', '002_cms_foundation.sql'] as $file) {
        copy(base_path('database/migrations/' . $file), $oldMigrations . '/' . $file);
    }
    $makeOld = static function (string $path) use ($oldMigrations): void {
        $connection = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $path]]);
        (new Migrator($connection, 'sqlite', $oldMigrations))->migrate();
    };
    $tablesOf = static fn(PDO $connection): array => $connection->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

    // 1. Database zonder de tabellen van migratie 003
    $old = $work . '/old.sqlite';
    $makeOld($old);
    $before = $fingerprint($old);
    $r = $runScript(['--dry-run', '--database=' . $old]);
    $after = $fingerprint($old);
    check('Proefrun op een database zonder migratie 003: stopt met een foutcode en een duidelijke melding', $r['code'] !== 0 && str_contains($r['out'], 'normale migratie') && str_contains($r['out'], 'Er is niets gewijzigd'));
    check('Proefrun op een niet-bijgewerkte database: het databasebestand is byte voor byte en qua tijdstip ongewijzigd', $before === $after);
    $check = newDb($old, false);
    $applied = $check->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    check('Proefrun voert geen migraties uit: nog steeds twee migraties, geen tabel page_content', (int)$applied === 2 && !in_array('page_content', $tablesOf($check), true));
    $check = null;

    // 2. Database die niet bestaat
    $missingFile = $work . '/bestaat-niet.sqlite';
    $r = $runScript(['--dry-run', '--database=' . $missingFile]);
    check('Proefrun zonder database: foutcode, melding, en het bestand wordt niet aangemaakt', $r['code'] !== 0 && str_contains($r['out'], 'bestaat nog niet') && !is_file($missingFile));

    // 3. Volledig gemigreerde database zonder inhoud
    $full = $work . '/full.sqlite';
    $connection = newDb($full);
    $connection = null;
    $before = $fingerprint($full);
    $r = $runScript(['--dry-run', '--database=' . $full]);
    $after = $fingerprint($full);
    check('Proefrun op een bijgewerkte database: slaagt en toont wat er zou gebeuren', $r['code'] === 0 && str_contains($r['out'], 'Proefrun') && preg_match("/pagina's\\s+7\\s+0/", $r['out']) === 1 && str_contains($r['out'], 'tijdelijke kopie'));
    check('Proefrun op een bijgewerkte database: het databasebestand is ongewijzigd', $before === $after);
    $check = newDb($full, false);
    check('Proefrun heeft geen pagina\'s of velden geschreven', scalar($check, 'SELECT COUNT(*) FROM pages') === 0 && scalar($check, 'SELECT COUNT(*) FROM page_content') === 0 && scalar($check, 'SELECT COUNT(*) FROM page_items') === 0);
    $check = null;

    // 4. Normale uitvoering: wel eerst migreren, daarna seeden
    $r = $runScript(['--database=' . $old]);
    check('Normale uitvoering op een oude database: voert de migraties uit en neemt de inhoud over', $r['code'] === 0 && str_contains($r['out'], 'Inhoud overgenomen'));
    $check = newDb($old, false);
    $versions = $check->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    check('Normale uitvoering: migratie 003 is uitgevoerd en de pagina\'s en velden staan erin', in_array('003_page_content', $versions, true) && scalar($check, 'SELECT COUNT(*) FROM pages') === 7 && scalar($check, 'SELECT COUNT(*) FROM page_content') > 0);
    $check = null;

    // 5. Proefrun op een gevulde database: geen wijzigingen, alles "bestond al"
    $before = $fingerprint($old);
    $r = $runScript(['--dry-run', '--database=' . $old]);
    $after = $fingerprint($old);
    check('Proefrun op een gevulde database: niets nieuw, alles bestond al, bestand ongewijzigd', $r['code'] === 0 && preg_match("/pagina's\\s+0\\s+7/", $r['out']) === 1 && $before === $after);

    // 6. Opties
    $r = $runScript(['--onbekend']);
    check('Een onbekende optie geeft een foutcode', $r['code'] === 1 && str_contains($r['out'], 'Onbekende optie'));
    $r = $runScript(['--dry-run', '--database=relatief.sqlite']);
    check('--database vraagt om een absoluut pad', $r['code'] === 1 && str_contains($r['out'], 'absoluut pad'));

    // ------------------------------------------------------------ structuur
    echo "\nStructuur\n";
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    check('Stijlblad van de publieke site is niet aangeraakt door deze mijlpaal (geen beheerklassen)', !str_contains($css, 'admin-bar'));
    $templatesOk = true;
    foreach (glob(base_path('app/Views/pages/*.php')) ?: [] as $file) {
        $source = (string)file_get_contents($file);
        // Geen directe databasetoegang in templates: ze lezen via t() en de controller.
        if (str_contains($source, 'Database::') || str_contains($source, 'PDO')) {
            $templatesOk = false;
        }
    }
    check('Templates praten niet rechtstreeks met de database', $templatesOk);
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    Content::useConnection(null);
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
