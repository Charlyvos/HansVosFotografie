<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Lang;

/** Pad binnen de projectmap. */
function base_path(string $relative = ''): string
{
    $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
    return $relative === '' ? $root : $root . '/' . ltrim($relative, '/');
}

/** HTML-escape voor uitvoer in templates. */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Vertaling in de huidige taal. */
function t(string $key): string
{
    return Lang::get($key);
}

/** Basis-URL zonder slash aan het eind: uit de configuratie, anders uit het verzoek. */
function site_origin(): string
{
    $configured = (string)Config::get('site_url', '');
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** Rendert een herbruikbaar onderdeel uit app/Views/partials. */
function partial(string $name, array $data = []): string
{
    return \App\Core\View::render('partials/' . $name, $data, null);
}

/** URL van een asset in public/assets, met bestandsdatum zodat de browser nieuwe versies ophaalt. */
function asset(string $path): string
{
    $file = base_path('public/assets/' . ltrim($path, '/'));
    $version = is_file($file) ? (string)filemtime($file) : '0';
    return '/assets/' . ltrim($path, '/') . '?v=' . $version;
}

/** Inline SVG-icoon (decoratief). */
function icon(string $name): string
{
    $paths = [
        'arrow-right' => '<path d="M3 12h16M13 6l6 6-6 6"/>',
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'arrow-left' => '<path d="M21 12H5M11 6l-6 6 6 6"/>',
        'arrow-down' => '<path d="M12 4v16M6 14l6 6 6-6"/>',
        'chevron-down' => '<path d="M6 9l6 6 6-6"/>',
        'camera' => '<path d="M4 8h3l1.5-2h7L17 8h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
        'trophy' => '<path d="M7 4h10v5a5 5 0 0 1-10 0zM7 6H4v2a3 3 0 0 0 3 3M17 6h3v2a3 3 0 0 1-3 3M12 14v4M8 20h8"/>',
        'frame' => '<rect x="4" y="5" width="16" height="14"/><path d="M7 15l3-4 3 3 2-2 2 3"/>',
        'cap' => '<path d="M2 9l10-5 10 5-10 5zM6 11v5c0 1.5 3 3 6 3s6-1.5 6-3v-5"/>',
        'youtube' => '<rect x="3" y="6" width="18" height="12" rx="3"/><path d="M10 9.5v5l4.5-2.5z"/>',
        'instagram' => '<rect x="4" y="4" width="16" height="16" rx="4.5"/><circle cx="12" cy="12" r="3.6"/><circle cx="17" cy="7" r=".6"/>',
    ];
    $inner = $paths[$name] ?? '';
    return '<svg class="icon icon--' . e($name) . '" viewBox="0 0 24 24" width="1em" height="1em" fill="none" '
        . 'stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" '
        . 'aria-hidden="true" focusable="false">' . $inner . '</svg>';
}

/** Markering voor inhoud die nog bevestigd moet worden. Alleen zichtbaar in de lokale omgeving. */
function todo(string $note = ''): string
{
    if (Config::get('env') !== 'local') {
        return '';
    }
    $label = $note !== '' ? $note : t('todo');
    return ' <span class="todo" title="' . e($label) . '">' . e(t('todo')) . '</span>';
}

/**
 * Een tekstveld als element: rich text alleen voor expliciet als rich text aangemerkte velden (zie App\Core\Rich),
 * anders gewone, geescapete tekst in <p class="...">. Rich text wordt bij weergave altijd opnieuw opgeschoond.
 */
function rich(string $key, string $class = ''): string
{
    return \App\Core\Rich::render($key, $class);
}

/**
 * De grootste beschikbare afbeeldingsvariant uit het resultaat van Portfolio::image() (voor de lightbox). Nooit het origineel:
 * alleen de geoptimaliseerde formaten uit srcset. Null als er geen bruikbare variant is.
 *
 * @param array<string, mixed>|null $image
 * @return array{src: string, srcset: string, width: int}|null
 */
function image_largest(?array $image): ?array
{
    if ($image === null || empty($image['srcset'])) {
        return null;
    }
    $best = null;
    foreach (explode(',', (string)$image['srcset']) as $candidate) {
        if (preg_match('/^\s*(\S+)\s+(\d+)w\s*$/', $candidate, $m) === 1 && ($best === null || (int)$m[2] > $best['width'])) {
            $best = ['src' => $m[1], 'width' => (int)$m[2]];
        }
    }
    return $best === null ? null : ['src' => $best['src'], 'srcset' => (string)$image['srcset'], 'width' => $best['width']];
}
