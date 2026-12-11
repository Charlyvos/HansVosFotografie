<?php

declare(strict_types=1);

/**
 * Bouwt een tijdelijke importmap op basis van de fotocatalogus.
 * Originele foto's worden nooit verplaatst of gewijzigd.
 */

$root = dirname(__DIR__);
$catalogFile = $root . '/photo-catalog/data/categories.json';
$photoRoot = $root . '/photos-clean';
$targetRoot = $root . '/content-import/catalog-staging';

$mapping = [
    'architectuur' => 'architectuur-industrie',
    'mensen' => 'mensen-aan-het-werk',
    'luchtfotografie' => 'luchtfotografie',
    'vrijwerk' => 'vrij-werk',
    // Verborgen categorie in de mediabibliotheek (niet publiek), zie PhotoImporter::HIDDEN_CATEGORIES.
    'websitebeelden' => 'websitebeelden',
];

function stop(string $message): never
{
    fwrite(STDERR, "\nFOUT: {$message}\n");
    exit(1);
}

if (!is_file($catalogFile)) {
    stop("Catalogus niet gevonden: {$catalogFile}");
}

if (!is_dir($photoRoot)) {
    stop("Fotomap niet gevonden: {$photoRoot}");
}

if (is_dir($targetRoot)) {
    stop(
        "De tijdelijke importmap bestaat al: {$targetRoot}\n" .
        "Verwijder deze map eerst handmatig als je opnieuw wilt opbouwen."
    );
}

$catalog = json_decode(
    file_get_contents($catalogFile),
    true,
    512,
    JSON_THROW_ON_ERROR
);

if (!is_array($catalog)) {
    stop('De catalogus heeft geen geldige structuur.');
}

if (!mkdir($targetRoot, 0755, true)) {
    stop('Kan de tijdelijke importmap niet aanmaken.');
}

foreach ($mapping as $category) {
    if (!mkdir($targetRoot . '/' . $category, 0755, true)) {
        stop("Kan categor map niet aanmaken: {$category}");
    }
}

$stats = [
    'linked' => 0,
    'missing' => [],
    'ignored' => 0,
    'categories' => array_fill_keys(array_values($mapping), 0),
];

$usedNames = [];

foreach ($catalog as $relativePath => $assignedCategories) {
    if (!is_string($relativePath) || !is_array($assignedCategories)) {
        continue;
    }

    $selectedCategories = array_intersect(
        array_keys($mapping),
        $assignedCategories
    );

    if ($selectedCategories === []) {
        $stats['ignored']++;
        continue;
    }

    // Alleen relatieve paden binnen photos-clean toestaan.
    $relativePath = str_replace('\\', '/', $relativePath);

    if (
        str_starts_with($relativePath, '/') ||
        preg_match('~(^|/)\.\.(/|$)~', $relativePath)
    ) {
        stop("Ongeldig cataloguspad: {$relativePath}");
    }

    $source = $photoRoot . '/' . $relativePath;

    if (!is_file($source)) {
        $stats['missing'][] = $relativePath;
        continue;
    }

    $realSource = realpath($source);
    $realRoot = realpath($photoRoot);

    if (
        $realSource === false ||
        $realRoot === false ||
        !str_starts_with($realSource, $realRoot . DIRECTORY_SEPARATOR)
    ) {
        stop("Bestand valt buiten photos-clean: {$relativePath}");
    }

    foreach ($selectedCategories as $originalCategory) {
        $category = $mapping[$originalCategory];
        $directory = $targetRoot . '/' . $category;

        $filename = basename($relativePath);
        $destination = $directory . '/' . $filename;

        // Voorkom naamconflicten binnen dezelfde categorie.
        if (isset($usedNames[$category][$filename])) {
            $hash = substr(md5($relativePath), 0, 8);
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $base = pathinfo($filename, PATHINFO_FILENAME);

            $filename = $base . '-' . $hash . ($extension !== '' ? '.' . $extension : '');
            $destination = $directory . '/' . $filename;
        }

        if (file_exists($destination) || is_link($destination)) {
            stop("Dubbele bestandsnaam: {$destination}");
        }

        if (!symlink($realSource, $destination)) {
            stop("Kan symbolische link niet maken: {$destination}");
        }

        $usedNames[$category][$filename] = true;
        $stats['linked']++;
        $stats['categories'][$category]++;
    }
}

echo "\nIMPORTMAP AANGEMAAKT\n";
echo "====================\n";
echo "Bron: {$photoRoot}\n";
echo "Doel: {$targetRoot}\n\n";

foreach ($stats['categories'] as $category => $count) {
    echo str_pad($category, 28) . $count . " foto('s)\n";
}

echo "\nTotaal aantal links: {$stats['linked']}\n";
echo "Overgeslagen catalogusregels: {$stats['ignored']}\n";
echo "Ontbrekende geselecteerde bestanden: " . count($stats['missing']) . "\n";

foreach ($stats['missing'] as $file) {
    echo "  ONTBREEKT: {$file}\n";
}

echo "\nOriginele foto's zijn niet gewijzigd.\n";
