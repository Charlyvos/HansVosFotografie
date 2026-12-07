<?php
declare(strict_types=1);

/**
 * TIJDELIJKE inhoud voor het ontwerp: categorieen, diensten en video's.
 * Categorieen komen straks uit het CMS. Zodra er categorieen in de database staan
 * (bijvoorbeeld na scripts/import-photos.php), gebruikt de site die en niet dit bestand.
 *
 * 'key' van een categorie is de Nederlandse slug. Ook de mapnaam voor de import van foto's
 * (content-import/raw/{key}/). 'count' is het aantal placeholderfoto's zolang er geen echte foto's zijn.
 */
return [
    'portfolio_categories' => [
        [
            'key' => 'architectuur-industrie',
            'slot' => 'tile-architectuur',
            'count' => 30,
            'slug' => ['nl' => 'architectuur-industrie', 'en' => 'architecture-industry'],
            'title' => ['nl' => 'Architectuur & Industrie', 'en' => 'Architecture & Industry'],
        ],
        [
            'key' => 'mensen-aan-het-werk',
            'slot' => 'tile-mensen',
            'count' => 14,
            'slug' => ['nl' => 'mensen-aan-het-werk', 'en' => 'people-at-work'],
            'title' => ['nl' => 'Mensen aan het werk', 'en' => 'People at work'],
        ],
        [
            'key' => 'luchtfotografie',
            'slot' => 'tile-lucht',
            'count' => 20,
            'slug' => ['nl' => 'luchtfotografie', 'en' => 'aerial-photography'],
            'title' => ['nl' => 'Luchtfotografie', 'en' => 'Aerial photography'],
        ],
        [
            'key' => 'vrij-werk',
            'slot' => 'tile-vrij',
            'count' => 9,
            'slug' => ['nl' => 'vrij-werk', 'en' => 'personal-work'],
            'title' => ['nl' => 'Vrij werk', 'en' => 'Personal work'],
        ],
    ],

    // 'featured' => true: de dienst staat bij de eerste keer seeden op de homepage (daarna beheert het CMS dit).
    'services' => [
        ['key' => 'architecture', 'featured' => true, 'slug' => ['nl' => 'architectuurfotografie', 'en' => 'architectural-photography'],
         'title' => ['nl' => 'Architectuurfotografie', 'en' => 'Architectural photography']],
        ['key' => 'corporate', 'featured' => true, 'slug' => ['nl' => 'bedrijfsfotografie', 'en' => 'corporate-photography'],
         'title' => ['nl' => 'Bedrijfsfotografie', 'en' => 'Corporate photography']],
        ['key' => 'construction', 'featured' => true, 'slug' => ['nl' => 'bouwfotografie', 'en' => 'construction-photography'],
         'title' => ['nl' => 'Bouwfotografie', 'en' => 'Construction photography']],
        ['key' => 'drone', 'featured' => true, 'slug' => ['nl' => 'dronefotografie', 'en' => 'drone-photography'],
         'title' => ['nl' => 'Dronefotografie', 'en' => 'Drone photography']],
        ['key' => 'people', 'slug' => ['nl' => 'mensen-aan-het-werk', 'en' => 'people-at-work'],
         'title' => ['nl' => 'Mensen aan het werk', 'en' => 'People at work']],
        ['key' => 'realestate', 'slug' => ['nl' => 'vastgoedfotografie', 'en' => 'real-estate-photography'],
         'title' => ['nl' => 'Vastgoedfotografie', 'en' => 'Real estate photography']],
    ],

    // Boeken, publicaties, prijzen en exposities voor de pagina Over Hans. Nog niet bekend: niets verzinnen.
    // Voeg per onderdeel regels toe in deze vorm: ['year' => '2019', 'title' => 'Titel', 'detail' => 'Plaats of uitgever'].
    // 'detail' is optioneel. Zolang een lijst leeg is, staat er "Overzicht volgt".
    'publications' => [
        'books' => [],
        'publications' => [],
        'awards' => [],
        'exhibitions' => [],
    ],

    // Video's die op de huidige site staan (titels). De links zijn nog niet bekend: 'url' invullen
    // met een bevestigde https-link, dan wordt de tegel een link.
    'videos' => [
        ['title' => 'Lijnen lijnen lijnen', 'url' => ''],
        ['title' => 'Landschappen', 'url' => ''],
        ['title' => 'Praag', 'url' => ''],
        ['title' => 'Parkeerplaatsen', 'url' => ''],
    ],
];
