<?php
declare(strict_types=1);

namespace App\Core;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Rich text: veilig opschonen en weergeven van HTML (milestone 1).
 *
 * Twee werelden, nooit door elkaar:
 *  1. Gewone tekst (alles wat er nu is): wordt met e() geescaped weergegeven, in dezelfde opmaak als de templates.
 *  2. Rich text: alleen als aan twee expliciete voorwaarden is voldaan, wordt een waarde als HTML opgeschoond en getoond:
 *       a. de sleutel staat in config/rich_text.php (het veld MAG rich text bevatten), en
 *       b. de opgeslagen waarde is expliciet als rich text opgeslagen (page_content.field_type = 'richtext').
 *     Er is geen herkenning van HTML aan de inhoud van de tekst.
 *
 * De sanitizer bouwt de uitvoer zelf op uit een toegestane lijst (geen serializer van de parser, geen regexes op HTML):
 *   elementen  p, br, strong, em, h2, h3, ul, ol, li, a
 *   attributen alleen href en target="_blank" (met rel="noopener noreferrer") op a
 *   links      http, https, mailto, tel, relatieve paden en ankers; alles anders (ook vermomd of gecodeerd) vervalt
 * Hij vereist DOMDocument. Ontbreekt die, dan wordt rich text geweigerd; er is nooit een terugval op ongefilterde HTML.
 */
final class Rich
{
    /** Maximale ruwe invoer in bytes. */
    public const MAX_INPUT_BYTES = 100000;
    /** Maximale lengte van de opgeschoonde HTML in bytes. */
    public const MAX_HTML = 20000;
    /** Maximaal aantal zichtbare tekens; gelijk aan PageAdmin::LONGTEXT_MAX (een test bewaakt dat). */
    public const MAX_TEXT = 4000;

    public const TOO_DEEP = 'De tekst bevat te veel geneste opmaak.';

    public const UNAVAILABLE = 'Opgemaakte tekst kan op deze server niet worden verwerkt: de PHP-extensie dom (DOMDocument) ontbreekt. Er is niets opgeslagen.';

    private const MAX_DEPTH = 32;
    private const ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** Actieve of potentieel gevaarlijke elementen: weg, inclusief hun inhoud. */
    private const DROP = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select',
        'option', 'optgroup', 'textarea', 'fieldset', 'label', 'datalist', 'output', 'template', 'noscript', 'noembed',
        'noframes', 'svg', 'math', 'link', 'meta', 'base', 'head', 'title', 'audio', 'video', 'canvas', 'source', 'track',
        'param', 'dialog', 'menu', 'img', 'picture', 'map', 'area', 'slot', 'portal', 'plaintext', 'xmp', 'listing',
    ];

    /**
     * Elementen die in HTML geen inhoud hebben (void). De parser kan er toch inhoud onder hangen (bijvoorbeeld bij een niet
     * gesloten embed); die inhoud wordt dan gewoon verder opgeschoond in plaats van weggegooid. Het element zelf verdwijnt.
     */
    private const VOID = ['embed', 'img', 'input', 'link', 'meta', 'base', 'source', 'track', 'param', 'area'];

    /** Blokelementen die als container worden behandeld: hun inhoud blijft, de tag niet. */
    private const CONTAINERS = [
        'p', 'div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'blockquote', 'pre', 'address',
        'figure', 'figcaption', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'dl', 'dt', 'dd',
        'details', 'summary', 'center', 'li', 'hr', 'body', 'html',
    ];

    /** Inhoudsprofielen van de editor: L beperkt (vet, cursief, links), V uitgebreid (ook koppen en lijsten). */
    public const PROFILES = ['L', 'V'];
    public const DEFAULT_PROFILE = 'L';

    /** @var array<string, true>|null */
    private static ?array $fields = null;
    /** @var array<string, string>|null veldsleutel => profiel (L of V) */
    private static ?array $profiles = null;
    private static bool $forceUnavailable = false;
    private static bool $logged = false;

    // ------------------------------------------------------------------ welke velden rich text mogen zijn

    /**
     * Sleutels van velden die rich text mogen bevatten (config/rich_text.php).
     *
     * @return array<string, true>
     */
    public static function fields(): array
    {
        self::load();
        return self::$fields ?? [];
    }

    public static function isRichField(string $key): bool
    {
        return isset(self::fields()[$key]);
    }

    /**
     * Inhoudsprofiel van een rich-textveld voor de editor: 'L' (beperkt) of 'V' (uitgebreid), of null als het veld
     * geen rich-textveld is. Dit stuurt alleen de knoppen van de editor; de sanitizer blijft voor elk veld gelijk.
     */
    public static function profile(string $key): ?string
    {
        self::load();
        return self::$profiles[$key] ?? null;
    }

    /**
     * Alleen voor tests: een andere lijst velden gebruiken (null = terug naar het configuratiebestand).
     * Een lijst met sleutels krijgt het standaardprofiel (L); een map sleutel => profiel stelt het profiel per veld in.
     */
    public static function useFields(?array $keys): void
    {
        if ($keys === null) {
            self::$fields = null;
            self::$profiles = null;
            return;
        }
        [self::$fields, self::$profiles] = self::normalizeFields($keys);
    }

    private static function load(): void
    {
        if (self::$fields !== null && self::$profiles !== null) {
            return;
        }
        $file = base_path('config/rich_text.php');
        $raw = is_file($file) ? (array)require $file : [];
        [self::$fields, self::$profiles] = self::normalizeFields((array)($raw['fields'] ?? []));
    }

    /**
     * Accepteert een lijst ['sleutel', ...] (standaardprofiel) of een map ['sleutel' => 'L'|'V'].
     *
     * @param array<int|string, mixed> $raw
     * @return array{0: array<string, true>, 1: array<string, string>}
     */
    private static function normalizeFields(array $raw): array
    {
        $fields = [];
        $profiles = [];
        foreach ($raw as $name => $value) {
            if (is_string($name) && $name !== '') {
                $key = $name;
                $profile = is_string($value) && in_array($value, self::PROFILES, true) ? $value : self::DEFAULT_PROFILE;
            } elseif (is_int($name) && is_string($value) && $value !== '') {
                $key = $value;
                $profile = self::DEFAULT_PROFILE;
            } else {
                continue;
            }
            $fields[$key] = true;
            $profiles[$key] = $profile;
        }
        return [$fields, $profiles];
    }

    // ------------------------------------------------------------------ beschikbaarheid

    public static function available(): bool
    {
        return !self::$forceUnavailable
            && class_exists(DOMDocument::class)
            && function_exists('libxml_use_internal_errors')
            && function_exists('mb_encode_numericentity')
            && function_exists('mb_check_encoding');
    }

    /** Alleen voor tests: doet alsof DOMDocument ontbreekt. */
    public static function forceUnavailable(bool $value): void
    {
        self::$forceUnavailable = $value;
        self::$logged = false;
    }

    /**
     * Controles voor het diagnoseoverzicht (beheer en opdrachtregel). Bevat geen gevoelige gegevens.
     *
     * @return list<array{name: string, ok: bool, detail: string}>
     */
    public static function diagnose(): array
    {
        $checks = [];
        $checks[] = ['name' => 'PHP-versie', 'ok' => PHP_VERSION_ID >= 80200, 'detail' => PHP_VERSION];
        $checks[] = ['name' => 'Extensie dom (DOMDocument)', 'ok' => class_exists(DOMDocument::class), 'detail' => class_exists(DOMDocument::class) ? 'beschikbaar' : 'ONTBREEKT'];
        $checks[] = ['name' => 'Extensie libxml', 'ok' => function_exists('libxml_use_internal_errors'), 'detail' => defined('LIBXML_DOTTED_VERSION') ? 'versie ' . LIBXML_DOTTED_VERSION : 'ONTBREEKT'];
        $checks[] = ['name' => 'Extensie mbstring', 'ok' => function_exists('mb_encode_numericentity'), 'detail' => function_exists('mb_encode_numericentity') ? 'beschikbaar' : 'ONTBREEKT'];

        if (!self::available()) {
            $checks[] = ['name' => 'Opschoontest', 'ok' => false, 'detail' => 'overgeslagen: rich text is niet beschikbaar op deze server'];
            return $checks;
        }
        try {
            $sample = '<p onclick="x()">Hallo <script>alert(1)</script><b>wereld</b> <a href="javascript:alert(1)">link</a></p>';
            $result = self::sanitize($sample);
            $expected = '<p>Hallo <strong>wereld</strong> link</p>';
            $checks[] = ['name' => 'Opschoontest (script, eventhandler en javascript-link worden verwijderd)', 'ok' => $result === $expected, 'detail' => $result === $expected ? 'geslaagd' : 'onverwachte uitvoer: ' . $result];
        } catch (Throwable $e) {
            $checks[] = ['name' => 'Opschoontest', 'ok' => false, 'detail' => $e->getMessage()];
        }
        return $checks;
    }

    // ------------------------------------------------------------------ valideren voor opslaan

    /**
     * Controleert en schoont ingevoerde rich text voor opslag (milestone 2 gebruikt dit in de editors).
     * Lege of alleen uit verboden elementen bestaande invoer geeft een lege tekst zonder fout.
     *
     * @return array{html: string, error: string|null}
     */
    public static function prepare(mixed $raw, int $maxText = self::MAX_TEXT): array
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return ['html' => '', 'error' => 'Vul een geldige tekst in.'];
        }
        if (strlen($raw) > self::MAX_INPUT_BYTES) {
            return ['html' => '', 'error' => 'De tekst is te lang.'];
        }
        if (trim($raw) === '') {
            return ['html' => '', 'error' => null];
        }
        if (!self::available()) {
            self::logUnavailable();
            return ['html' => '', 'error' => self::UNAVAILABLE];
        }

        try {
            $clean = self::sanitize($raw);
        } catch (InvalidArgumentException $e) {
            return ['html' => '', 'error' => $e->getMessage()];
        }
        if ($clean === '') {
            return ['html' => '', 'error' => null];
        }
        if (strlen($clean) > self::MAX_HTML) {
            return ['html' => '', 'error' => 'De opgemaakte tekst is te lang.'];
        }
        if (self::textLength($clean) > $maxText) {
            return ['html' => '', 'error' => 'Dit veld mag hooguit ' . $maxText . ' tekens bevatten.'];
        }
        return ['html' => $clean, 'error' => null];
    }

    // ------------------------------------------------------------------ weergeven

    /**
     * Een tekstveld als element. Rich text alleen als het veld rich mag zijn EN de waarde expliciet als rich text is
     * opgeslagen; anders gewone tekst in precies de opmaak van de bestaande templates: <p class="...">tekst</p>.
     */
    public static function render(string $key, string $class = '', ?string $lang = null): string
    {
        $lang ??= Lang::current();
        $class = trim((string)preg_replace('/[^A-Za-z0-9_ -]+/', '', $class));
        $value = Lang::get($key, $lang);

        if (self::isRichField($key) && Content::isRich($key, $lang)) {
            try {
                $clean = self::sanitize($value);
            } catch (Throwable $e) {
                self::logUnavailable($e);
                // Nooit ongefilterde HTML: dan alleen als gewone, geescapete tekst.
                return self::plain($value, $class);
            }
            if ($clean === '') {
                return '';
            }
            return '<div class="' . e(trim($class . ' rich')) . '">' . $clean . '</div>';
        }

        return self::plain($value, $class);
    }

    private static function plain(string $value, string $class): string
    {
        return '<p' . ($class !== '' ? ' class="' . e($class) . '"' : '') . '>' . e($value) . '</p>';
    }

    // ------------------------------------------------------------------ sanitizer

    /**
     * Schoont HTML op tot de toegestane elementen. De uitvoer is volledig door deze klasse opgebouwd.
     *
     * @throws RuntimeException als DOMDocument ontbreekt
     * @throws InvalidArgumentException als de tekst te diep genest is om veilig te lezen (de parser zou stil afkappen)
     */
    public static function sanitize(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        if (!self::available()) {
            throw new RuntimeException(self::UNAVAILABLE);
        }

        if (!mb_check_encoding($html, 'UTF-8')) {
            $html = mb_scrub($html, 'UTF-8');
        }
        if (strlen($html) > self::MAX_INPUT_BYTES) {
            $html = mb_strcut($html, 0, self::MAX_INPUT_BYTES, 'UTF-8');
        }
        $html = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html);
        // Niet-ASCII als numerieke entiteiten: zo hoeft de parser geen tekenset te raden.
        $encoded = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $loaded = $document->loadHTML('<!DOCTYPE html><html><head></head><body>' . $encoded . '</body></html>', LIBXML_NONET | LIBXML_COMPACT);
            foreach (libxml_get_errors() as $error) {
                if (stripos($error->message, 'depth') !== false) {
                    throw new InvalidArgumentException(self::TOO_DEEP);
                }
            }
            $body = $loaded ? $document->getElementsByTagName('body')->item(0) : null;
            if (!$body instanceof DOMElement) {
                return '';
            }
            return self::blocks($body, 0);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Zichtbare tekst van opgeschoonde HTML (voor lengtecontrole en eventueel meta-teksten). */
    public static function plainText(string $html): string
    {
        $text = str_replace(['</p>', '</h2>', '</h3>', '</li>', '<br>'], ' ', $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    public static function textLength(string $html): int
    {
        return mb_strlen(self::plainText($html), 'UTF-8');
    }

    // ------------------------------------------------------------------ opbouw van de uitvoer

    /** Kinderen van een blokcontainer: bloklijst als HTML (p, h2, h3, ul, ol). Losse inline-inhoud wordt een p. */
    private static function blocks(DOMNode $parent, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            $text = self::tidy(self::text($parent->textContent));
            return $text === '' ? '' : '<p>' . $text . '</p>';
        }

        $out = '';
        $inline = '';
        $flush = static function () use (&$out, &$inline): void {
            $text = self::tidy($inline);
            if ($text !== '') {
                $out .= '<p>' . $text . '</p>';
            }
            $inline = '';
        };

        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText) {
                $inline .= self::text($child->nodeValue ?? '');
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue; // commentaar, verwerkingsinstructies en dergelijke
            }
            $name = strtolower($child->nodeName);
            if (in_array($name, self::VOID, true)) {
                if ($child->hasChildNodes()) {
                    $flush();
                    $out .= self::blocks($child, $depth + 1);
                }
                continue;
            }
            if (in_array($name, self::DROP, true)) {
                continue;
            }
            if (preg_match('/^h([1-6])$/', $name, $m) === 1) {
                $flush();
                $text = self::tidy(self::inline($child, $depth + 1, false, false, false));
                if ($text !== '') {
                    $tag = (int)$m[1] <= 2 ? 'h2' : 'h3';
                    $out .= '<' . $tag . '>' . $text . '</' . $tag . '>';
                }
                continue;
            }
            if ($name === 'ul' || $name === 'ol') {
                $flush();
                $items = self::items($child, $depth + 1);
                if ($items !== []) {
                    $out .= '<' . $name . '>' . implode('', array_map(static fn(string $i): string => '<li>' . $i . '</li>', $items)) . '</' . $name . '>';
                }
                continue;
            }
            if (in_array($name, self::CONTAINERS, true)) {
                $flush();
                $out .= self::blocks($child, $depth + 1);
                continue;
            }
            $inline .= self::inlineNode($child, $depth + 1, false, false, false);
        }
        $flush();
        return $out;
    }

    /**
     * Items van een lijst. Geneste lijsten worden platgeslagen (geen onbedoelde nesting): hun items komen als
     * eigen items direct na het item waar ze in stonden.
     *
     * @return list<string>
     */
    private static function items(DOMElement $list, int $depth): array
    {
        $items = [];
        if ($depth > self::MAX_DEPTH) {
            return $items;
        }
        foreach ($list->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text = self::tidy(self::text($child->nodeValue ?? ''));
                if ($text !== '') {
                    $items[] = $text;
                }
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $name = strtolower($child->nodeName);
            if (in_array($name, self::DROP, true) && !in_array($name, self::VOID, true)) {
                continue;
            }
            if ($name === 'ul' || $name === 'ol') {
                array_push($items, ...self::items($child, $depth + 1));
                continue;
            }
            if ($name !== 'li') {
                $text = self::tidy(self::inlineNode($child, $depth + 1, false, false, false));
                if ($text !== '') {
                    $items[] = $text;
                }
                continue;
            }

            $inline = '';
            $nested = [];
            foreach ($child->childNodes as $part) {
                if ($part instanceof DOMText) {
                    $inline .= self::text($part->nodeValue ?? '');
                } elseif ($part instanceof DOMElement) {
                    $partName = strtolower($part->nodeName);
                    if ($partName === 'ul' || $partName === 'ol') {
                        array_push($nested, ...self::items($part, $depth + 1));
                    } else {
                        $inline .= self::inlineNode($part, $depth + 1, false, false, false);
                    }
                }
            }
            $text = self::tidy($inline);
            if ($text !== '') {
                $items[] = $text;
            }
            array_push($items, ...$nested);
        }
        return $items;
    }

    private static function inline(DOMNode $parent, int $depth, bool $strong, bool $em, bool $link): string
    {
        $out = '';
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText) {
                $out .= self::text($child->nodeValue ?? '');
            } elseif ($child instanceof DOMElement) {
                $out .= self::inlineNode($child, $depth, $strong, $em, $link);
            }
        }
        return $out;
    }

    private static function inlineNode(DOMElement $element, int $depth, bool $strong, bool $em, bool $link): string
    {
        $name = strtolower($element->nodeName);
        if (in_array($name, self::VOID, true)) {
            return self::inline($element, $depth + 1, $strong, $em, $link);
        }
        if (in_array($name, self::DROP, true)) {
            return '';
        }
        if ($depth > self::MAX_DEPTH) {
            return self::text($element->textContent);
        }

        switch ($name) {
            case 'br':
                return '<br>';
            case 'strong':
            case 'b':
                $inner = self::inline($element, $depth + 1, true, $em, $link);
                return ($strong || self::empty($inner)) ? $inner : '<strong>' . $inner . '</strong>';
            case 'em':
            case 'i':
                $inner = self::inline($element, $depth + 1, $strong, true, $link);
                return ($em || self::empty($inner)) ? $inner : '<em>' . $inner . '</em>';
            case 'a':
                if ($link) {
                    return self::inline($element, $depth + 1, $strong, $em, true);
                }
                $href = self::safeHref($element->getAttribute('href'));
                if ($href === null) {
                    return self::inline($element, $depth + 1, $strong, $em, false);
                }
                $inner = self::inline($element, $depth + 1, $strong, $em, true);
                if (self::empty($inner)) {
                    return '';
                }
                $blank = strtolower(trim($element->getAttribute('target'))) === '_blank';
                return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"'
                    . ($blank ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . $inner . '</a>';
        }

        $inner = self::inline($element, $depth + 1, $strong, $em, $link);
        // Een blok midden in inline-inhoud (bijvoorbeeld een p in een kop): de woorden mogen niet aan elkaar plakken.
        $isBlock = in_array($name, self::CONTAINERS, true) || in_array($name, ['ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true);
        return $isBlock ? $inner . ' ' : $inner;
    }

    // ------------------------------------------------------------------ hulpfuncties

    /** Tekst uit een tekstknoop: spaties samenvoegen (zoals HTML) en escapen. */
    private static function text(string $value): string
    {
        $value = (string)preg_replace('/[ \t\r\n\f]+/', ' ', $value);
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Heeft deze (eigen, opgeschoonde) inline-HTML zichtbare inhoud? */
    private static function empty(string $inlineHtml): bool
    {
        return trim(strip_tags($inlineHtml)) === '';
    }

    /** Randen opschonen: spaties rond <br>, geen <br> aan het begin of eind, hooguit twee <br> achter elkaar. */
    private static function tidy(string $inline): string
    {
        $text = (string)preg_replace('/ {2,}/', ' ', $inline);
        $text = (string)preg_replace('/ *<br> */', '<br>', $text);
        $text = (string)preg_replace('/(<br>){3,}/', '<br><br>', $text);
        $text = trim($text, ' ');
        $text = (string)preg_replace('/^(<br>)+|(<br>)+$/', '', $text);
        $text = trim($text, ' ');
        return self::empty($text) ? '' : $text;
    }

    /**
     * Geeft de href terug als hij veilig is, anders null. Streng: spaties, stuurtekens en backslashes worden geweigerd;
     * entiteiten en procentcodering worden eerst gedecodeerd (ook dubbel) en onzichtbare tekens verwijderd voordat het
     * schema wordt beoordeeld, zodat vermomde varianten (java&#x09;script:, %6Aavascript:, ...) niet doorkomen.
     */
    public static function safeHref(string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || strlen($href) > 2000) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $href) === 1) {
            return null;
        }
        $whitespace = preg_match('/\s/u', $href);
        if ($whitespace !== 0) {
            return null; // spaties, of geen geldige UTF-8
        }

        $probe = $href;
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode(html_entity_decode($probe, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($decoded === $probe) {
                break;
            }
            $probe = $decoded;
        }
        $stripped = preg_replace('/[\x00-\x20\x7F-\x9F\x{00A0}\x{1680}\x{180E}\x{2000}-\x{200F}\x{2028}-\x{202F}\x{205F}-\x{2064}\x{3000}\x{FEFF}]+/u', '', $probe);
        if (!is_string($stripped)) {
            return null;
        }
        $probe = $stripped;

        $schemeProbe = self::scheme($probe);
        $schemeRaw = self::scheme($href);
        if ($schemeProbe !== null || $schemeRaw !== null) {
            if ($schemeProbe !== $schemeRaw || !in_array($schemeRaw, self::ALLOWED_SCHEMES, true)) {
                return null;
            }
            return self::validScheme($schemeRaw, $href) ? $href : null;
        }

        // Geen schema: alleen relatieve paden en ankers, nooit //host of een dubbele punt voor het eerste / ? #.
        if (str_starts_with($href, '//') || str_starts_with($probe, '//')) {
            return null;
        }
        if (str_contains(substr($probe, 0, strcspn($probe, '/?#')), ':')) {
            return null;
        }
        return $href;
    }

    private static function scheme(string $value): ?string
    {
        return preg_match('/^([a-z][a-z0-9+.\-]*):/i', $value, $m) === 1 ? strtolower($m[1]) : null;
    }

    private static function validScheme(string $scheme, string $href): bool
    {
        if ($scheme === 'http' || $scheme === 'https') {
            $parts = parse_url($href);
            return is_array($parts) && ($parts['host'] ?? '') !== '' && !preg_match('/["<>`]/', $href);
        }
        if ($scheme === 'mailto') {
            $rest = substr($href, 7);
            $address = strstr($rest, '?', true);
            $address = $address === false ? $rest : $address;
            return filter_var(rawurldecode($address), FILTER_VALIDATE_EMAIL) !== false && !preg_match('/["<>`]/', $href);
        }
        return preg_match('/^tel:\+?[0-9][0-9().\-]{2,29}$/i', $href) === 1;
    }

    private static function logUnavailable(?Throwable $e = null): void
    {
        if (!self::$logged) {
            self::$logged = true;
            error_log('Rich text: ' . ($e !== null ? $e->getMessage() : self::UNAVAILABLE));
        }
    }
}
