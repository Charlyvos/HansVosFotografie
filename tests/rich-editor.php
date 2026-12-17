<?php
declare(strict_types=1);

/**
 * Automatische controles voor milestone 2.1: fundament van de rich-texteditor (public/assets/js/admin-rich.js, admin.css,
 * profielen L en V in App\Core\Rich, activering via data-rich in de pagina-editor, CSP) en het behoud van alles wat er al was.
 * Gebruik: php tests/rich-editor.php   (of: bash scripts/dev.sh test)
 *
 * Er zijn in milestone 2.1 nog GEEN actieve rich-textvelden: config/rich_text.php is leeg. Waar deze test een veld activeert,
 * gebeurt dat alleen in het geheugen met Rich::useFields(). Het gedrag van het JavaScript zelf (activatie, profielen, veilig
 * laden en plakken, linkpaneel) test je met tests/js/admin-rich.test.js (Node + jsdom, optioneel). De weergave en het echte
 * bewerken in een browser kan geen van beide dekken: zie de handmatige controle in docs/RICH_TEXT.md.
 * Draait los van de echte database: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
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
use App\Core\Rich;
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

$work = sys_get_temp_dir() . '/hansvos-richeditor-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'rich-editor-test-secret-0123456789'],
    'admin' => ['setup_code' => ''],
    'contact' => ['email' => '', 'phone' => '', 'address' => ''],
    'social' => ['youtube' => '', 'instagram' => '', 'linkedin' => ''],
    'db' => ['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/main.sqlite']],
]);
AdminUsers::$cost = 4;
$good = 'Zomerwind-4471-boven';
$counter = 0;

$fresh = static function () use ($work, &$counter): PDO {
    $counter++;
    Session::useMemory();
    $pdo = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => $work . '/t' . $counter . '.sqlite']]);
    (new Migrator($pdo, 'sqlite', base_path('database/migrations')))->migrate();
    (new ContentSeeder($pdo))->run();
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
$schema = Content::schema();
$router = Router::fromConfig();
$headersOf = static fn(array $r): string => implode("\n", $r['headers']);
$inlineScript = static fn(string $html): bool => preg_match('/<script(?![^>]*\bsrc=)/i', $html) === 1;

try {
    // ------------------------------------------------------------ bestanden
    echo "Bestanden en statische controle van het script\n";
    $jsFile = base_path('public/assets/js/admin-rich.js');
    $js = is_file($jsFile) ? (string)file_get_contents($jsFile) : '';
    $adminCss = (string)file_get_contents(base_path('public/assets/css/admin.css'));
    check('admin-rich.js bestaat en is een los bestand in public/assets/js', strlen($js) > 5000);
    check('admin.css bevat de editorstijlen: toolbar, actieve knop, tekstvak, linkpaneel, teller, mobiel', str_contains($adminCss, '.rich-editor__toolbar') && str_contains($adminCss, '.rich-editor__button[aria-pressed="true"]') && str_contains($adminCss, '.rich-editor__area') && str_contains($adminCss, '.rich-editor__link') && str_contains($adminCss, '.rich-editor__count') && str_contains($adminCss, '@media (max-width: 36em)'));
    check('De editorstijlen hebben een zichtbare focusstatus', str_contains($adminCss, '.rich-editor__area:focus') && str_contains($adminCss, '.rich-editor:focus-within'));
    $forbidden = [];
    foreach (['/\.innerHTML\s*[+]?=(?!=)/' => 'innerHTML toewijzen', '/\.outerHTML\s*=/' => 'outerHTML toewijzen', '/insertAdjacentHTML/' => 'insertAdjacentHTML', '/document\.write/' => 'document.write', '/\beval\s*\(/' => 'eval', '/new\s+Function/' => 'new Function', '/\bfetch\s*\(/' => 'fetch', '/XMLHttpRequest/' => 'XMLHttpRequest', '/sendBeacon/' => 'sendBeacon', '/\b(prompt|alert|confirm)\s*\(/' => 'browserdialoog', '/localStorage|sessionStorage|document\.cookie/' => 'browseropslag', '/setAttribute\(\s*.style/' => 'inline stijl', '/\.cssText|\.style\.[a-zA-Z]+\s*=/' => 'stijl zetten', '/createElement\(\s*.script/' => 'script aanmaken', '/importScripts|\bimport\s*\(/' => 'dynamisch laden'] as $pattern => $label) {
        if (preg_match($pattern, $js) === 1) {
            $forbidden[] = $label;
        }
    }
    check('Het script zet nooit HTML-tekst in de pagina en doet geen netwerkverzoeken, dialogen of opslag' . ($forbidden !== [] ? ' (mis: ' . implode(', ', $forbidden) . ')' : ''), $forbidden === []);
    check('Geplakte en geladen inhoud gaat via een inert DOMParser-document en wordt knoop voor knoop opnieuw opgebouwd', substr_count($js, 'new DOMParser()') >= 2 && str_contains($js, 'document.createElement') && str_contains($js, 'createTextNode') && str_contains($js, "event.preventDefault();\n            var data = event.clipboardData;"));
    check('Alleen bij plakken wordt een HTML-tekenreeks ingevoegd (insertHTML), en die is uit eigen knopen opgebouwd', substr_count($js, "'insertHTML'") === 1 && str_contains($js, 'convert(new DOMParser().parseFromString(html'));
    check('De textarea blijft het canonieke veld: id en name worden niet gewijzigd, er is geen tweede formulierveld', !preg_match('/textarea\.(id|name)\s*=/', $js) && !str_contains($js, "type = 'hidden'") && !str_contains($js, 'createElement(\'textarea\')') && str_contains($js, 'textarea.value = clean.innerHTML'));
    check('Synchronisatie bij typen, bij verlaten en bij verzenden van het formulier', str_contains($js, "area.addEventListener('input', sync)") && str_contains($js, "area.addEventListener('blur', sync)") && str_contains($js, "form.addEventListener('submit', sync)"));
    check('Sneltoetsen Ctrl/Cmd+B, I en K, en een eigen linkpaneel (geen browserprompt)', str_contains($js, 'event.ctrlKey || event.metaKey') && str_contains($js, "key === 'b'") && str_contains($js, "key === 'i'") && str_contains($js, "key === 'k'") && str_contains($js, 'rich-editor__link'));
    check('Nieuw tabblad staat standaard uit en gebruikt rel="noopener noreferrer"', str_contains($js, 'blank.checked = existing ? existing.getAttribute') && str_contains($js, ': false;') && str_contains($js, "'noopener noreferrer'"));
    check('Beide profielen zijn aanwezig: L zonder koppen en lijsten, V met', str_contains($js, 'L: { headings: false, lists: false }') && str_contains($js, 'V: { headings: true, lists: true }'));
    check('Terugval: zonder ondersteuning of bij een fout blijft de textarea zichtbaar', str_contains($js, 'if (!supported) { return; }') && str_contains($js, 'fields[i].hidden = false'));

    // ------------------------------------------------------------ configuratie en profielen
    echo "\nConfiguratie en profielen\n";
    Rich::useFields(null);
    check('config/rich_text.php bevat sinds ronde 2 alleen de twee contactteksten (profiel L)', array_keys(Rich::fields()) === ['contact_page.intro', 'contact_page.area_text'] && Rich::profile('contact_page.intro') === 'L' && Rich::profile('about.intro_1') === null && !Rich::isRichField('about.intro_1'));
    Rich::useFields(['about.intro_1', 'about.style_text']);
    check('Een gewone lijst met sleutels werkt nog (milestone 1) en krijgt het beperkte profiel L', Rich::isRichField('about.intro_1') && Rich::profile('about.intro_1') === 'L' && Rich::profile('about.style_text') === 'L' && array_keys(Rich::fields()) === ['about.intro_1', 'about.style_text']);
    Rich::useFields(['about.intro_1' => 'L', 'about.style_text' => 'V', 'about.drone_text' => 'X', 'about.area_text' => 5, '' => 'V', 7 => '']);
    check('Een map sleutel => profiel stelt L of V per veld in; een ongeldig profiel wordt L; lege of onbruikbare sleutels vervallen', Rich::profile('about.intro_1') === 'L' && Rich::profile('about.style_text') === 'V' && Rich::profile('about.drone_text') === 'L' && Rich::profile('about.area_text') === 'L' && count(Rich::fields()) === 4 && Rich::profile('onbekend') === null);
    check('De twee profielen zijn vastgelegd', Rich::PROFILES === ['L', 'V'] && Rich::DEFAULT_PROFILE === 'L');
    Rich::useFields(null);
    check('Terug naar het configuratiebestand (de twee contactteksten)', array_keys(Rich::fields()) === ['contact_page.intro', 'contact_page.area_text']);

    // ------------------------------------------------------------ pagina-editor zonder rich-textvelden
    echo "\nPagina-editor zonder rich-textvelden (de situatie van milestone 2.1)\n";
    $pdo = $fresh();
    $ctl = $loggedIn($pdo);
    $plainOk = true;
    $detail = '';
    foreach (array_keys($schema) as $page) {
        if ($page === 'contact') {
            continue; // sinds ronde 2 heeft de contactpagina twee rich-textvelden (getest in tests/ronde2.php)
        }
        foreach (['nl', 'en'] as $lang) {
            $r = $ctl->handle('GET', '/beheer/paginas/' . $page . '/' . $lang . '/', [], []);
            $html = (string)$r['body'];
            $strict = !str_contains($headersOf($r), 'script-src') && !str_contains($headersOf($r), 'connect-src') && str_contains($headersOf($r), "default-src 'none'; style-src 'self';");
            $longtext = 0;
            foreach ($schema[$page]['fields'] as $field) {
                $longtext += $field['type'] === 'longtext' ? 1 : 0;
            }
            if ($r['status'] !== 200 || str_contains($html, 'data-rich') || str_contains($html, 'rich-nojs') || str_contains($html, '<script') || !$strict || substr_count($html, 'maxlength="4000"') !== $longtext + 0) {
                $plainOk = false;
                $detail .= ' ' . $page . '/' . $lang;
            }
        }
    }
    check('Alle pagina-editors behalve Contact: geen data-rich, geen waarschuwing, geen script, strikte CSP, lange velden ongewijzigd (maxlength 4000)' . ($detail !== '' ? ' (mis:' . $detail . ')' : ''), $plainOk);

    // ------------------------------------------------------------ pagina-editor met actief gemaakte velden
    echo "\nPagina-editor met velden die in het geheugen rich zijn gemaakt\n";
    Rich::useFields(['about.intro_1' => 'L', 'about.style_text' => 'V', 'about.style_title' => 'V']);
    $r = $ctl->handle('GET', '/beheer/paginas/about/nl/', [], []);
    $html = (string)$r['body'];
    $textareas = [];
    preg_match_all('#<textarea [^>]*name="f\[([^\]]+)\]"[^>]*>#', $html, $m, PREG_SET_ORDER);
    foreach ($m as $match) {
        $textareas[$match[1]] = $match[0];
    }
    check('Een longtext-veld in de lijst krijgt data-rich met zijn profiel en data-rich-max, met dezelfde id en name', isset($textareas['about.intro_1']) && str_contains($textareas['about.intro_1'], 'id="f-field-about-intro_1"') && str_contains($textareas['about.intro_1'], 'data-rich="L"') && str_contains($textareas['about.intro_1'], 'data-rich-max="4000"') && str_contains($textareas['about.style_text'], 'data-rich="V"'));
    check('Het rich-veld heeft geen maxlength (dat telt HTML-tekens), het veld blijft verplicht en toont de server-waarde', !str_contains($textareas['about.intro_1'], 'maxlength') && str_contains($textareas['about.intro_1'], ' required') && str_contains($html, '>' . htmlspecialchars(\App\Admin\PageAdmin::plainToHtml((string)(require base_path('lang/nl.php'))['about']['intro_1']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</textarea>'));
    check('Zonder JavaScript staat er bij elk rich-veld een duidelijke waarschuwing dat het ruwe HTML is', substr_count($html, 'class="hint rich-nojs"') === 2 && str_contains($html, 'id="f-field-about-intro_1-nojs"') && str_contains($html, 'ziet u hier de ruwe HTML-code'));
    check('Andere lange velden en korte tekstvelden blijven onveranderd, ook een tekstveld in de lijst (alleen longtext kan rich zijn)', isset($textareas['about.intro_2']) && !str_contains($textareas['about.intro_2'], 'data-rich') && str_contains($textareas['about.intro_2'], 'maxlength="4000"') && !str_contains($html, 'name="f[about.style_title]" type="text" maxlength="255" value="' . 'x') && preg_match('#<input id="f-field-about-style_title" name="f\[about.style_title\]" type="text" maxlength="255"#', $html) === 1);
    check('Het script wordt geladen met src en defer, zonder inline script of inline stijl', preg_match('#<script src="/assets/js/admin-rich\.js\?v=\d+" defer></script>#', $html) === 1 && substr_count($html, '<script') === 1 && !$inlineScript($html) && !str_contains($html, 'onclick') && !str_contains($html, 'style="'));
    $headers = $headersOf($r);
    check('CSP: script-src voor de eigen site, GEEN connect-src, de rest van het beleid ongewijzigd', str_contains($headers, "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'") && !str_contains($headers, 'connect-src') && !str_contains($headers, 'unsafe-inline') && !str_contains($headers, 'unsafe-eval'));
    check('De overige beheerheaders blijven: geen cache, noindex, niet inkaderbaar', str_contains($headers, 'Cache-Control: no-store') && str_contains($headers, 'X-Robots-Tag: noindex, nofollow') && str_contains($headers, 'X-Frame-Options: DENY'));
    $h = $ctl->handle('GET', '/beheer/paginas/home/nl/', [], []);
    check('Een pagina zonder rich-velden (Home) laadt geen script en houdt de strikte CSP, ook al staan er andere velden in de lijst', !str_contains((string)$h['body'], '<script') && !str_contains($headersOf($h), 'script-src'));
    $en = $ctl->handle('GET', '/beheer/paginas/about/en/', [], []);
    check('Dezelfde velden zijn ook in het Engels actief', str_contains((string)$en['body'], 'data-rich="V"') && substr_count((string)$en['body'], 'class="hint rich-nojs"') === 2);
    $onlyText = $ctl->handle('GET', '/beheer/paginas/portfolio/nl/', [], []);
    Rich::useFields(['portfolio.intro' => 'V']);
    $onlyText = $ctl->handle('GET', '/beheer/paginas/portfolio/nl/', [], []);
    check('Een korte-tekstveld (type text) in de lijst activeert de editor niet en laadt geen script', !str_contains((string)$onlyText['body'], 'data-rich') && !str_contains((string)$onlyText['body'], '<script') && !str_contains($headersOf($onlyText), 'script-src'));
    check('De overige onderdelen van de editorpagina zijn gelijk: formulier, CSRF, opslaan, taalkeuze', str_contains($html, 'action="/beheer/paginas/about/nl/"') && str_contains($html, 'name="_csrf" value="' . Csrf::token() . '"') && str_contains($html, 'Opslaan (Nederlands)') && str_contains($html, 'class="lang-tabs"') && str_contains($html, 'novalidate'));

    // ------------------------------------------------------------ andere beheerpagina's en het mediaoverzicht
    echo "\nOverige beheerpagina's en CSP\n";
    Rich::useFields(null);
    $media = $ctl->handle('GET', '/beheer/media/', [], []);
    check('Het mediaoverzicht houdt precies zijn bestaande CSP (script-src en connect-src voor de eigen site) en laadt alleen admin-media.js', str_contains($headersOf($media), "default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self';") && str_contains((string)$media['body'], '/assets/js/admin-media.js') && !str_contains((string)$media['body'], 'admin-rich.js'));
    $strictAll = true;
    foreach (['/beheer/', '/beheer/paginas/', '/beheer/diensten/', '/beheer/diensten/nieuw/', '/beheer/diagnose/', '/beheer/paginas/about/nl/'] as $url) {
        $r = $ctl->handle('GET', $url, [], []);
        $strictAll = $strictAll && $r['status'] === 200 && !str_contains($headersOf($r), 'script-src') && !str_contains($headersOf($r), 'connect-src') && !str_contains((string)$r['body'], '<script');
    }
    check('Alle andere beheerpagina\'s (dashboard, overzichten, dienstenformulier, diagnose, editor) houden de strikte CSP en laden geen script', $strictAll);
    $picker = $ctl->handle('GET', '/beheer/paginas/about/nl/afbeelding/about-photo/', [], []);
    check('De afbeeldingskiezer staat alleen eigen scripts en verzoeken toe en laadt admin-media.js', str_contains($headersOf($picker), "default-src 'none'; script-src 'self'; connect-src 'self';") && substr_count((string)$picker['body'], '<script') === 1 && str_contains((string)$picker['body'], '/assets/js/admin-media.js'));
    $redirect = $ctl->handle('GET', '/beheer/uitloggen/', [], []);
    check('Een omleiding krijgt de strikte standaardheaders', !str_contains($headersOf($redirect), 'script-src'));
    $layout = (string)file_get_contents(base_path('app/Views/admin/layout.php'));
    check('De beheerlayout laadt scripts alleen via src met defer, uit de eigen map', str_contains($layout, "<script src=\"<?= e(asset('js/' . \$script)) ?>\" defer></script>") && !preg_match('/<script(?![^>]*\bsrc=)/', $layout));

    // ------------------------------------------------------------ server blijft leidend
    echo "\nServer-side beveiliging blijft leidend\n";
    Rich::useFields(['about.style_text' => 'V']);
    $before = (int)$pdo->query("SELECT COUNT(*) FROM page_content WHERE field_type = 'richtext'")->fetchColumn();
    $editor = (new \App\Admin\PageAdmin($pdo))->editor('about', 'nl');
    $post = ['_csrf' => Csrf::token(), 'title' => $editor['meta']['title'], 'seo_title' => '', 'seo_description' => $editor['meta']['seo_description'], 'f' => []];
    foreach ($editor['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            $post['f'][$field['key']] = $field['value'];
        }
    }
    $evil = '<p onclick="x()">Hallo <b>wereld</b></p><script>alert(1)</script><a href="javascript:alert(1)" target="_blank">link</a><img src=x onerror=alert(1)>';
    $post['f']['about.style_text'] = $evil;
    $r = $ctl->handle('POST', '/beheer/paginas/about/nl/', [], $post);
    $stored = (string)$pdo->query("SELECT field_value FROM page_content WHERE field_key = 'about.style_text' AND lang = 'nl'")->fetchColumn();
    $type = (string)$pdo->query("SELECT field_type FROM page_content WHERE field_key = 'about.style_text' AND lang = 'nl'")->fetchColumn();
    $public = (new PageController($router))->show('about', 'nl');
    check('Sinds ronde 2 slaat het paginabeheer een rich-veld opgeschoond op (type richtext): geen script, geen onclick, geen javascript:-link, geen img', $r['status'] === 303 && $type === 'richtext' && $stored !== '' && !str_contains($stored, '<script') && !str_contains($stored, 'onclick') && !str_contains($stored, 'javascript:') && !str_contains($stored, '<img') && str_contains($stored, '<strong>wereld</strong>'));
    check('Op de publieke pagina komt dat nooit als actieve HTML terecht (Over Hans gebruikt rich() niet: alles blijft geescaped)', !str_contains($public, '<script>alert(1)') && !str_contains($public, '<img src=x') && !str_contains($public, '<a href="javascript') && !str_contains($public, '<p onclick'));
    Rich::useFields(null);
    $sanitized = [];
    foreach ([
        'editor-uitvoer' => ['<p>Hallo <strong>wereld</strong> <em>schuin</em> <a href="https://example.com" target="_blank" rel="noopener noreferrer">link</a></p><h2>Kop</h2><ul><li>een</li></ul>', '<p>Hallo <strong>wereld</strong> <em>schuin</em> <a href="https://example.com" target="_blank" rel="noopener noreferrer">link</a></p><h2>Kop</h2><ul><li>een</li></ul>'],
        'onveilige link' => ['<p><a href="javascript:alert(1)" target="_blank">x</a></p>', '<p>x</p>'],
        'vermomde link' => ['<p><a href="java&#x09;script:alert(1)">x</a> <a href="%6Aavascript:alert(1)">y</a></p>', '<p>x y</p>'],
        'geplakt uit Word' => ['<p class="MsoNormal" style="mso-x:y">Tekst<o:p></o:p></p><script>alert(1)</script>', '<p>Tekst</p>'],
        'img en handlers' => ['<p onclick="x()">a<img src=x onerror=alert(1)></p>', '<p>a</p>'],
        'iframe en svg' => ['<iframe src="x"></iframe><svg onload="x"></svg><p>b</p>', '<p>b</p>'],
    ] as $name => [$input, $expected]) {
        $prepared = Rich::prepare($input);
        if ($prepared['error'] !== null || $prepared['html'] !== $expected) {
            $sanitized[] = $name . ' => ' . $prepared['html'];
        }
    }
    check('De bestaande Rich-sanitizer blijft de uiteindelijke controle: editor-uitvoer blijft, onveilige of geplakte inhoud wordt opgeschoond' . ($sanitized !== [] ? ' (mis: ' . implode(' | ', $sanitized) . ')' : ''), $sanitized === []);
    check('Opslagvalidatie blijft: te lange tekst, ongeldige UTF-8 en lege invoer', Rich::prepare('<p>' . str_repeat('a', 4001) . '</p>')['error'] === 'Dit veld mag hooguit 4000 tekens bevatten.' && Rich::prepare("<p>\xC3\x28</p>")['error'] === 'Vul een geldige tekst in.' && Rich::prepare('<p><br></p>') === ['html' => '', 'error' => null]);
    check('De sanitizer is voor elk veld gelijk: de profielen sturen alleen de knoppen van de editor (bewuste keuze in 2.1)', Rich::sanitize('<h2>Kop</h2><ul><li>x</li></ul>') === '<h2>Kop</h2><ul><li>x</li></ul>' && !str_contains((string)file_get_contents(base_path('app/Core/Rich.php')), 'function sanitize(string $html, '));
    $richSource = (string)file_get_contents(base_path('app/Core/Rich.php'));
    check('Er is geen tweede sanitizer: in de code staat een DOMDocument-sanitizer (Rich) en het script bouwt alleen opnieuw op uit een toegestane lijst', substr_count($richSource, 'new DOMDocument') === 1 && !str_contains($js, 'DOMPurify') && !is_file(base_path('app/Core/Sanitizer.php')));

    // ------------------------------------------------------------ niets anders veranderd
    echo "\nBestaande functionaliteit en scope\n";
    $plain = renderAll($pdo, $router);
    Rich::useFields(['about.intro_1' => 'L', 'about.intro_2' => 'V', 'workshops.intro' => 'V', 'contact_page.intro' => 'L', 'home.about.text' => 'L']);
    $configured = renderAll($pdo, $router);
    Rich::useFields(null);
    check('De publieke uitvoer (alle 14 pagina\'s) is identiek, ook als velden in het geheugen rich zijn gemaakt: de templates gebruiken rich() niet', $plain === $configured);
    $pageViews = '';
    foreach (array_merge(glob(base_path('app/Views/pages/*.php')) ?: [], glob(base_path('app/Views/partials/*.php')) ?: []) as $file) {
        $pageViews .= (string)file_get_contents($file);
    }
    $pageViewsNoContact = '';
    foreach (array_merge(glob(base_path('app/Views/pages/*.php')) ?: [], glob(base_path('app/Views/partials/*.php')) ?: []) as $file) {
        $pageViewsNoContact .= str_ends_with($file, '/pages/contact.php') ? '' : (string)file_get_contents($file);
    }
    check('Alleen de contactpagina gebruikt rich(); geen andere publieke template of partial', !str_contains($pageViewsNoContact, 'rich(') && !str_contains($pageViewsNoContact, 'Rich::'));
    $css = (string)file_get_contents(base_path('public/assets/css/site.css'));
    $siteJs = (string)file_get_contents(base_path('public/assets/js/site.js'));
    check('Er is publieke .rich-vormgeving (ronde 2) en site.js is niet aangeraakt', (bool)preg_match('/\.rich\b/', $css) && !str_contains($siteJs, 'rich') && !str_contains($siteJs, 'beheer'));
    check('Alleen PageAdmin kent Rich (ronde 2); ServiceAdmin, Services, ContentSeeder en de schema\'s niet', str_contains((string)file_get_contents(base_path('app/Admin/PageAdmin.php')), 'Rich') && !str_contains((string)file_get_contents(base_path('app/Admin/ServiceAdmin.php')), 'Rich') && !str_contains((string)file_get_contents(base_path('app/Models/Services.php')), 'Rich') && !str_contains((string)file_get_contents(base_path('app/Core/ContentSeeder.php')), 'Rich') && !str_contains((string)file_get_contents(base_path('config/page_types.php')), 'richtext'));
    check('Geen migratie 006: nog steeds 001 tot en met 007, dienstenvertalingen zonder formaatkolom', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql', '006_records.sql', '007_portfolio_archive.sql'] && !in_array('body_format', array_column($pdo->query('PRAGMA table_info(page_item_translations)')->fetchAll(), 'name'), true));
    check('Alleen het ene veld dat deze test zelf rich opsloeg heeft type richtext', scalar($pdo, "SELECT COUNT(*) FROM page_content WHERE field_type = 'richtext' AND field_key <> 'about.style_text'") === 0);
    check('De testlus van dev.sh bevat deze test en de bestaande reeks', str_contains((string)file_get_contents(base_path('scripts/dev.sh')), 'rich-text rich-editor media-ux') && str_contains((string)file_get_contents(base_path('scripts/dev.sh')), 'media media-admin;'));
    check('De optionele gedragstest voor het script bestaat', is_file(base_path('tests/js/admin-rich.test.js')));
    check('Geen package.json of composer.json, geen node_modules in het project', !is_file(base_path('package.json')) && !is_file(base_path('composer.json')) && !is_dir(base_path('node_modules')) && !is_dir(base_path('tests/js/node_modules')));
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    Rich::useFields(null);
    Content::useConnection(null);
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
