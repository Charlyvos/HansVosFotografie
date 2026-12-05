<?php
declare(strict_types=1);

/**
 * Automatische controles voor het CMS-fundament (mijlpaal 1): migratie 002, beheerders, inloggen,
 * sessies, CSRF, uitloggen en de installatiepagina voor de eerste beheerder.
 * Gebruik: php tests/cms.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * Wat hier NIET getest wordt: de echte PHP-sessiecookie in een browser (zie de handmatige controle in docs/CMS.md).
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Migrator;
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

function newDb(string $path): PDO
{
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $path]]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    return $pdo;
}

function throwsDomain(callable $run): bool
{
    try {
        $run();
    } catch (Throwable $e) {
        return $e instanceof DomainException;
    }
    return false;
}

function count_rows(PDO $pdo, string $sql): int
{
    return (int)$pdo->query($sql)->fetchColumn();
}

$work = sys_get_temp_dir() . '/hansvos-cms-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'local',
    'app' => ['secret' => 'cms-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
]);
AdminUsers::$cost = 4; // alleen in de tests: snel hashen

$goodPassword = 'Zomerwind-4471-boven';
$setupCode = 'test-setup-code-0123456789abcdef';
$counter = 0;
$fresh = static function () use ($work, &$counter): PDO {
    $counter++;
    Session::useMemory();
    return newDb($work . '/t' . $counter . '.sqlite');
};

try {
    // ------------------------------------------------------------ migratie
    echo "Migratie 002\n";
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/m.sqlite']]);
    $migrator = new Migrator($pdo, 'sqlite', base_path('database/migrations'));
    check('Migraties 001 en 002 worden in volgorde uitgevoerd (latere migraties volgen erna)', array_slice($migrator->migrate(), 0, 2) === ['001_initial', '002_cms_foundation']);
    check('Tweede keer uitvoeren doet niets', $migrator->migrate() === []);
    $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    check('users heeft is_active en password_changed_at', in_array('is_active', $columns, true) && in_array('password_changed_at', $columns, true));
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    check('Tabel admin_log bestaat', in_array('admin_log', $tables, true));
    $pdo = null;

    // ------------------------------------------------------------ wachtwoordregels en beheerders
    echo "\nBeheerders\n";
    $pdo = $fresh();
    check('Een goed wachtwoord wordt geaccepteerd', AdminUsers::validate('hans', $goodPassword, $goodPassword) === []);
    check('Wachtwoord korter dan 12 tekens wordt geweigerd', AdminUsers::validate('hans', 'kort', 'kort') !== []);
    check('Wachtwoord langer dan 72 bytes wordt geweigerd', AdminUsers::validate('hans', str_repeat('abcdefgh', 10), str_repeat('abcdefgh', 10)) !== []);
    check('Wachtwoord met de gebruikersnaam erin wordt geweigerd', AdminUsers::validate('hans', 'xxHANSxx-12345678', 'xxHANSxx-12345678') !== []);
    check('Wachtwoord met te weinig verschillende tekens wordt geweigerd', AdminUsers::validate('hans', 'aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaa') !== []);
    check('Twee verschillende wachtwoorden worden geweigerd', AdminUsers::validate('hans', $goodPassword, $goodPassword . 'x') !== []);
    check('Ongeldige gebruikersnamen worden geweigerd', AdminUsers::validate('a b', $goodPassword, $goodPassword) !== [] && AdminUsers::validate('ab', $goodPassword, $goodPassword) !== [] && AdminUsers::validate('Hans', $goodPassword, $goodPassword) !== []);

    $id = AdminUsers::create($pdo, '  Hans ', $goodPassword, "Hans\nVos");
    $row = $pdo->query('SELECT * FROM users WHERE id = ' . $id)->fetch();
    check('Gebruikersnaam wordt getrimd en in kleine letters opgeslagen', $row['username'] === 'hans');
    check('Weergavenaam bevat geen regeleinden', $row['display_name'] === 'Hans Vos');
    check('Wachtwoord is gehasht opgeslagen, nooit leesbaar', $row['password_hash'] !== $goodPassword && !str_contains((string)$row['password_hash'], $goodPassword) && password_verify($goodPassword, (string)$row['password_hash']));
    check('Nieuwe beheerder is actief', (int)$row['is_active'] === 1);
    check('Aanmaken staat in het logboek', count_rows($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'admin_created'") === 1);
    check('Dubbele gebruikersnaam wordt geweigerd', throwsDomain(static fn() => AdminUsers::create($pdo, 'HANS', $goodPassword)));
    check('Met onlyIfEmpty komt er geen tweede beheerder', throwsDomain(static fn() => AdminUsers::create($pdo, 'tweede', $goodPassword, '', true)) && AdminUsers::count($pdo) === 1);
    check('Ongeldige invoer maakt geen beheerder aan', throwsDomain(static fn() => AdminUsers::create($pdo, 'derde', 'kort')) && AdminUsers::count($pdo) === 1);
    check('Het logboek bevat nooit het wachtwoord', count_rows($pdo, "SELECT COUNT(*) FROM admin_log WHERE detail LIKE '%" . $goodPassword . "%'") === 0);

    // ------------------------------------------------------------ CSRF en sessie
    echo "\nCSRF en sessie\n";
    Session::useMemory();
    $token = Csrf::token();
    check('CSRF-token is 64 hexadecimale tekens en blijft gelijk binnen de sessie', preg_match('/^[a-f0-9]{64}$/', $token) === 1 && Csrf::token() === $token);
    check('Het juiste token is geldig', Csrf::valid($token));
    check('Een ander token, leeg, null of een array is ongeldig', !Csrf::valid('x') && !Csrf::valid('') && !Csrf::valid(null) && !Csrf::valid([$token]));
    Csrf::rotate();
    check('Na vernieuwen is het oude token ongeldig', !Csrf::valid($token) && Csrf::token() !== $token);
    check('Het formulierveld bevat het token', str_contains(Csrf::field(), 'name="_csrf"') && str_contains(Csrf::field(), Csrf::token()));

    $options = Session::cookieOptions(true);
    check('Sessiecookie: HttpOnly, SameSite=Strict, Secure bij https, alleen onder /beheer', $options['httponly'] === true && $options['samesite'] === 'Strict' && $options['secure'] === true && $options['path'] === '/beheer' && $options['lifetime'] === 0);
    check('Sessiecookie is niet Secure bij http (lokaal testen)', Session::cookieOptions(false)['secure'] === false);

    Session::useMemory();
    Session::set('uid', 1);
    Session::set('created', 1000);
    Session::set('last', 1000);
    check('Sessie verloopt na te lange inactiviteit', Session::enforceLifetime(1000 + Session::IDLE + 1) === true && Session::get('uid') === null);
    Session::set('uid', 1);
    Session::set('created', 1000);
    Session::set('last', 1000 + 3600);
    check('Sessie verloopt na de maximale duur, ook als er activiteit is', Session::enforceLifetime(1000 + Session::ABSOLUTE + 1) === true && Session::get('uid') === null);
    Session::set('uid', 1);
    Session::set('created', 1000);
    Session::set('last', 1000);
    check('Een actieve sessie blijft en wordt verlengd', Session::enforceLifetime(1060) === false && Session::get('uid') === 1 && Session::get('last') === 1060);

    // ------------------------------------------------------------ inloggen
    echo "\nInloggen\n";
    $pdo = $fresh();
    AdminUsers::create($pdo, 'hans', $goodPassword, 'Hans Vos');
    $auth = new Auth($pdo);
    $r = $auth->attempt('hans', 'verkeerd-wachtwoord-1');
    check('Verkeerd wachtwoord: geweigerd, niet ingelogd', $r['ok'] === false && $r['error'] === 'invalid' && $auth->user() === null);
    $r2 = $auth->attempt('bestaat-niet', $goodPassword);
    check('Onbekende gebruiker geeft dezelfde melding als een verkeerd wachtwoord', $r2 === $r);
    check('Mislukte pogingen staan in het logboek, zonder gebruikersnaam', count_rows($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'login_failed'") === 2 && count_rows($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'login_failed' AND detail IS NOT NULL") === 0);

    $before = Session::regenerations();
    $oldToken = Csrf::token();
    $r = $auth->attempt(' HANS ', $goodPassword);
    $user = $auth->user();
    check('Juiste gegevens: ingelogd (gebruikersnaam niet hoofdlettergevoelig)', $r['ok'] === true && is_array($user) && $user['username'] === 'hans' && $user['name'] === 'Hans Vos');
    check('Bij inloggen krijgt de sessie een nieuw ID', Session::regenerations() === $before + 1);
    check('Bij inloggen krijgt de sessie een nieuw CSRF-token', Csrf::token() !== $oldToken);
    check('Laatste login en logboek zijn bijgewerkt', count_rows($pdo, 'SELECT COUNT(*) FROM users WHERE last_login_at IS NOT NULL') === 1 && count_rows($pdo, "SELECT COUNT(*) FROM admin_log WHERE event = 'login'") === 1);

    $regenerations = Session::regenerations();
    $auth->logout();
    check('Uitloggen wist de sessie en geeft een nieuw sessie-ID', $auth->user() === null && Session::get('uid') === null && Session::regenerations() === $regenerations + 1);

    $pdo = $fresh();
    AdminUsers::create($pdo, 'hans', $goodPassword);
    $auth = new Auth($pdo);
    for ($i = 0; $i < Auth::MAX_ATTEMPTS; $i++) {
        $auth->attempt('hans', 'verkeerd-wachtwoord-' . $i);
    }
    $r = $auth->attempt('hans', $goodPassword);
    check('Na 5 mislukte pogingen is ook het juiste wachtwoord even geblokkeerd', $r['ok'] === false && $r['error'] === 'rate' && $auth->user() === null);

    $pdo = $fresh();
    $id = AdminUsers::create($pdo, 'hans', $goodPassword);
    $pdo->exec('UPDATE users SET is_active = 0 WHERE id = ' . $id);
    $r = (new Auth($pdo))->attempt('hans', $goodPassword);
    check('Een uitgezette beheerder kan niet inloggen', $r['ok'] === false && $r['error'] === 'invalid');

    $pdo = $fresh();
    $id = AdminUsers::create($pdo, 'hans', $goodPassword);
    $auth = new Auth($pdo);
    $auth->attempt('hans', $goodPassword);
    $pdo->exec('UPDATE users SET is_active = 0 WHERE id = ' . $id);
    check('Een ingelogde beheerder die wordt uitgezet verliest meteen toegang', (new Auth($pdo))->user() === null && Session::get('uid') === null);

    // ------------------------------------------------------------ pagina's en routes
    echo "\nBeheerpagina's\n";
    $pdo = $fresh();
    AdminUsers::create($pdo, 'hans', $goodPassword, 'Hans Vos');
    $ctl = new AdminController($pdo);

    $r = $ctl->handle('GET', '/beheer', [], []);
    check('/beheer gaat naar /beheer/', $r['status'] === 301 && $r['location'] === '/beheer/');
    $r = $ctl->handle('GET', '/beheer/inloggen', [], []);
    check('/beheer/inloggen gaat naar /beheer/inloggen/', $r['status'] === 301 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('GET', '/beheer/', [], []);
    check('Dashboard zonder inloggen stuurt naar het inlogformulier', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('GET', '/beheer/bestaat-niet/', [], []);
    check('Onbekende beheerpagina geeft 404', $r['status'] === 404);
    $r = $ctl->handle('DELETE', '/beheer/', [], []);
    check('Andere methoden dan GET en POST geven 405', $r['status'] === 405);

    $r = $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $token = Csrf::token();
    $body = (string)$r['body'];
    check('Inlogformulier: velden, CSRF-token en geen wachtwoordveld als tekst', $r['status'] === 200 && str_contains($body, 'name="username"') && str_contains($body, 'name="password"') && str_contains($body, 'type="password"') && str_contains($body, 'value="' . $token . '"'));
    $headers = implode("\n", $r['headers']);
    check('Beheerpagina\'s: geen cache, noindex, geen inkaderen, CSP', str_contains($headers, 'Cache-Control: no-store') && str_contains($headers, 'X-Robots-Tag: noindex, nofollow') && str_contains($headers, 'X-Frame-Options: DENY') && str_contains($headers, 'Content-Security-Policy:') && str_contains($body, 'name="robots" content="noindex, nofollow"'));
    check('Zonder aangemaakte installatiecode geen link naar de installatie', !str_contains($body, '/beheer/installatie/'));

    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['username' => 'hans', 'password' => $goodPassword]);
    check('Inloggen zonder CSRF-token wordt geweigerd', $r['status'] === 422 && Session::get('uid') === null && str_contains((string)$r['body'], 'verlopen'));
    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => 'verkeerd', 'username' => 'hans', 'password' => $goodPassword]);
    check('Inloggen met een verkeerd CSRF-token wordt geweigerd', $r['status'] === 422 && Session::get('uid') === null);

    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => $token, 'username' => 'hans', 'password' => 'GeheimVerkeerd-998877']);
    check('Verkeerd wachtwoord: foutmelding, het wachtwoord komt niet terug in de pagina', $r['status'] === 422 && str_contains((string)$r['body'], 'Onjuiste gebruikersnaam of wachtwoord.') && !str_contains((string)$r['body'], 'GeheimVerkeerd-998877'));

    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => $token, 'username' => '"><script>alert(1)</script>', 'password' => 'x']);
    check('Ingevoerde gebruikersnaam wordt veilig weergegeven (geen XSS)', !str_contains((string)$r['body'], '<script>alert(1)') && str_contains((string)$r['body'], '&lt;script&gt;'));

    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => $token, 'username' => ['a'], 'password' => ['b']]);
    check('Arrays in plaats van tekst geven een nette fout, geen crash', $r['status'] === 422);

    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => $token, 'username' => 'hans', 'password' => $goodPassword]);
    check('Juiste gegevens: doorsturen naar het dashboard', $r['status'] === 303 && $r['location'] === '/beheer/' && is_int(Session::get('uid')));

    $r = $ctl->handle('GET', '/beheer/', [], []);
    check('Dashboard toont de ingelogde beheerder en een uitlogformulier met token', $r['status'] === 200 && str_contains((string)$r['body'], 'Welkom, Hans Vos') && str_contains((string)$r['body'], 'action="/beheer/uitloggen/"') && str_contains((string)$r['body'], Csrf::token()));
    $r = $ctl->handle('GET', '/beheer/inloggen/', [], []);
    check('Ingelogd: het inlogformulier stuurt door naar het dashboard', $r['status'] === 302 && $r['location'] === '/beheer/');
    $r = $ctl->handle('POST', '/beheer/', [], []);
    check('POST naar het dashboard is niet toegestaan', $r['status'] === 405);

    $r = $ctl->handle('GET', '/beheer/uitloggen/', [], []);
    check('Uitloggen via een gewone link (GET) doet niets', $r['status'] === 302 && is_int(Session::get('uid')));
    $r = $ctl->handle('POST', '/beheer/uitloggen/', [], []);
    check('Uitloggen zonder CSRF-token wordt geweigerd', $r['status'] === 403 && is_int(Session::get('uid')));
    $r = $ctl->handle('POST', '/beheer/uitloggen/', [], ['_csrf' => Csrf::token()]);
    check('Uitloggen met CSRF-token werkt en stuurt naar het inlogformulier', $r['status'] === 303 && $r['location'] === '/beheer/inloggen/' && Session::get('uid') === null);
    $r = $ctl->handle('GET', '/beheer/', [], []);
    check('Na uitloggen is het dashboard weer afgesloten', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');

    // ------------------------------------------------------------ installatie van de eerste beheerder
    echo "\nEerste beheerder via de website\n";
    Config::merge(['admin' => ['setup_code' => '']]);
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $r = $ctl->handle('GET', '/beheer/installatie/', [], []);
    check('Zonder installatiecode in de configuratie is de installatie dicht', $r['status'] === 403 && !str_contains((string)$r['body'], 'name="setup_code"'));
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['setup_code' => '', 'username' => 'hans', 'password' => $goodPassword, 'password_repeat' => $goodPassword]);
    check('Zonder installatiecode kan er niets worden aangemaakt', AdminUsers::count($pdo) === 0 && $r['status'] === 403);
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['setup_code' => '', '_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $goodPassword, 'password_repeat' => $goodPassword]);
    check('Ook met een leeg code-veld en CSRF-token wordt niets aangemaakt', AdminUsers::count($pdo) === 0);

    Config::merge(['admin' => ['setup_code' => 'te-kort']]);
    $r = $ctl->handle('GET', '/beheer/installatie/', [], []);
    check('Een te korte installatiecode (minder dan 24 tekens) telt niet', $r['status'] === 403);

    Config::merge(['admin' => ['setup_code' => $setupCode]]);
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $r = $ctl->handle('GET', '/beheer/inloggen/', [], []);
    check('Zonder beheerders en met code: het inlogscherm wijst naar de installatie', str_contains((string)$r['body'], '/beheer/installatie/'));
    $r = $ctl->handle('GET', '/beheer/installatie/', [], []);
    $token = Csrf::token();
    check('Met code en zonder beheerder: het installatieformulier verschijnt', $r['status'] === 200 && str_contains((string)$r['body'], 'name="setup_code"') && str_contains((string)$r['body'], 'name="password_repeat"') && str_contains((string)$r['body'], $token));
    check('De installatiecode staat niet in de pagina', !str_contains((string)$r['body'], $setupCode));

    $valid = ['_csrf' => $token, 'setup_code' => $setupCode, 'username' => 'Hans', 'display_name' => 'Hans Vos', 'password' => $goodPassword, 'password_repeat' => $goodPassword];

    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['_csrf' => 'x'] + $valid);
    check('Installatie zonder geldig CSRF-token wordt geweigerd', $r['status'] === 422 && AdminUsers::count($pdo) === 0);
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['setup_code' => 'verkeerde-code-verkeerde-code'] + $valid);
    check('Verkeerde installatiecode: geweigerd, niets aangemaakt, code niet in de pagina', $r['status'] === 422 && AdminUsers::count($pdo) === 0 && !str_contains((string)$r['body'], 'verkeerde-code'));
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['password' => 'kort', 'password_repeat' => 'kort'] + $valid);
    check('Te zwak wachtwoord: geweigerd, niets aangemaakt', $r['status'] === 422 && AdminUsers::count($pdo) === 0 && str_contains((string)$r['body'], 'minimaal 12 tekens'));
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['password_repeat' => $goodPassword . 'x'] + $valid);
    check('Verschillende wachtwoorden: geweigerd, niets aangemaakt', $r['status'] === 422 && AdminUsers::count($pdo) === 0);
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['password' => ['a'], 'username' => ['b']] + $valid);
    check('Arrays in plaats van tekst geven een nette fout', $r['status'] === 422 && AdminUsers::count($pdo) === 0);

    $r = $ctl->handle('POST', '/beheer/installatie/', [], $valid);
    check('Alles juist: beheerder aangemaakt en doorgestuurd naar het inlogscherm', $r['status'] === 303 && $r['location'] === '/beheer/inloggen/' && AdminUsers::count($pdo) === 1);
    check('Wachtwoord van de nieuwe beheerder is gehasht', password_verify($goodPassword, (string)$pdo->query('SELECT password_hash FROM users')->fetchColumn()) && !str_contains((string)$pdo->query('SELECT password_hash FROM users')->fetchColumn(), $goodPassword));
    $r = $ctl->handle('GET', '/beheer/inloggen/', [], []);
    check('Het inlogscherm meldt dat de beheerder is aangemaakt, zonder link naar de installatie', str_contains((string)$r['body'], 'De beheerder is aangemaakt') && !str_contains((string)$r['body'], '/beheer/installatie/'));
    $r = $ctl->handle('GET', '/beheer/installatie/', [], []);
    check('Zodra er een beheerder is, bestaat de installatiepagina niet meer', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['username' => 'tweede'] + $valid);
    check('Een tweede beheerder via de installatie is niet mogelijk', AdminUsers::count($pdo) === 1 && $r['status'] === 302);
    $r = $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $goodPassword]);
    check('De nieuwe beheerder kan inloggen', $r['status'] === 303 && is_int(Session::get('uid')));

    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $ctl->handle('GET', '/beheer/installatie/', [], []);
    $token = Csrf::token();
    for ($i = 0; $i < 5; $i++) {
        $ctl->handle('POST', '/beheer/installatie/', [], ['_csrf' => $token, 'setup_code' => 'fout-' . $i . '-fout-fout-fout-fout', 'username' => 'hans', 'password' => $goodPassword, 'password_repeat' => $goodPassword]);
    }
    $r = $ctl->handle('POST', '/beheer/installatie/', [], ['_csrf' => $token, 'setup_code' => $setupCode, 'username' => 'hans', 'password' => $goodPassword, 'password_repeat' => $goodPassword]);
    check('Na 5 foute installatiecodes is de installatie tijdelijk geblokkeerd', $r['status'] === 429 && AdminUsers::count($pdo) === 0);

    // ------------------------------------------------------------ bestanden en structuur
    echo "\nStructuur\n";
    check('Stijlblad van het beheer bestaat en staat los van de publieke site', is_file(base_path('public/assets/css/admin.css')));
    $views = true;
    foreach (['layout', 'login', 'setup', 'dashboard', 'notice'] as $view) {
        $views = $views && is_file(base_path('app/Views/admin/' . $view . '.php'));
    }
    check('Alle beheerviews bestaan', $views);

    $usesSession = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $source = (string)file_get_contents($file->getPathname());
            if (str_contains($source, 'session_start(') || str_contains($source, '$_SESSION')) {
                $usesSession[] = $file->getFilename();
            }
        }
    }
    check('Alleen Session.php gebruikt PHP-sessies (de publieke site blijft sessieloos)', $usesSession === ['Session.php']);
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    check('Het stijlblad van de publieke site is niet aangeraakt (geen beheerklassen)', !str_contains($css, 'admin-bar') && !str_contains($css, 'panel--narrow'));
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
