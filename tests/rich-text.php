<?php
declare(strict_types=1);

/**
 * Automatische controles voor milestone 1: rich-textfundament (App\Core\Rich), de expliciete scheiding tussen gewone tekst en
 * rich text, de weergavefunctie rich(), de beschikbaarheidscontrole van DOMDocument en de beheerdiagnose.
 * Gebruik: php tests/rich-text.php   (of: bash scripts/dev.sh test)
 *
 * Draait los van de echte database: alles gebeurt in een tijdelijke map, met een sessie in het geheugen.
 * De vergelijking met de nulmeting van de publieke site doe je apart met: php tests/baseline.php --check
 */

if (PHP_SAPI !== 'cli') {
    exit("Alleen via de opdrachtregel.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Admin\AdminController;
use App\Admin\AdminUsers;
use App\Admin\PageAdmin;
use App\Controllers\PageController;
use App\Core\Config;
use App\Core\Content;
use App\Core\ContentSeeder;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Lang;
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

/**
 * Onafhankelijke controle van de uitvoer: alleen toegestane elementen, geen attributen behalve veilige href/target/rel op a,
 * blokken op het hoogste niveau, lijsten met alleen li, geen geneste lijsten of links.
 */
function audit(string $html): ?string
{
    if ($html === '') {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $doc->loadHTML('<!DOCTYPE html><html><body>' . mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8') . '</body></html>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body instanceof DOMElement) {
        return 'geen body';
    }
    $inline = ['strong', 'em', 'a', 'br'];
    $walk = static function (DOMNode $node, string $parent, bool $inLink) use (&$walk, $inline): ?string {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                if ($parent === 'body' && trim($child->nodeValue ?? '') !== '') {
                    return 'losse tekst buiten een blok';
                }
                if (($parent === 'ul' || $parent === 'ol') && trim($child->nodeValue ?? '') !== '') {
                    return 'tekst direct in een lijst';
                }
                continue;
            }
            if (!$child instanceof DOMElement) {
                return 'onverwachte knoop ' . get_class($child);
            }
            $name = strtolower($child->nodeName);
            if (!in_array($name, ['p', 'br', 'strong', 'em', 'h2', 'h3', 'ul', 'ol', 'li', 'a'], true)) {
                return 'niet-toegestaan element ' . $name;
            }
            $attributes = [];
            foreach ($child->attributes ?? [] as $attribute) {
                $attributes[$attribute->nodeName] = $attribute->nodeValue;
            }
            if ($name !== 'a' && $attributes !== []) {
                return 'attribuut op ' . $name;
            }
            if ($name === 'a') {
                if ($inLink) {
                    return 'geneste link';
                }
                $allowed = ['href', 'target', 'rel'];
                if (array_diff(array_keys($attributes), $allowed) !== [] || !isset($attributes['href']) || Rich::safeHref((string)$attributes['href']) === null) {
                    return 'ongeldige link';
                }
                if (isset($attributes['target']) && ($attributes['target'] !== '_blank' || ($attributes['rel'] ?? '') !== 'noopener noreferrer')) {
                    return 'ongeldige target of rel';
                }
                if (isset($attributes['rel']) && !isset($attributes['target'])) {
                    return 'rel zonder target';
                }
            }
            $isBlock = in_array($name, ['p', 'h2', 'h3', 'ul', 'ol'], true);
            if ($parent === 'body' && !$isBlock) {
                return 'inline element op het hoogste niveau: ' . $name;
            }
            if (($parent === 'ul' || $parent === 'ol') && $name !== 'li') {
                return 'element in een lijst dat geen li is';
            }
            if ($name === 'li' && $parent !== 'ul' && $parent !== 'ol') {
                return 'li buiten een lijst';
            }
            if (in_array($parent, ['p', 'h2', 'h3', 'li', 'strong', 'em', 'a'], true) && !in_array($name, $inline, true)) {
                return 'blok ' . $name . ' in ' . $parent;
            }
            $error = $walk($child, $name, $inLink || $name === 'a');
            if ($error !== null) {
                return $error;
            }
        }
        return null;
    };
    return $walk($body, 'body', false);
}

$work = sys_get_temp_dir() . '/hansvos-rich-' . bin2hex(random_bytes(4));
mkdir($work, 0755, true);
Config::merge([
    'env' => 'production',
    'noindex' => true,
    'site_url' => 'https://example.test',
    'app' => ['secret' => 'rich-test-secret-0123456789'],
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
$san = static fn(string $html): string => Rich::sanitize($html);

try {
    // ------------------------------------------------------------ beschikbaarheid
    echo "Beschikbaarheid en configuratie\n";
    check('DOMDocument is beschikbaar in deze omgeving (anders kunnen de overige controles niet draaien)', Rich::available() && extension_loaded('dom'));
    check('De lijst met rich-textvelden bevat sinds ronde 2 alleen de twee langere contactteksten', array_keys(Rich::fields()) === ['contact_page.intro', 'contact_page.area_text'] && !Rich::isRichField('about.intro_2'));
    check('De maximale zichtbare tekstlengte is gelijk aan die van de bestaande lange tekstvelden', Rich::MAX_TEXT === PageAdmin::LONGTEXT_MAX);
    $diagnose = Rich::diagnose();
    check('De diagnose meldt PHP, dom, libxml, mbstring en een geslaagde opschoontest', count($diagnose) === 5 && array_sum(array_map(static fn(array $c): int => $c['ok'] ? 1 : 0, $diagnose)) === 5);

    // ------------------------------------------------------------ normale HTML
    echo "\nNormale HTML\n";
    check('Paragrafen blijven paragrafen', $san('<p>Een.</p><p>Twee.</p>') === '<p>Een.</p><p>Twee.</p>');
    check('Vet en cursief, ook als b en i: genormaliseerd naar strong en em', $san('<p>a <strong>b</strong> <em>c</em> <b>d</b> <i>e</i></p>') === '<p>a <strong>b</strong> <em>c</em> <strong>d</strong> <em>e</em></p>');
    check('Koppen: h1 wordt h2, h2 blijft, h3 blijft, h4 tot en met h6 worden h3', $san('<h1>a</h1><h2>b</h2><h3>c</h3><h4>d</h4><h5>e</h5><h6>f</h6>') === '<h2>a</h2><h2>b</h2><h3>c</h3><h3>d</h3><h3>e</h3><h3>f</h3>');
    check('Opsommingen en genummerde lijsten', $san('<ul><li>een</li><li>twee</li></ul><ol><li>a</li><li>b</li></ol>') === '<ul><li>een</li><li>twee</li></ul><ol><li>a</li><li>b</li></ol>');
    check('Een div wordt een paragraaf', $san('<div>Tekst in een div</div>') === '<p>Tekst in een div</p>');
    check('Een regeleinde (br) blijft binnen een paragraaf', $san('<p>regel een<br>regel twee</p>') === '<p>regel een<br>regel twee</p>');
    check('Losse tekst zonder tags wordt een paragraaf', $san('Losse tekst') === '<p>Losse tekst</p>');
    check('Een veilige externe link blijft, zonder target', $san('<a href="https://example.com/pad?a=1&b=2">tekst</a>') === '<p><a href="https://example.com/pad?a=1&amp;b=2">tekst</a></p>');
    check('target="_blank" krijgt automatisch rel="noopener noreferrer"', $san('<a href="https://example.com" target="_blank">x</a>') === '<p><a href="https://example.com" target="_blank" rel="noopener noreferrer">x</a></p>');
    check('Een eigen rel wordt genegeerd en een andere target verdwijnt', $san('<a href="https://example.com" target="_self" rel="nofollow">x</a>') === '<p><a href="https://example.com">x</a></p>' && $san('<a href="https://example.com" target="_blank" rel="opener">x</a>') === '<p><a href="https://example.com" target="_blank" rel="noopener noreferrer">x</a></p>');
    check('Relatieve paden, ankers, mailto en tel zijn toegestaan', $san('<a href="/contact/">a</a> <a href="#contact">b</a> <a href="mailto:info@example.nl">c</a> <a href="tel:+31612345678">d</a> <a href="contact/">e</a>') === '<p><a href="/contact/">a</a> <a href="#contact">b</a> <a href="mailto:info@example.nl">c</a> <a href="tel:+31612345678">d</a> <a href="contact/">e</a></p>');
    check('Speciale tekens en Unicode blijven intact en worden geescaped', $san('<p>5 &lt; 6 &amp; "q" \'s\' é 日本語 😀</p>') === '<p>5 &lt; 6 &amp; &quot;q&quot; &#039;s&#039; é 日本語 😀</p>');
    check('Dubbele opmaak en geneste links worden platgeslagen', $san('<b><b>dubbel</b></b>') === '<p><strong>dubbel</strong></p>' && !str_contains($san('<a href="https://a.nl"><a href="https://b.nl">x</a></a>'), '<a href="https://a.nl"><a'));
    check('Geneste lijsten worden platgeslagen (geen onbedoelde nesting)', $san('<ul><li>een<ul><li>binnen</li></ul></li><li>twee</li></ul>') === '<ul><li>een</li><li>binnen</li><li>twee</li></ul>');
    check('Witruimte en lege blokken worden opgeruimd', $san("<p>a</p>\n\n<p></p><p>   </p><p><br></p><p>  b  </p>") === '<p>a</p><p>b</p>' && $san('a<br><br><br><br>b') === '<p>a<br><br>b</p>');
    check('Commentaar verdwijnt, onbekende onschuldige opmaak behoudt de tekst', $san('<!-- c --><p>x <span style="color:red">y</span> <u>z</u> <font color="red">w</font></p>') === '<p>x y z w</p>');
    check('Een tabel verliest zijn structuur maar behoudt de tekst', $san('<table><tr><td>cel</td></tr></table>') === '<p>cel</p>');
    check('Het resultaat is idempotent: nogmaals opschonen verandert niets', $san($san('<h1>x</h1><div>a <b>b</b> <a href="/x" target="_blank">c</a></div><ul><li>d</li></ul>')) === $san('<h1>x</h1><div>a <b>b</b> <a href="/x" target="_blank">c</a></div><ul><li>d</li></ul>'));

    // ------------------------------------------------------------ onveilige HTML
    echo "\nOnveilige HTML\n";
    check('Script-tags verdwijnen met hun inhoud', $san('<p>a</p><script>alert(1)</script><p>b</p>') === '<p>a</p><p>b</p>' && $san('<script>alert(1)</script>') === '');
    check('Style, iframe, object, embed, form, input, svg, math en img verdwijnen met hun inhoud', $san('<style>p{}</style><iframe src="x">i</iframe><object data="x">o</object><embed src="x"><form action="x"><input value="geheim">f</form><svg onload="x"><p>s</p></svg><math>m</math><img src=x onerror=alert(1)><p>blijft</p>') === '<p>blijft</p>');
    check('Eventhandlers, inline CSS, class, id en overige attributen verdwijnen', $san('<p onclick="x()" style="color:red" class="a" id="b" data-x="1" title="t">tekst</p>') === '<p>tekst</p>' && $san('<strong onmouseover="x()">a</strong><a href="/x" onclick="y()" class="k" style="z">b</a>') === '<p><strong>a</strong><a href="/x">b</a></p>');
    $badLinks = [
        'javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', "java\tscript:alert(1)", 'java&#x09;script:alert(1)', 'java&#10;script:alert(1)',
        '&#106;avascript:alert(1)', '&#x6A;avascript:alert(1)', '%6Aavascript:alert(1)', '&amp;#106;avascript:alert(1)', 'javascript&colon;alert(1)',
        'data:text/html,<script>alert(1)</script>', 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==', 'vbscript:msgbox(1)', 'JAVASCRIPT:alert(1)',
        '//evil.example/x', '\\\\evil.example', '/\\evil.example', 'file:///etc/passwd', 'ftp://example.com/x', 'blob:https://x', 'about:blank', 'view-source:https://x',
        'http:example.com', 'https://', 'mailto:', 'mailto:niet een adres', 'mailto:a@b.nl,c@d.nl', 'tel:abc', 'foo:bar', "\u{200B}javascript:alert(1)", "javascript\u{00A0}:alert(1)",
        'https://example.com/ met spatie', "https://example.com/\"onclick=\"x()", 'https://exa"mple.com',
    ];
    $leaks = [];
    foreach ($badLinks as $href) {
        $out = $san('<a href="' . str_replace('"', '&quot;', $href) . '">klik</a>');
        if (str_contains($out, '<a') || str_contains($out, 'href')) {
            $leaks[] = $href;
        }
    }
    check('Onveilige links (javascript, data, vbscript, vermomd, gecodeerd, dubbel gecodeerd, protocol-relatief, spaties) verliezen hun href en houden hun tekst' . ($leaks !== [] ? ' (mis: ' . implode(' | ', $leaks) . ')' : ''), $leaks === []);
    check('De tekst van een onveilige link blijft staan', $san('<a href="javascript:alert(1)">klik hier</a>') === '<p>klik hier</p>');
    check('Een link zonder href of zonder tekst verdwijnt of wordt gewone tekst', $san('<a>geen href</a>') === '<p>geen href</p>' && $san('<a href="https://example.com"></a>') === '');
    check('Veilige varianten worden niet ten onrechte geweigerd (hoofdletters in het schema, poort, query)', $san('<a href="HTTPS://Example.com:8080/a?b=c#d">x</a>') === '<p><a href="HTTPS://Example.com:8080/a?b=c#d">x</a></p>');
    $nested = ['<p><b><i><a href="javascript:x"><script>alert(1)</script>tekst</a></i></b></p>', '<ul><li><script>x</script>a<li>b</ul>', '<h2><a href="/x"><iframe></iframe>kop</a></h2>', '<<script>script>alert(1)<</script>/script>', '<scr<script>ipt>alert(1)</scr</script>ipt>', '<svg><script>alert(1)</script></svg>', '<math><mtext><script>alert(1)</script></mtext></math>', '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>', '<template><script>alert(1)</script></template>', '<base href="javascript:/"><p>x</p>', '<meta http-equiv="refresh" content="0;url=javascript:alert(1)"><p>x</p>'];
    $bad = [];
    foreach ($nested as $html) {
        $out = $san($html);
        if (preg_match('/<(script|iframe|svg|math|img|style|base|meta|template|noscript)/i', $out) === 1 || str_contains(strtolower($out), 'onerror') || str_contains(strtolower($out), 'javascript:') || audit($out) !== null) {
            $bad[] = $html;
        }
    }
    check('Geneste en vermomde gevaarlijke constructies leveren geen actieve HTML op' . ($bad !== [] ? ' (mis: ' . implode(' | ', $bad) . ')' : ''), $bad === []);
    $malformed = ['<p>open <b>niet gesloten', '</p></div></b>tekst', '<p><b>a</p></b>', '<ul><li>a<li>b', '<p>a<p>b<p>c', '<a href="https://example.com"', '<p class="a" <b>x</b>', '<', '<>', '</>', '<!doctype html><html><body><p>x</p></body></html>', "<p>\xC3\x28 ongeldig</p>", '<![CDATA[x]]><p>y</p>', '<?php echo 1; ?><p>z</p>', "<p>a\0b</p>", '<p>&#0;&#xD800;&#xFFFFFFFF;&bogus;</p>'];
    $broken = [];
    foreach ($malformed as $html) {
        try {
            $out = $san($html);
            if (audit($out) !== null || str_contains($out, '<?') || str_contains($out, "\0")) {
                $broken[] = $html;
            }
        } catch (Throwable $e) {
            $broken[] = $html . ' (' . $e->getMessage() . ')';
        }
    }
    check('Malformed HTML geeft geen fout en een geldige, schone uitvoer' . ($broken !== [] ? ' (mis: ' . implode(' | ', $broken) . ')' : ''), $broken === []);
    check('Ongeldige UTF-8 in de invoer van de sanitizer geeft geen fout en geen ongeldige UTF-8 in de uitvoer', mb_check_encoding($san("<p>a\xFF\xFEb</p>"), 'UTF-8'));

    // Brede controle met veel varianten en willekeurige combinaties
    mt_srand(20261212);
    $tokens = ['<p>', '</p>', '<b>', '</b>', '<i>', '</i>', '<strong>', '</strong>', '<em>', '</em>', '<h1>', '</h1>', '<h3>', '</h3>', '<ul>', '</ul>', '<ol>', '</ol>', '<li>', '</li>', '<br>', '<div>', '</div>',
        '<a href="https://example.com">', '<a href="javascript:alert(1)">', '<a href="/x" target="_blank">', '<a href="data:text/html,x">', '<a href="java&#x73;cript:alert(1)">', '<a>', '</a>', '<script>alert(1)</script>', '<script>', '</script>', '<style>', '</style>',
        '<iframe src="x">', '</iframe>', '<img src=x onerror=alert(1)>', '<svg onload=alert(1)>', '</svg>', '<form>', '</form>', '<input>', '<p onclick="x()">', '<p style="x">', '<span class="y">', '</span>', '<table>', '<tr>', '<td>', '</td>', '</tr>', '</table>',
        'tekst', ' ', "\n", '&amp;', '&lt;', '&gt;', '&#60;script&#62;', '&nbsp;', '<', '>', '"', "'", '<!--', '-->', '<![CDATA[', ']]>', '<?x', '?>', 'é', '日本', '😀', '<blockquote>', '</blockquote>', '<pre>', '</pre>', '<hr>', '<h2>', '</h2>', '<object>', '</object>'];
    $fuzzBad = 0;
    $fuzzUnstable = 0;
    $fuzzExample = '';
    for ($i = 0; $i < 800; $i++) {
        $html = '';
        for ($n = mt_rand(1, 25); $n > 0; $n--) {
            $html .= $tokens[mt_rand(0, count($tokens) - 1)];
        }
        $out = $san($html);
        if (audit($out) !== null || preg_match('/<(script|style|iframe|svg|img|form|input|object|table|span|div|b|i|h1)\b/i', $out) === 1) {
            $fuzzBad++;
            $fuzzExample = $fuzzExample === '' ? $html : $fuzzExample;
        }
        if ($san($out) !== $out) {
            $fuzzUnstable++;
        }
    }
    check('800 willekeurige combinaties: elke uitvoer bevat alleen toegestane elementen en attributen' . ($fuzzExample !== '' ? ' (voorbeeld: ' . $fuzzExample . ')' : ''), $fuzzBad === 0);
    check('800 willekeurige combinaties: de uitvoer is altijd stabiel (opnieuw opschonen verandert niets)', $fuzzUnstable === 0);
    $ok200 = $san(str_repeat('<div>', 200) . 'diep' . str_repeat('</div>', 200));
    $tooDeep = [];
    foreach ([str_repeat('<div>', 4000) . 'diep' . str_repeat('</div>', 4000), str_repeat('<b>', 20000) . 'vet' . str_repeat('</b>', 20000), str_repeat('<ul><li>', 300) . 'lijst' . str_repeat('</li></ul>', 300)] as $html) {
        try {
            $san($html);
            $tooDeep[] = 'geen fout';
        } catch (InvalidArgumentException $e) {
            $tooDeep[] = $e->getMessage() === Rich::TOO_DEEP ? 'ok' : 'andere melding';
        }
    }
    check('Redelijke nesting (200 niveaus) werkt, absurd diepe nesting wordt geweigerd in plaats van stil afgekapt', $ok200 === '<p>diep</p>' && $tooDeep === ['ok', 'ok', 'ok']);
    check('Rich::prepare geeft bij te diepe nesting een nette fout en bewaart niets', Rich::prepare(str_repeat('<div>', 4000) . 'x' . str_repeat('</div>', 4000)) === ['html' => '', 'error' => Rich::TOO_DEEP]);
    check('Een niet gesloten embed slokt de rest van de tekst niet op (de tekst erna blijft, de embed verdwijnt)', $san('<embed src="x"><p>blijft</p><img src=x onerror=alert(1)>na') === '<p>blijft</p><p>na</p>');
    check('Een img of input midden in een zin splitst de alinea niet', $san('<p>voor <img src=x> na <input value="x"> einde</p>') === '<p>voor na einde</p>');

    // ------------------------------------------------------------ valideren voor opslag
    echo "\nValidatie voor opslag (Rich::prepare)\n";
    $r = Rich::prepare('<p>Hallo <b>wereld</b></p>');
    check('Geldige invoer geeft opgeschoonde HTML zonder fout', $r['error'] === null && $r['html'] === '<p>Hallo <strong>wereld</strong></p>');
    check('Lege invoer en alleen witruimte geven een lege tekst zonder fout', Rich::prepare('') === ['html' => '', 'error' => null] && Rich::prepare("  \n ") === ['html' => '', 'error' => null]);
    check('Invoer die alleen uit verboden elementen bestaat, wordt een lege tekst zonder fout', Rich::prepare('<script>alert(1)</script>') === ['html' => '', 'error' => null]);
    check('Geen tekst (lijst, null, getal) geeft een nette fout', Rich::prepare(['x'])['error'] === 'Vul een geldige tekst in.' && Rich::prepare(null)['error'] === 'Vul een geldige tekst in.' && Rich::prepare(12)['error'] === 'Vul een geldige tekst in.');
    check('Ongeldige UTF-8 wordt geweigerd', Rich::prepare("<p>\xC3\x28</p>")['error'] === 'Vul een geldige tekst in.' && Rich::prepare("<p>\xC3\x28</p>")['html'] === '');
    check('Te lange ruwe invoer wordt geweigerd (' . Rich::MAX_INPUT_BYTES . ' bytes)', Rich::prepare(str_repeat('a', Rich::MAX_INPUT_BYTES + 1))['error'] === 'De tekst is te lang.');
    check('Precies de maximale zichtbare tekst (4000 tekens) is toegestaan, een teken meer niet', Rich::prepare('<p>' . str_repeat('a', 4000) . '</p>')['error'] === null && Rich::prepare('<p>' . str_repeat('a', 4001) . '</p>')['error'] === 'Dit veld mag hooguit 4000 tekens bevatten.');
    check('De tekstlengte telt zichtbare tekens, niet de opmaak', Rich::prepare(str_repeat('<strong>a</strong> ', 1500))['error'] === 'De opgemaakte tekst is te lang.' && Rich::prepare('<p>' . str_repeat('<b>a</b>', 50) . '</p>')['error'] === null && Rich::textLength('<p>Een &amp; twee</p><ul><li>drie</li></ul>') === 15);
    check('Een andere maximale tekstlengte is mogelijk (korte velden)', Rich::prepare('<p>12345</p>', 4)['error'] === 'Dit veld mag hooguit 4 tekens bevatten.' && Rich::prepare('<p>1234</p>', 4)['error'] === null);

    // ------------------------------------------------------------ onderscheid gewone tekst en rich text, weergave
    echo "\nGewone tekst en rich text (weergave)\n";
    $pdo = $fresh();
    Lang::setCurrent('nl');
    $router = Router::fromConfig();
    $pages = new PageController($router);
    $style = 'about.style_text';
    $legacy = '<p class="section__text">' . e(Lang::get($style, 'nl')) . '</p>';
    check('Gewone tekst (nu alle velden): rich() geeft precies de opmaak van de bestaande templates', rich($style, 'section__text') === $legacy && str_contains($pages->show('about', 'nl'), rich($style, 'section__text')));
    check('Zonder klasse geeft rich() een kale <p>, een ongeldige klassenaam wordt schoongemaakt', str_starts_with(rich($style), '<p>') && str_starts_with(rich($style, 'a"><script>'), '<p class="ascript">'));
    check('Dezelfde tekst in het Engels via de taalbestanden', (static function () use ($pages): bool {
        $html = $pages->show('about', 'en');
        return str_contains($html, rich('about.style_text', 'section__text'));
    })());

    Lang::setCurrent('nl');
    $aboutId = (int)$pdo->query("SELECT id FROM pages WHERE page_key = 'about'")->fetchColumn();
    $setValue = static function (string $key, string $lang, string $value, string $type) use ($pdo, $aboutId): void {
        $pdo->prepare('UPDATE page_content SET field_value = ?, field_type = ? WHERE page_id = ? AND lang = ? AND field_key = ?')->execute([$value, $type, $aboutId, $lang, $key]);
        Content::reset();
    };
    $payload = '<p>Hallo <strong>wereld</strong><script>alert(1)</script> <a href="javascript:alert(1)">link</a></p>';

    // 1. Het veld is niet als rich text aangemerkt in de configuratie, ook al staat er een rich-marker in de database.
    $setValue('about.intro_2', 'nl', $payload, 'richtext');
    check('Rich-marker in de database zonder dat het veld in de configuratie rich mag zijn: alles blijft gewone, geescapete tekst', Content::isRich('about.intro_2', 'nl') === true && rich('about.intro_2', 'section__text') === '<p class="section__text">' . e($payload) . '</p>' && !str_contains(rich('about.intro_2', 'x'), '<script') && !str_contains(rich('about.intro_2', 'x'), '<strong>'));

    // 2. Het veld mag rich text zijn, maar de waarde is gewone tekst (oude opslag): blijft geescaped.
    Rich::useFields(['about.intro_2', 'about.style_text']);
    $setValue('about.intro_2', 'nl', $payload, 'longtext');
    check('Veld mag rich zijn, maar de opgeslagen waarde is gewone tekst (oude opslag): HTML in de tekst wordt niet uitgevoerd', Content::isRich('about.intro_2', 'nl') === false && rich('about.intro_2', 'section__text') === '<p class="section__text">' . e($payload) . '</p>');
    check('Gewone tekst met HTML-achtige tekens blijft letterlijk zichtbaar (geescaped)', str_contains(rich('about.intro_2', 'section__text'), '&lt;strong&gt;wereld&lt;/strong&gt;'));

    // 3. Beide voorwaarden: veld mag rich zijn EN de waarde is expliciet rich opgeslagen.
    $setValue('about.intro_2', 'nl', $payload, 'richtext');
    $html = rich('about.intro_2', 'section__text');
    check('Veld mag rich zijn en de waarde is expliciet rich: HTML wordt opgeschoond weergegeven in een div met klasse + rich', $html === '<div class="section__text rich"><p>Hallo <strong>wereld</strong> link</p></div>');
    check('Rich text wordt bij weergave opnieuw opgeschoond, ook als de opslag zelf onveilig is (bijvoorbeeld rechtstreeks in de database gezet)', !str_contains($html, '<script') && !str_contains($html, 'javascript:') && audit(substr($html, strlen('<div class="section__text rich">'), -6)) === null);
    Lang::setCurrent('en');
    check('Weergave in het Engels: gewone tekst uit het taalbestand, in de bestaande opmaak', rich('about.intro_2', 'section__text') === '<p class="section__text">' . e(Lang::get('about.intro_2', 'en')) . '</p>');
    Lang::setCurrent('nl');
    check('Een ander veld dat wel rich mag zijn maar niet als rich is opgeslagen, blijft gewone tekst', rich('about.style_text', 'section__text') === $legacy);

    $setValue('about.intro_2', 'nl', '<script>alert(1)</script>', 'richtext');
    check('Rich text die na opschonen leeg is, geeft niets terug (geen lege div)', rich('about.intro_2', 'section__text') === '');
    $setValue('about.intro_2', 'nl', '', 'richtext');
    check('Een lege rich-waarde valt terug op de standaardtekst uit het taalbestand (nooit een lege pagina)', Content::isRich('about.intro_2', 'nl') === false && rich('about.intro_2', 'section__text') === '<p class="section__text">' . e(Lang::get('about.intro_2', 'nl')) . '</p>');
    Rich::useFields(null);
    $setValue('about.intro_2', 'nl', 'Een eigen tekst & meer <b>niet vet</b>', 'longtext');
    check('Bestaande, door de beheerder aangepaste platte tekst: ongewijzigd, geescaped, in de bestaande opmaak', rich('about.intro_2', 'section__text') === '<p class="section__text">Een eigen tekst &amp; meer &lt;b&gt;niet vet&lt;/b&gt;</p>');

    // De publieke pagina's gebruiken rich() nog niet.
    $usesRich = false;
    foreach (glob(base_path('app/Views/*/*.php')) ?: [] as $file) {
        $usesRich = $usesRich || (!str_ends_with($file, '/pages/contact.php') && str_contains((string)file_get_contents($file), 'rich('));
    }
    check('Alleen de contactpagina gebruikt rich() (ronde 2); geen andere template', !$usesRich && substr_count((string)file_get_contents(base_path('app/Views/pages/contact.php')), 'rich(') === 2);
    $pdoPlain = $fresh();
    $before = $pages->show('home', 'nl') . $pages->show('services', 'en');
    Rich::useFields(['home.hero.text']);
    $pdoPlain->exec("UPDATE page_content SET field_type = 'richtext' WHERE field_key = 'home.hero.text'");
    Content::reset();
    check('Een rich-marker en een geregistreerd veld veranderen de publieke pagina\'s niet zolang geen template rich() gebruikt', $before === $pages->show('home', 'nl') . $pages->show('services', 'en'));
    Rich::useFields(null);

    check('Het seed-script en de bestaande opslag blijven velden als gewone tekst aanmaken (geen enkele rij is rich)', (int)$fresh()->query("SELECT COUNT(*) FROM page_content WHERE field_type = 'richtext'")->fetchColumn() === 0);

    // ------------------------------------------------------------ DOMDocument ontbreekt
    echo "\nWanneer DOMDocument ontbreekt (gesimuleerd)\n";
    $pdo = $fresh();
    Lang::setCurrent('nl');
    $aboutId = (int)$pdo->query("SELECT id FROM pages WHERE page_key = 'about'")->fetchColumn();
    Rich::useFields(['about.intro_2']);
    $pdo->prepare("UPDATE page_content SET field_value = ?, field_type = 'richtext' WHERE page_id = ? AND lang = 'nl' AND field_key = 'about.intro_2'")->execute([$payload, $aboutId]);
    Content::reset();
    Rich::forceUnavailable(true);
    $threw = '';
    try {
        Rich::sanitize('<p>x</p>');
    } catch (RuntimeException $e) {
        $threw = $e->getMessage();
    }
    check('Zonder DOMDocument weigert sanitize() de verwerking met een duidelijke melding', !Rich::available() && $threw === Rich::UNAVAILABLE && str_contains($threw, 'dom'));
    check('Zonder DOMDocument weigert prepare() opslaan: geen HTML, wel een foutmelding', Rich::prepare('<p>x</p>') === ['html' => '', 'error' => Rich::UNAVAILABLE]);
    check('Zonder DOMDocument is lege invoer nog steeds geen fout (er hoeft niets verwerkt te worden)', Rich::prepare('') === ['html' => '', 'error' => null]);
    $fallback = rich('about.intro_2', 'section__text');
    check('Zonder DOMDocument wordt rich text nooit als HTML getoond: alleen geescapete tekst', $fallback === '<p class="section__text">' . e($payload) . '</p>' && !str_contains($fallback, '<script') && !str_contains($fallback, '<strong>'));
    check('Zonder DOMDocument blijft gewone tekst gewoon werken, in dezelfde opmaak', rich('about.style_text', 'section__text') === $legacy && str_contains($pages->show('about', 'nl'), $legacy));
    $diag = Rich::diagnose();
    $failedChecks = array_values(array_filter($diag, static fn(array $c): bool => !$c['ok']));
    check('De diagnose meldt het probleem', count($failedChecks) >= 1 && str_contains(implode(' ', array_column($diag, 'detail')), 'niet beschikbaar'));
    Rich::forceUnavailable(false);
    check('Daarna werkt alles weer', Rich::available() && Rich::sanitize('<p>x</p>') === '<p>x</p>');
    Rich::useFields(null);

    // ------------------------------------------------------------ beheerdiagnose
    echo "\nBeheerdiagnose en bestaande beveiliging\n";
    $pdo = $fresh();
    $ctl = new AdminController($pdo);
    $r = $ctl->handle('GET', '/beheer/diagnose/', [], []);
    check('Zonder inloggen is de diagnose niet bereikbaar', $r['status'] === 302 && $r['location'] === '/beheer/inloggen/');
    $r = $ctl->handle('POST', '/beheer/diagnose/', [], ['_csrf' => 'x']);
    check('Andere methoden dan GET zijn niet toegestaan', $r['status'] === 405);
    $r = $ctl->handle('GET', '/beheer/diagnose', [], []);
    check('Zonder slash gaat het naar de nette URL', $r['status'] === 301 && $r['location'] === '/beheer/diagnose/');
    AdminUsers::create($pdo, 'hans', $good, 'Hans Vos');
    $ctl->handle('GET', '/beheer/inloggen/', [], []);
    $ctl->handle('POST', '/beheer/inloggen/', [], ['_csrf' => Csrf::token(), 'username' => 'hans', 'password' => $good]);
    $r = $ctl->handle('GET', '/beheer/diagnose/', [], []);
    $body = (string)$r['body'];
    check('Ingelogd: de diagnose toont de controles en dat alles in orde is', $r['status'] === 200 && str_contains($body, 'Extensie dom (DOMDocument)') && str_contains($body, 'Alles in orde') && substr_count($body, 'In orde') === 5);
    $headers = implode("\n", $r['headers']);
    check('De diagnosepagina heeft de strikte standaardbeveiliging: geen cache, noindex, geen script, geen inline script of stijl', str_contains($headers, 'Cache-Control: no-store') && str_contains($headers, 'X-Robots-Tag: noindex') && !str_contains($headers, 'script-src') && !str_contains($headers, 'connect-src') && !str_contains($body, '<script') && !str_contains($body, 'style="'));
    Rich::forceUnavailable(true);
    $body = (string)$ctl->handle('GET', '/beheer/diagnose/', [], [])['body'];
    Rich::forceUnavailable(false);
    check('De diagnose toont een duidelijke melding als DOMDocument ontbreekt', str_contains($body, 'Er is een probleem') && str_contains($body, 'status--warn') && str_contains($body, 'php-xml'));
    $ctrl = (string)file_get_contents(base_path('app/Admin/AdminController.php'));
    // Gewijzigd in milestone 2.1: naast het mediaoverzicht vraagt nu ook de pagina-editor een script aan (alleen als de pagina een
    // rich-textveld heeft). De oude telling (precies een 'scripts' =>) klopt daarom niet meer. De beveiliging die hij bedoelde wordt
    // nu direct getest: script-src staat op een plek in de code en connect-src alleen na een expliciete aanvraag (zie tests/rich-editor.php).
    check('CSP-regels: scripts alleen voor pagina\'s die ze vragen (mediaoverzicht, portfolio, drie fotokiezers, pagina-editor met rich-textvelden en de twee sorteerschermen), script-src op een plek in de code, connect-src alleen op verzoek', substr_count($ctrl, "'scripts' =>") === 8 && substr_count($ctrl, "script-src 'self'") === 1 && substr_count($ctrl, "connect-src 'self'") === 1 && substr_count($ctrl, "'connect' => true") === 5);
    check('Het dashboard, de pagina\'s en de diensten hebben nog steeds geen script-src', (static function () use ($ctl): bool {
        foreach (['/beheer/', '/beheer/paginas/', '/beheer/diensten/', '/beheer/media/1/'] as $url) {
            if (str_contains(implode("\n", $ctl->handle('GET', $url, [], [])['headers']), 'script-src')) {
                return false;
            }
        }
        return true;
    })());

    // ------------------------------------------------------------ bestaande functionaliteit
    echo "\nBestaande functionaliteit\n";
    $viewsClean = true;
    foreach (['app/Views/pages', 'app/Views/partials'] as $dir) {
        foreach (glob(base_path($dir . '/*.php')) ?: [] as $file) {
            $viewsClean = $viewsClean && !str_contains((string)file_get_contents($file), 'Rich::');
        }
    }
    check('De publieke templates en partials gebruiken de sanitizer nog niet', $viewsClean);
    check('ServiceAdmin en de Content-schema\'s zijn niet aangeraakt: geen richtext-type in config/page_types.php; alleen PageAdmin kent Rich (ronde 2)', !str_contains((string)file_get_contents(base_path('config/page_types.php')), 'richtext') && str_contains((string)file_get_contents(base_path('app/Admin/PageAdmin.php')), 'Rich::') && !str_contains((string)file_get_contents(base_path('app/Admin/ServiceAdmin.php')), 'Rich::'));
    check('Er is geen nieuwe databasemigratie: alleen 001 tot en met 007', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql', '006_records.sql', '007_portfolio_archive.sql']);
    $source = (string)file_get_contents(base_path('app/Core/Rich.php'));
    check('De sanitizer gebruikt geen regex op HTML (alleen op tekens, schema\'s en witruimte) en geen onveilige functies', !str_contains($source, 'strip_tags($html') && !str_contains($source, 'eval(') && !str_contains($source, 'unserialize') && !str_contains($source, 'saveHTML') && !str_contains($source, 'preg_replace_callback'));
    // Gewijzigd in milestone 2.1: admin-rich.js bestaat nu (de editor). De bedoeling van de controle, geen dependencies en geen
    // buildproces, blijft: er is geen composer.json of package.json in de projectroot en de editor staat zonder externe bronnen.
    check('Er is geen nieuwe dependency of buildproces (geen composer.json of package.json), en de editor doet geen netwerkverzoeken en laadt geen scripts', !is_file(base_path('composer.json')) && !is_file(base_path('package.json')) && is_file(base_path('public/assets/js/admin-rich.js')) && preg_match('#\\bfetch\\(|XMLHttpRequest|sendBeacon|importScripts|\\bimport\\s*[(\\{a-z]|\\brequire\\(|createElement\\(.script|\\.src\\s*=#', (string)file_get_contents(base_path('public/assets/js/admin-rich.js'))) !== 1);
} catch (Throwable $e) {
    check('Test zonder onverwachte fout (' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    Rich::forceUnavailable(false);
    Rich::useFields(null);
    Content::useConnection(null);
    rrmdir($work);
}

echo "\n", $failures === 0 ? "Alles in orde ({$total} controles).\n" : "{$failures} van {$total} controles mislukt.\n";
exit($failures === 0 ? 0 : 1);
