<?php
declare(strict_types=1);

/**
 * Nulmeting en regressiecontrole van de publieke website.
 *
 *   php tests/baseline.php --write   legt de uitvoer van alle publieke pagina's vast in tests/baseline/
 *   php tests/baseline.php --check   vergelijkt de huidige uitvoer met die nulmeting
 *
 * Doe --write VOORDAT je de wijzigingen van mijlpaal 2a aanbrengt, op de code zoals die nu staat.
 * Dit bestand gebruikt alleen onderdelen die er al waren, dus het werkt op de oude code.
 *
 * Wat er vergeleken wordt: de HTML van elke pagina in NL en EN, de 404-pagina, de contactpagina met
 * onderwerp en bevestiging, robots.txt en sitemap.xml. Waarden die bij elk verzoek anders zijn
 * (het formuliertoken en het versienummer achter stijlbladen en foto's) worden vooraf onderdrukt,
 * zodat alleen echte verschillen als fout tellen.
 *
 * Bij --check wordt de site in drie toestanden gecontroleerd; alle drie moeten exact de nulmeting opleveren:
 *   plain   database zonder inhoud (de site valt terug op lang/*.php)
 *   seeded  database na scripts/seed-content.php (de site leest uit de database)
 *   nodb    database zonder tabellen
 *
 * Alles draait in een tijdelijke map met een eigen database. De echte database wordt niet gebruikt.
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Router;
use App\Core\Seo;

const BASELINE_LANGS = ['nl', 'en'];

/** Haalt waarden weg die bij elk verzoek anders zijn. */
function baselineNormalize(string $html): string
{
    $html = str_replace("\r\n", "\n", $html);
    $html = (string)preg_replace('/(name="ft" value=")[^"]*(")/', '$1TOKEN$2', $html);
    $html = (string)preg_replace('/\?v=\d+/', '?v=0', $html);
    return $html;
}

/** @return array<string, string> */
function baselineRender(): array
{
    $router = Router::fromConfig();
    $pages = new PageController($router);
    $routesFile = base_path('config/routes.php');
    $routes = (array)require $routesFile;
    $out = [];

    foreach (BASELINE_LANGS as $lang) {
        foreach (array_keys($routes) as $key) {
            $out[$key . '.' . $lang] = baselineNormalize($pages->show((string)$key, $lang));
        }
        $out['404.' . $lang] = baselineNormalize($pages->notFound($lang));
    }

    $subject = $pages->handle('contact', 'nl', ['onderwerp' => 'print']);
    $out['contact-onderwerp.nl'] = baselineNormalize((string)$subject['body']);
    $subject = $pages->handle('contact', 'en', ['subject' => 'workshop']);
    $out['contact-onderwerp.en'] = baselineNormalize((string)$subject['body']);
    $sent = $pages->handle('contact', 'nl', ['verzonden' => '1']);
    $out['contact-verzonden.nl'] = baselineNormalize((string)$sent['body']);
    $sent = $pages->handle('contact', 'en', ['sent' => '1']);
    $out['contact-verzonden.en'] = baselineNormalize((string)$sent['body']);

    $out['robots.txt'] = Seo::robots();
    $out['sitemap.xml'] = Seo::sitemap($router, $routesFile);
    return $out;
}

/** Eerste verschil tussen twee teksten, leesbaar. */
function baselineDiff(string $expected, string $actual): string
{
    $a = explode("\n", $expected);
    $b = explode("\n", $actual);
    $max = max(count($a), count($b));
    $different = 0;
    $first = null;
    for ($i = 0; $i < $max; $i++) {
        if (($a[$i] ?? null) !== ($b[$i] ?? null)) {
            $different++;
            $first ??= $i;
        }
    }
    if ($first === null) {
        return '';
    }
    $cut = static fn(?string $line): string => $line === null ? '(regel ontbreekt)' : mb_substr(trim($line), 0, 160);
    return sprintf(
        "      %d afwijkende regel(s); eerste op regel %d\n        nulmeting: %s\n        nu:        %s",
        $different,
        $first + 1,
        $cut($a[$first] ?? null),
        $cut($b[$first] ?? null)
    );
}

function baselineRemove(string $directory): void
{
    foreach (glob(rtrim($directory, '/') . '/*') ?: [] as $file) {
        is_dir($file) ? baselineRemove($file) : @unlink($file);
    }
    @rmdir($directory);
}

// ---------------------------------------------------------------- kindproces: een toestand renderen

$mode = null;
$scenario = null;
$outFile = null;
$force = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--write' || $argument === '--check') {
        $mode = $argument;
    } elseif ($argument === '--force') {
        $force = true;
    } elseif (str_starts_with($argument, '--render=')) {
        $scenario = substr($argument, 9);
    } elseif (str_starts_with($argument, '--out=')) {
        $outFile = substr($argument, 6);
    } else {
        fwrite(STDERR, "Onbekende optie: {$argument}\n");
        exit(1);
    }
}

if ($scenario !== null) {
    if ($outFile === null || !in_array($scenario, ['plain', 'seeded', 'nodb'], true)) {
        fwrite(STDERR, "Ongeldig verzoek.\n");
        exit(1);
    }
    $work = dirname($outFile);
    Config::merge([
        'env' => 'production',
        'noindex' => true,
        'site_url' => 'https://example.test',
        'app' => ['secret' => 'baseline-secret-0123456789'],
        'contact' => ['email' => '', 'phone' => '', 'address' => ''],
        'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
        'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/' . $scenario . '.sqlite']],
    ]);
    $pdo = Database::connection();
    if ($scenario !== 'nodb') {
        (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    }
    if ($scenario === 'seeded') {
        if (!class_exists('App\\Core\\ContentSeeder')) {
            fwrite(STDERR, "ContentSeeder bestaat niet.\n");
            exit(3);
        }
        $seeder = 'App\\Core\\ContentSeeder';
        (new $seeder($pdo))->run();
    }
    file_put_contents($outFile, json_encode(baselineRender(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    exit(0);
}

// ---------------------------------------------------------------- hoofdproces

if ($mode === null) {
    fwrite(STDERR, "Gebruik: php tests/baseline.php --write | --check\n");
    exit(1);
}

$baselineDir = __DIR__ . '/baseline';
$manifestFile = $baselineDir . '/manifest.json';

/** @return array<string, string> */
function baselineRun(string $scenario): array
{
    $work = sys_get_temp_dir() . '/hansvos-baseline-' . bin2hex(random_bytes(4));
    mkdir($work, 0755, true);
    $out = $work . '/result.json';
    try {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
            . ' --render=' . escapeshellarg($scenario) . ' --out=' . escapeshellarg($out) . ' 2>&1';
        $lines = [];
        $code = 0;
        exec($command, $lines, $code);
        if ($code !== 0 || !is_file($out)) {
            throw new RuntimeException("Toestand '{$scenario}' kon niet worden gerenderd (code {$code}):\n" . implode("\n", $lines));
        }
        $data = json_decode((string)file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
        return is_array($data) ? array_map('strval', $data) : [];
    } finally {
        baselineRemove($work);
    }
}

try {
    if ($mode === '--write') {
        if (is_file($manifestFile) && !$force) {
            fwrite(STDERR, "Er bestaat al een nulmeting in tests/baseline/. Een nulmeting hoort van de oorspronkelijke code te zijn.\n"
                . "Wil je hem toch opnieuw maken, gebruik dan --force.\n");
            exit(1);
        }
        $pages = baselineRun('plain');
        if (!is_dir($baselineDir) && !mkdir($baselineDir, 0755, true) && !is_dir($baselineDir)) {
            throw new RuntimeException('Map tests/baseline kan niet worden aangemaakt.');
        }
        $manifest = [];
        foreach ($pages as $name => $html) {
            file_put_contents($baselineDir . '/' . $name . '.html', $html);
            $manifest[$name] = hash('sha256', $html);
        }
        ksort($manifest);
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        printf("Nulmeting vastgelegd: %d pagina's in tests/baseline/.\n", count($pages));
        exit(0);
    }

    // --check
    if (!is_file($manifestFile)) {
        fwrite(STDERR, "Geen nulmeting gevonden. Draai eerst: php tests/baseline.php --write (op de oorspronkelijke code).\n");
        exit(1);
    }
    $manifest = (array)json_decode((string)file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
    $baseline = [];
    foreach ($manifest as $name => $hash) {
        $file = $baselineDir . '/' . $name . '.html';
        $html = is_file($file) ? (string)file_get_contents($file) : null;
        if ($html === null || hash('sha256', $html) !== $hash) {
            throw new RuntimeException("De nulmeting is beschadigd of onvolledig: {$name}. Maak hem opnieuw van de oorspronkelijke code.");
        }
        $baseline[(string)$name] = $html;
    }

    $failures = 0;
    $total = 0;
    $scenarios = ['plain' => 'Database zonder inhoud (terugval op taalbestanden)', 'nodb' => 'Database zonder tabellen'];
    if (class_exists('App\\Core\\ContentSeeder')) {
        $scenarios = ['plain' => $scenarios['plain'], 'seeded' => 'Database na het overnemen van de inhoud (seed)', 'nodb' => $scenarios['nodb']];
    } else {
        echo "Let op: ContentSeeder ontbreekt, de toestand 'seeded' wordt overgeslagen.\n\n";
    }

    foreach ($scenarios as $scenario => $label) {
        echo $label, "\n";
        $now = baselineRun($scenario);
        $names = array_unique(array_merge(array_keys($baseline), array_keys($now)));
        sort($names);
        foreach ($names as $name) {
            $total++;
            if (!isset($now[$name]) || !isset($baseline[$name])) {
                $failures++;
                echo '  MISLUKT ', $name, ' (', isset($now[$name]) ? 'niet in de nulmeting' : 'ontbreekt nu', ")\n";
                continue;
            }
            if ($now[$name] === $baseline[$name]) {
                echo '  ok      ', $name, "\n";
            } else {
                $failures++;
                echo '  MISLUKT ', $name, "\n", baselineDiff($baseline[$name], $now[$name]), "\n";
            }
        }
        echo "\n";
    }

    echo $failures === 0
        ? "Alles identiek aan de nulmeting ({$total} vergelijkingen).\n"
        : "{$failures} van {$total} vergelijkingen wijken af van de nulmeting.\n";
    exit($failures === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "\nFout: " . $e->getMessage() . "\n");
    exit(1);
}
