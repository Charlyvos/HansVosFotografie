<?php
declare(strict_types=1);

/** Uploaden, portfolio archiveren en de fotokiezer. Gebruikt een tijdelijke database en mediamap. */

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
use App\Core\PhotoUploader;
use App\Core\Session;
use App\Models\Portfolio;

$total = 0;
$failures = 0;
function check(string $name, bool $ok): void
{
    global $total, $failures;
    $total++;
    $failures += $ok ? 0 : 1;
    echo ($ok ? '  ok      ' : '  MISLUKT ') . $name . "\n";
}

$work = sys_get_temp_dir() . '/hansvos-upload-' . bin2hex(random_bytes(4));
mkdir($work . '/media', 0755, true);

/** Maakt een testafbeelding en geeft het pad. */
function picture(int $w, int $h, string $type = 'webp', int $shade = 90): string
{
    global $work;
    $image = imagecreatetruecolor($w, $h);
    imagefilledrectangle($image, 0, 0, $w, $h, (int)imagecolorallocate($image, $shade, 120, 160));
    $path = $work . '/' . bin2hex(random_bytes(6));
    match ($type) {
        'webp' => imagewebp($image, $path, 82),
        'jpeg' => imagejpeg($image, $path, 92),
        'png' => imagepng($image, $path),
    };
    return $path;
}

/** @return array<int, string> */
function set3(string $type = 'webp', int $shade = 90): array
{
    return [640 => picture(640, 427, $type, $shade), 1280 => picture(1280, 853, $type, $shade), 2000 => picture(2000, 1333, $type, $shade)];
}

try {
    Config::merge(['db' => ['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]]);
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    foreach ([[1, 1, 'Zichtbaar', 'zichtbaar'], [2, 0, 'Websitebeelden', 'websitebeelden']] as [$id, $visible, $title, $slug]) {
        $pdo->exec("INSERT INTO categories (id, sort_order, is_visible) VALUES ($id, $id, $visible)");
        foreach (['nl', 'en'] as $lang) {
            $pdo->exec("INSERT INTO category_translations (category_id, lang, title, slug) VALUES ($id, '$lang', '$title', '$slug')");
        }
    }
    $count = static fn(string $sql): int => (int)$pdo->query($sql)->fetchColumn();
    $files = static fn(): array => array_values(array_diff(scandir($work . '/media'), ['.', '..']));
    $uploader = new PhotoUploader($pdo, $work . '/media');
    $meta = static fn(array $extra = []): array => $extra + ['category' => '1', 'name' => 'Oude molen.jpg', 'width' => '6000', 'height' => '4000', 'bytes' => '5000000', 'sha256' => str_repeat('a', 64), 'year' => '2023'];
    $refused = static function (array $m, array $f) use ($uploader): bool {
        try {
            $uploader->store($m, $f);
        } catch (DomainException) {
            return true;
        }
        return false;
    };

    echo "Uploaden\n";
    $source = set3();
    $sourceHash = md5_file($source[2000]);
    $first = $uploader->store($meta(), $source);
    $row = $pdo->query('SELECT * FROM photos WHERE id = ' . $first['id'])->fetch(PDO::FETCH_ASSOC);
    check('Een foto wordt toegevoegd met drie WebP-bestanden', $first['status'] === 'added' && count($files()) === 3);
    check('Metadata van het origineel en opnamejaar zijn vastgelegd', (int)$row['original_width'] === 6000 && (int)$row['photo_year'] === 2023 && $row['original_filename'] === 'Oude molen.jpg' && (int)$row['width'] === 2000 && (int)$row['height'] === 1333);
    check('Schone WebP wordt ongewijzigd bewaard', md5_file($work . '/media/' . $row['file_key'] . '-2000.webp') === $sourceHash);
    check('Gekoppeld aan de gekozen categorie, met titel in beide talen', $count('SELECT COUNT(*) FROM photo_category WHERE category_id = 1') === 1 && $count('SELECT COUNT(*) FROM photo_translations') === 2);
    $again = $uploader->store($meta(['category' => '2']), set3());
    check('Dezelfde foto nogmaals: gemeld, niets toegevoegd of gewijzigd', $again['status'] === 'duplicate' && $again['id'] === $first['id'] && count($files()) === 3 && $count('SELECT COUNT(*) FROM photo_category') === 1);
    $hashBefore = md5_file($work . '/media/' . $row['file_key'] . '-640.webp');
    $second = $uploader->store($meta(['sha256' => str_repeat('a', 12) . str_repeat('b', 52)]), set3('webp', 200));
    check('Zelfde naam en sleutel: nieuwe bestandsnaam, bestaand bestand niet overschreven', $second['status'] === 'added' && count($files()) === 6 && md5_file($work . '/media/' . $row['file_key'] . '-640.webp') === $hashBefore);
    $jpeg = $uploader->store($meta(['sha256' => str_repeat('c', 64), 'name' => 'safari.jpg', 'category' => '2']), set3('jpeg'));
    $key = (string)$pdo->query('SELECT file_key FROM photos WHERE id = ' . $jpeg['id'])->fetchColumn();
    check('Terugval: JPEG uit de browser wordt WebP, ook in een verborgen categorie', getimagesize($work . '/media/' . $key . '-640.webp')[2] === IMAGETYPE_WEBP);
    $small = $uploader->store($meta(['sha256' => str_repeat('d', 64), 'name' => 'klein.png']), [500 => picture(500, 300, 'png')]);
    check('Kleine foto: een formaat, niet vergroot', $small['status'] === 'added');

    echo "\nWeigeren\n";
    $before = [count($files()), $count('SELECT COUNT(*) FROM photos')];
    $new = ['sha256' => str_repeat('e', 64)];
    file_put_contents($work . '/fake', '<?php echo 1;');
    check('Geen afbeelding', $refused($meta($new), [640 => $work . '/fake']));
    $broken = picture(640, 427);
    file_put_contents($broken, substr((string)file_get_contents($broken), 0, 40));
    check('Beschadigde WebP', $refused($meta($new), [640 => $broken]));
    $big = picture(640, 427);
    file_put_contents($big, str_repeat('0', PhotoUploader::MAX_VARIANT_BYTES + 1), FILE_APPEND);
    check('Te groot webformaat', $refused($meta($new), [640 => $big]));
    check('Te groot origineel', $refused($meta($new + ['bytes' => (string)(PhotoUploader::MAX_ORIGINAL_BYTES + 1)]), set3()));
    check('Onvolledige set formaten', $refused($meta($new), [2000 => picture(2000, 1333)]));
    check('Breder dan 2000 px (origineel)', $refused($meta($new), [640 => picture(640, 427), 1280 => picture(1280, 853), 3000 => picture(3000, 2000)]));
    check('Breedte klopt niet met de opgave', $refused($meta($new), [640 => picture(600, 400)]));
    check('Onbekende categorie', $refused($meta($new + ['category' => '99']), set3()));
    check('Geen categorie', $refused($meta($new + ['category' => '']), set3()));
    check('Verkeerde extensie', $refused($meta($new + ['name' => 'x.php']), set3()));
    check('Na weigeren geen bestanden of rijen erbij', $before === [count($files()), $count('SELECT COUNT(*) FROM photos')]);
    $withJunk = (string)file_get_contents(picture(640, 427));
    check('WebP met extra gegevens geldt niet als schoon', PhotoUploader::isCleanWebp($withJunk) && !PhotoUploader::isCleanWebp($withJunk . 'x'));
    $pdo->exec("CREATE TRIGGER stop BEFORE INSERT ON photo_category BEGIN SELECT RAISE(ABORT, 'x'); END");
    try {
        $uploader->store($meta($new), set3());
        $rolledBack = false;
    } catch (PDOException) {
        $rolledBack = $before === [count($files()), $count('SELECT COUNT(*) FROM photos')];
    }
    $pdo->exec('DROP TRIGGER stop');
    check('Databasefout: geen halve foto (bestanden en rij teruggedraaid)', $rolledBack);

    echo "\nRoute, toegang en CSRF\n";
    Session::useMemory();
    AdminUsers::$cost = 4;
    $ctl = new AdminController($pdo, static fn(string $p): bool => true, $work . '/media');
    $send = static function (array $post, array $variants) use ($ctl): array {
        $f = ['tmp_name' => $variants, 'error' => array_map(static fn(): int => UPLOAD_ERR_OK, $variants)];
        return $ctl->handle('POST', '/beheer/media/upload/', [], $post, ['variant' => $f]);
    };
    check('Niet ingelogd: 401', $send($meta($new), set3())['status'] === 401);
    AdminUsers::create($pdo, 'hans', 'een-lang-testwachtwoord-1', 'Hans');
    $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => 'een-lang-testwachtwoord-1']);
    check('Zonder CSRF-token: 403', $send($meta($new), set3())['status'] === 403);
    check('GET op de uploadroute: 405', $ctl->handle('GET', '/beheer/media/upload/', [], [])['status'] === 405);
    $reply = $send($meta($new) + [Csrf::FIELD => Csrf::token()], set3());
    check('Met token: toegevoegd (JSON)', $reply['status'] === 200 && $reply['json']['status'] === 'added');
    $overview = (string)$ctl->handle('GET', '/beheer/media/', ['categorie' => '1'], [])['body'];
    check('De upload staat in de mediabibliotheek', str_contains($overview, 'href="/beheer/media/' . $reply['json']['id'] . '/"') && str_contains($overview, 'data-upload'));

    echo "\nPortfolio archiveren\n";
    $id = $first['id'];
    $publicIds = static fn(): array => array_column(Portfolio::tabs('nl', $pdo)[0]['photos'], 'id');
    $url = '/beheer/portfolio/' . $id . '/actie/';
    check('Bestaande foto\'s staan actief in het portfolio', in_array($id, $publicIds(), true));
    check('Archiveren zonder CSRF-token wijzigt niets', $ctl->handle('POST', $url, [], ['action' => 'archive'])['status'] === 403 && in_array($id, $publicIds(), true));
    $linksBefore = $count('SELECT COUNT(*) FROM photo_category');
    $r = $ctl->handle('POST', $url, [], ['action' => 'archive', Csrf::FIELD => Csrf::token()]);
    check('Archiveren haalt de foto van de publieke portfoliopagina', $r['status'] === 303 && !in_array($id, $publicIds(), true));
    $media = new MediaAdmin($pdo);
    check('De foto, koppeling en mediastatus blijven behouden', $count('SELECT COUNT(*) FROM photo_category') === $linksBefore && in_array($id, array_column($media->listing([], 100)['rows'], 'id'), true) && isset(Portfolio::images([$id], $pdo)[$id]));
    $archived = (string)$ctl->handle('GET', '/beheer/portfolio/', ['status' => 'gearchiveerd'], [])['body'];
    check('Gearchiveerde items zijn te bekijken', str_contains($archived, 'Weer activeren') && str_contains($archived, $url));
    check('Verborgen categorieen horen niet bij het portfolio', !in_array($jpeg['id'], array_column($media->listing(['status' => 'alle'], 100, true)['rows'], 'id'), true));
    $ctl->handle('POST', $url, [], ['action' => 'restore', Csrf::FIELD => Csrf::token()]);
    check('Weer activeren zet de foto terug', in_array($id, $publicIds(), true));
    $old = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
    $old->exec('CREATE TABLE photos (id INTEGER, archived_at TEXT)');
    check('Zonder migratie 007 herkent de site dat er nog geen archief is', !Portfolio::hasItemArchive($old) && Portfolio::hasItemArchive($pdo));
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    foreach (glob($work . '/{,*/}{,.}*', GLOB_BRACE) ?: [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    @rmdir($work . '/media');
    @rmdir($work);
}
echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
