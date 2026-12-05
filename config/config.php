<?php
declare(strict_types=1);

/**
 * Standaardconfiguratie (gaat mee in de repository).
 * Eigen instellingen voor lokaal of productie komen in config/config.local.php.
 * Dat bestand staat in .gitignore en overschrijft deze waarden.
 */
return [
    // 'local' toont foutdetails en de statuspagina /_status. Alles anders gedraagt zich als productie.
    'env' => 'production',

    'timezone' => 'Europe/Amsterdam',

    // Basis-URL voor canonical en hreflang, zonder slash op het eind.
    // Leeg: afleiden uit het verzoek (alleen bedoeld voor lokaal testen).
    'site_url' => '',

    // Zolang de site in ontwikkeling is: zoekmachines buiten houden.
    // Zet op false bij de livegang.
    'noindex' => true,

    'languages' => ['nl', 'en'],
    'default_language' => 'nl',

    'app' => [
        // Geheime sleutel voor formuliertokens. Leeg: wordt automatisch aangemaakt in storage/app.key.
        'secret' => '',
    ],

    // Beheeromgeving (/beheer), zie docs/CMS.md.
    'admin' => [
        // Alleen nodig om de eerste beheerder via de website aan te maken (/beheer/installatie/).
        // Leeg laten in dit bestand: zet de code in config/config.local.php op de plek waar de site draait,
        // minimaal 24 tekens, en haal hem daar weer weg zodra de beheerder bestaat.
        'setup_code' => '',
    ],

    // Contactformulier: zie docs/CONTACT_FORM.md voor wat er ingesteld moet worden.
    'mail' => [
        // 'log' schrijft berichten naar storage/mail (voor lokaal testen), 'smtp' of 'mail' verstuurt echt.
        'transport' => 'log',
        'to' => '',          // adres dat de berichten ontvangt
        'from' => '',        // afzenderadres, bij voorkeur op het eigen domein
        'from_name' => 'Website Hans Vos Fotografie',
        'smtp' => [
            'host' => '',
            'port' => 465,
            'encryption' => 'ssl',   // 'ssl' (poort 465), 'tls' (STARTTLS, poort 587) of 'none'
            'username' => '',
            'password' => '',
        ],
    ],

    // Contactgegevens die op de contactpagina getoond worden. ALLEEN invullen na bevestiging.
    // Lege velden worden niet getoond.
    'contact' => [
        'email' => '',
        'phone' => '',
        'address' => '',     // meerdere regels scheiden met een |
    ],

    // Sociale media: alleen invullen met een bevestigde https-URL. Lege velden worden niet getoond.
    'social' => [
        'youtube' => '',
        'instagram' => '',
        'linkedin' => '',
    ],

    'db' => [
        // 'sqlite' of 'mysql'
        'driver' => 'sqlite',
        'sqlite' => [
            // Relatief aan de projectmap, of een absoluut pad.
            'path' => 'storage/database/hansvos.sqlite',
        ],
        'mysql' => [
            'host' => 'localhost',
            'port' => 3306,
            'name' => '',
            'user' => '',
            'password' => '',
            'charset' => 'utf8mb4',
        ],
    ],
];
