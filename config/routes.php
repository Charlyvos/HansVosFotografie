<?php
declare(strict_types=1);

/**
 * Vaste pagina's: routesleutel => taal => slug.
 * Een lege slug is de homepage. De standaardtaal (nl) heeft geen prefix, de overige talen wel (/en/).
 * URL's eindigen altijd op een slash, net als op de huidige WordPress-site.
 *
 * Slugs van vaste pagina's staan bewust in code en niet in het CMS: een wijziging
 * zou SEO-waarde kosten. De categorieen van het portfolio zijn tabs op /portfolio/ (geen eigen routes);
 * oude categorie-URL's worden doorgestuurd (zie App\Models\Portfolio::legacyRedirect).
 */
return [
    'home'      => ['nl' => '',           'en' => ''],
    'portfolio' => ['nl' => 'portfolio',  'en' => 'portfolio'],
    'about'     => ['nl' => 'over-hans',  'en' => 'about'],
    'services'  => ['nl' => 'diensten',   'en' => 'services'],
    'prints'    => ['nl' => 'fotoprints', 'en' => 'prints'],
    'workshops' => ['nl' => 'workshops',  'en' => 'workshops'],
    'contact'   => ['nl' => 'contact',    'en' => 'contact'],
];
