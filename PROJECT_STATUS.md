# PROJECT_STATUS

Laatst bijgewerkt: 6 december 2026

## Klaar

- Huidige website onderzocht, lokale omgeving ingericht (PHP 8.4.28, Node 24, Homebrew), architectuur gekozen (PHP server-side rendering, SQLite met PDO).
- Router (NL/EN, vertaalde slugs, slash-normalisatie), configuratie, migraties, databaseschema, lokale start/stop (`scripts/dev.sh`).
- **Portfolio:** een pagina `/portfolio/` met tabs per categorie (Architectuur & industrie, Mensen aan het werk, Luchtfotografie, Vrij werk), zonder paginaverversing bij wisselen, het gekozen tabblad in de URL (`#slug`), horizontaal scrollbaar op mobiel, toetsenbordbediening. Per tabblad een **masonry-raster** (CSS-kolommen: 1, 2 of 3) waarin elke foto zijn eigen beeldverhouding houdt. Geen paginering. Zonder JavaScript staan alle categorieen onder elkaar.
- Oude categorie-URL's sturen door naar het tabblad (`/portfolio/luchtfotografie/` wordt `/portfolio/#luchtfotografie`).
- **Foto's:** `scripts/import-photos.php` zet echte foto's in het portfolio (WebP-formaten zonder metadata, database). Het portfolio, de homepage-tegels en de selectie lezen uit de database en vallen terug op placeholders.
- **Pagina's volgens de mockups:** Home, Over Hans, Diensten (zes diensten), Fotoprints, Workshops, Contact, in NL en EN, met dezelfde header, footer en mobiele navigatie.
- **Homepage:** hero (donker), Over Hans (licht), Diensten (donker, vier uitgelichte diensten met dezelfde titels en teksten als de dienstenpagina), portfolioselectie (licht, asymmetrisch), contact (donker).
- **Over Hans:** kopje 'Stijl' (was 'Visie'), blok 'Inspiratie' verwijderd, boeken/publicaties/prijzen/exposities typografisch in vier groepen.
- **Diensten:** geen herhaalde portfolioknoppen meer; een algemene verwijzing onderaan.
- **Contactformulier:** werkt op homepage en contactpagina, met validatie, formuliertoken, verborgen veld, beperking per uur, eigen SMTP-client (of `mail()`), lokaal als `.eml`-bestand. Zie `docs/CONTACT_FORM.md`.
- **SEO:** unieke title en beschrijving per pagina en taal, canonical, hreflang, Open Graph, JSON-LD (WebSite, Person), `sitemap.xml`, `robots.txt` (blokkeert alles zolang `noindex` aan staat).
- **CMS, mijlpaal 2b (centraal paginabeheer):** `/beheer/paginas/` met overzicht van alle zeven pagina's (NL/EN aanwezig, status) en een editor per pagina en taal met alleen de velden van het paginatype, validatie aan de serverkant, CSRF, alles-of-niets opslaan en logboek. De zes diensten zijn bewerkbaar op de dienstenpagina. Geen databasewijziging, publieke site ongewijzigd. Zie `docs/CMS.md`. Nieuwe tests: `tests/pages.php`; de code is zonder PHP-runtime geschreven en nog niet lokaal uitgevoerd.
- **CMS, mijlpaal 2c (dienstenbeheer):** `/beheer/diensten/` met overzicht, nieuwe dienst, bewerken (NL en EN), publiceren, uitlichten op de homepage, archiveren en reactiveren (niets wordt verwijderd) en volgorde. Ankers per taal automatisch afgeleid van de titel bij het aanmaken en daarna stabiel; bewust aanpassen kan met behoud van het oude anker als alias. Eén bron voor de website: `App\Models\Services` (dienstenpagina, homepage, menu). Migratie 004. De zes bestaande diensten, hun ankers, id's en de homepage blijven ongewijzigd. Zie `docs/CMS.md`. Nieuwe tests: `tests/services.php`; de code is zonder PHP-runtime geschreven en nog niet lokaal uitgevoerd.
- Tests: `bash scripts/dev.sh test` (router, vertalingen, bento-indeling, portfolio in database, import met omgevingscontrole, alle pagina's NL/EN, homepage, masonry, oude URL's, contactformulier, SEO, databaseschema). Laatste uitkomst van de gebruiker, op de vorige versie: 103 controles, 98 geslaagd, 5 mislukt (alle vijf de foto-import). Op deze versie zijn de tests nog niet uitgevoerd.

## Technische keuzes

| Onderwerp | Keuze | Status |
|---|---|---|
| Architectuur | PHP 8.4, server-side rendering, vanilla CSS en JS, geen externe pakketten | Gekozen |
| Database | SQLite via PDO, schema geschikt voor MySQL | SQLite voorlopig, definitief na test op STRATO |
| Portfolio | Een pagina met tabs, alle foto's per tab, masonry-raster (CSS-kolommen) | Besloten |
| Fotoverwerking | Importscript (GD, WebP). In het CMS later in de browser | Script klaar, CMS nog te bouwen |
| Formulier | Eigen SMTP-client, tokens zonder sessies | Gekozen |
| URL's | Eindigen op slash, aparte NL/EN-slugs | Besloten |
| Header | Vast, transparant over de hero, donker na scrollen | Voorstel |

## Nog te doen

1. Foto's van Hans importeren en de pagina's beoordelen met echte beelden.
2. Open punten van `docs/OPEN_PUNTEN.md` aanleveren.
3. Fullscreen fotoweergave (lightbox) volgens de mockup.
4. CMS: inloggen, foto-upload met verwerking in de browser, categorieen, teksten, instellingen, redirects.
5. Projectpagina's/fotodetailpagina als dat gewenst blijft.
6. Privacyverklaring en voorwaarden.
7. Migratie van de rest van de inhoud uit WordPress en lijst met oude URL's voor redirects.
8. Test op STRATO (PHP-versie, SQLite en schrijfrechten, `.htaccess`, uploadlimieten, SMTP).
9. Back-up WordPress en omschakeling (`noindex` uit, `site_url` instellen).

## Problemen en risico's

- De foto-import faalde in 5 van 103 controles. De oorzaak is zonder uitvoering niet vast te stellen; de import is robuust gemaakt en bevat nu een omgevingscontrole (`bash scripts/dev.sh import --check`). Zie de opleverdocumentatie.
- De code is geschreven zonder PHP te kunnen uitvoeren. De eerste lokale testrun is de echte controle; meld afwijkingen of fouten.
- Beeldverwerking van zeer grote foto's: geheugen. Zie `docs/PORTFOLIO_IMPORT.md`.
- MySQL is voorbereid maar niet getest.
- STRATO is nog niet getest. Diagnose staat klaar in `scripts/strato-test/` en wordt in de migratiefase gebruikt.
