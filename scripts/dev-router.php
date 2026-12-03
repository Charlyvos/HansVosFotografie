<?php
declare(strict_types=1);

/**
 * Router voor de ingebouwde PHP-server (alleen lokaal). Doet wat public/.htaccess op Apache doet:
 * bestaande bestanden in public/ direct uitleveren, al het andere naar index.php.
 */

$root = realpath(dirname(__DIR__) . '/public');
$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

if ($root !== false && $path !== '/' && !str_contains($path, "\0")) {
    $file = realpath($root . $path);
    if (
        $file !== false
        && is_file($file)
        && str_starts_with($file, $root . DIRECTORY_SEPARATOR)
        && !str_starts_with(basename($file), '.')
        && !str_ends_with($file, '.php')
    ) {
        return false; // statisch bestand: laat de PHP-server het afhandelen
    }
}

require dirname(__DIR__) . '/public/index.php';
