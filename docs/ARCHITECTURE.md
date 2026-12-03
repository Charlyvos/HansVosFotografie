# Architectuur

## Eisen die de keuze bepalen

1. Hans beheert de inhoud zelf. Hij kan geen build draaien.
2. Goede SEO: volledige HTML voor zoekmachines, per pagina metadata, hreflang.
3. NL en EN met eigen slugs.
4. STRATO shared hosting, PHP 8.4, geen permanente Node-server.
5. Veel foto's, snelle weergave.
6. Eenvoudig te onderhouden op lange termijn.

## Vergelijking

| | React + Vite (SPA) | Astro (statisch) | PHP server-side rendering | Hybride (PHP + React-eilanden) |
|---|---|---|---|---|
| Draait op STRATO zonder Node | Ja, als statische bestanden | Ja, als statische bestanden | Ja | Ja |
| Inhoud na CMS-wijziging direct zichtbaar | Ja, via API, in de browser | Nee, vereist een nieuwe build | Ja | Ja |
| Volledige HTML voor Google | Nee, behalve met voorrenderen. Voorrenderen vereist een build bij elke wijziging | Ja | Ja | Ja |
| Hans kan zelfstandig publiceren | Ja, maar SEO-zwak | Nee | Ja | Ja |
| Metadata per pagina uit het CMS | Alleen via extra PHP-laag | Alleen bij een build | Direct | Direct |
| Complexiteit | Middel (twee werelden) | Middel (build-keten) | Laag | Hoog |
| Onderhoud op lange termijn | Afhankelijk van npm-ecosysteem | Afhankelijk van npm-ecosysteem | Weinig afhankelijkheden | Beide werelden |

## Keuze

**PHP 8.4 met server-side rendering**, vanilla CSS en kleine JavaScript-modules waar interactie nodig is (fullscreen-fotoweergave, sorteren door slepen, fotoverwerking in de browser).

Redenen:

- Een CMS dat Hans zelf gebruikt vraagt om pagina's die direct uit de database worden opgebouwd. Statische generatie (Astro, voorrenderen met React) vereist een build bij elke wijziging, en die draait niet op shared hosting.
- Een SPA stuurt zoekmachines een lege pagina en laat de inhoud pas in de browser verschijnen. Voor een site waar zoekverkeer op "architectuurfotograaf" en "dronefotograaf" telt, is dat een onnodig risico.
- Metadata, hreflang, canonical en JSON-LD komen direct uit dezelfde database.
- Weinig afhankelijkheden betekent minder werk bij updates over de jaren.
- Een paginacache (gegenereerde HTML-bestanden) geeft snelheid zonder extra infrastructuur.

Aanpassing ten opzichte van het eerste voorstel (React + Vite): dat ging uit van voorrenderen, wat niet samengaat met een CMS dat Hans zelf bedient.

## Hoofdlijnen

- Eén front controller (`public/index.php`) met een router. Pretty URL's via `.htaccess`.
- Templates in `app/Views`, taalbestanden voor vaste teksten, vertaalde slugs uit de database.
- SQLite via PDO in `storage/database` (voorlopig, zie hieronder).
- Beheeromgeving onder `/beheer`: serverside pagina's met kleine JavaScript-modules.
- Fotoverwerking in de browser: inlezen met EXIF-oriëntatie, verkleinen in meerdere formaten, WebP, metadata (inclusief GPS) vervalt, bestanden één voor één of met beperkte gelijktijdigheid uploaden met herhaalpoging.
- Beveiliging: `password_hash`, sessies met veilige cookie-instellingen, CSRF-token, rate limiting op inloggen en contactformulier, validatie van uploads op type en grootte.

## Datamodel (schets)

- `photos` (bestandsnamen per formaat, afmetingen, jaartal, kleur of zwart-wit, uitgelicht)
- `photo_translations` (taal, titel, omschrijving, locatie, alt-tekst)
- `categories`, `projects` en hun vertalingen (taal, titel, omschrijving, slug)
- `photo_category` en `photo_project` (veel-op-veel, met positie)
- `pages` en `page_translations` (inhoud, slug, SEO-titel, meta description)
- `settings`, `users`, `redirects`, `contact_messages` (optioneel)

## Nog te bevestigen op STRATO

- `.htaccess`-rewrites werken (anders is een andere routing nodig).
- `pdo_sqlite` aanwezig en schrijfrechten op de databasemap.
- PHP 8.4 instelbaar voor het (sub)domein.
- Opslag buiten de publieke map mogelijk (anders `.htaccess`-bescherming).
- Upload- en tijdslimieten, mail via SMTP.

Als SQLite niet blijkt te werken, valt de keuze terug op MySQL. Het datamodel blijft hetzelfde.

## Portfolio

- Een pagina `/portfolio/` met een tabblad per categorie. Alle categorieen zitten in de HTML (goed voor zoekmachines en zonder JavaScript leesbaar); met JavaScript is er een paneel tegelijk zichtbaar. De afbeeldingen laden uitgesteld, ook in verborgen panelen.
- Foto's en categorieen komen uit de database (`photos`, `photo_translations`, `categories`, `category_translations`, `photo_category`). Zonder categorieen in de database toont de site placeholders (`config/placeholder_content.php`).
- Het raster is een masonry van CSS-kolommen (1, 2 of 3 kolommen). Elke foto krijgt via `aspect-ratio` zijn eigen verhouding uit de afmetingen in de database, dus geen bijsnijden en geen verspringen tijdens het laden. De bento-indeling (`App\Core\Bento`) wordt alleen nog gebruikt voor de portfolioselectie op de homepage.
- Oude categorie-URL's sturen door naar het tabblad (`App\Models\Portfolio::legacyRedirect`).
- Het importscript (`scripts/import-photos.php`) vervangt tot het CMS er is het uploaden: het maakt WebP-formaten en legt ze in de database vast.

## Contactformulier

POST naar de contactpagina, verwerkt door `App\Controllers\ContactController`. Beveiliging met een ondertekend token (geen sessies nodig), een verborgen veld en een beperking per uur. Mail via een eigen SMTP-client (`App\Core\Mailer`) zonder externe pakketten. Zie `docs/CONTACT_FORM.md`.
