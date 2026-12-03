<?php
declare(strict_types=1);

/**
 * Vaste redirects van oude WordPress-URL's naar nieuwe URL's: oud pad => nieuw pad.
 * Sleutels in kleine letters, met slash aan het eind.
 * Redirects die Hans later in het CMS toevoegt komen in de tabel `redirects`.
 *
 * Bekende oude URL's die ongewijzigd blijven (dus geen redirect nodig):
 * /, /portfolio/, /workshops/, /contact/, /en/, /en/portfolio/, /en/prints/, /en/workshops/, /en/contact/
 */
return [
    '/afdrukken/' => '/fotoprints/',
];
