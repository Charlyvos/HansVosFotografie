# Mijlpaal 4: afbeeldingen van pagina's kiezen uit de mediabibliotheek

## Wat is aangepast

In de pagina-editor (`/beheer/paginas/{pagina}/{taal}/`) staat nu boven het tekstformulier een blok **Afbeeldingen**. Per afbeeldingsplek zie je een preview, de naam van de gekozen foto (of dat er nog geen CMS-afbeelding is gekoppeld) en de knoppen **Foto kiezen / Andere foto kiezen** en **Koppeling wissen**. Foto kiezen opent een kiezer met thumbnails en bestandsnamen van alle actieve foto's (zoeken en categoriefilter, 24 per pagina). De keuze geldt voor de taal die je geopend hebt.

Kiezen en wissen gaat meteen en staat los van het tekstformulier (sla tekstwijzigingen eerst op). De teksteditor zelf is niet veranderd.

## Beheerbare afbeeldingsposities

| Pagina | Plekken (slot) |
|---|---|
| Homepage | `hero`, `portrait` (foto bij Over Hans), `contact-bg` |
| Portfolio | `hero-portfolio` |
| Over Hans | `hero-about`, `about-photo` |
| Diensten | `hero-services` |
| Fotoprints | `hero-prints`, `print-example-1`, `print-example-2` |
| Workshops | `hero-workshops`, `workshop-camera`, `workshop-darkroom` |
| Contact | `hero-contact` |

Niet beheerbaar (bewust): dienstafbeeldingen (`service-*`), portfoliotegels en portfolioselectie. Nieuwe posities toevoegen: een regel onder `'images'` in `config/page_types.php`.

## Hoe de koppeling technisch werkt

- Een koppeling is een rij in `page_content`: `field_key = 'image:{slot}'`, `field_type = 'image'`, `media_id = photos.id`, `field_value = NULL`, per pagina en taal (bestaande unieke sleutel `page_id, lang, field_key`). De kolommen bestonden al (migratie 003). Tekstvelden gebruiken `image:`-sleutels niet, dus de bestaande tekstlogica, het paginaoverzicht en het seed-script merken er niets van.
- `App\Core\PageImages::find($slot, $lang)` leest de koppelingen (één query per taal per verzoek). Alleen slots uit `config/page_types.php`, alleen bij hun eigen pagina, alleen voor niet-gearchiveerde foto's met bruikbare formaten. Het resultaat komt van `Portfolio::image()` (nu `public`): dezelfde varianten, `srcset` en URL's (`/media/photos/...`) als de rest van de site.
- De partial `photo.php` kiest in deze volgorde: foto uit de aanroep, CMS-afbeelding voor dit slot en deze taal, testfoto in `public/assets/img/slots/`, placeholder. Template, CSS-klassen, alt-teksten en `sizes` zijn ongewijzigd.
- `App\Admin\PageImageAdmin` schrijft: controleert server-side pagina, taal, plek en media-id (alleen cijfers; foto bestaat, is niet gearchiveerd en heeft formaten), alles in een transactie. Wissen verwijdert alleen de rij in `page_content`. Foto's en bestanden worden nooit aangeraakt.
- Beveiliging: bestaande inlog, CSRF-token op elke POST, prepared statements, geen scripts of inline stijlen (past bij de CSP), logboek (`page_image_set`, `page_image_clear`) met pagina, taal, plek en foto-id.
- Wordt een gekoppelde foto later gearchiveerd, dan toont de site weer de standaardafbeelding (zoals de rest van de site bij archiveren); de koppeling blijft bewaard en de editor waarschuwt. Terugzetten van de foto brengt de koppeling terug.
- Kleine extra: `og:image` volgt de gekozen hero per taal (anders zoals voorheen).

## Database-migratie

**Niet nodig.** Er is geen nieuwe migratie; `media_id` en `field_type` bestaan sinds migratie 003. Er is bewust geen foreign key op `media_id` (zie `docs/MEDIA.md`); de controle gebeurt in de applicatie.

## Gewijzigde en nieuwe bestanden

Nieuw: `app/Core/PageImages.php`, `app/Admin/PageImageAdmin.php`, `app/Views/admin/page-image.php`, `tests/page-images.php`, dit bestand.
Gewijzigd: `config/page_types.php`, `app/Core/Content.php`, `app/Models/Portfolio.php` (alleen `image()` nu `public`), `app/Views/partials/photo.php`, `app/Controllers/PageController.php` (og:image), `app/Admin/AdminController.php`, `app/Views/admin/page-edit.php`, `public/assets/css/admin.css`, `scripts/dev.sh` (testlus).

## Lokaal uitvoeren

```bash
cd ~/Desktop/HansVosFotografie
# zip uitpakken over het project (alleen deze bestanden), daarna:
bash scripts/dev.sh test
php tests/baseline.php --check
```

Geen migratie en geen seed nodig. Daarna handmatig: log in op `/beheer/`, open Pagina's > Over Hans, kies bij "Foto van Hans" een foto, controleer `/over-hans/`, kies bij Engels een andere foto en controleer `/en/about/`, wis de koppeling.

## Tests

Nieuw: `tests/page-images.php` (74 controles): koppelen NL en EN, verschillende en gelijke foto's per taal, vervangen, wissen met terugval, afwijzen van niet-bestaande, gearchiveerde en ongeldige id's, 404 voor ongeldige plekken, CSRF en toegang, databasefout, weergave op de publieke site, behoud van tekstinhoud, geen upload/migratie. Bestaande tests zijn niet gewijzigd. De nulmeting (`baseline.php --check`) is identiek.

In mijn omgeving (PHP 8.3, SQLite, niet MySQL en niet in een browser) uitgevoerd: smoke 139/139, cms 85/85, content 66/66, media 58/58, media-admin 109/109, page-images 74/74, baseline 66/66. Onveranderd t.o.v. de aangeleverde broncode falen de bekende oudere punten: `pages.php` 1 (dienstenpagina-opslaan) en `services.php` 3 (verplaatsen, volgorde met nummers, migratie 004-controle). Niet opgelost.

## Aandachtspunten STRATO

- Geen migratie of nieuwe PHP-extensie nodig. Zet de bestanden uit de ZIP over de bestaande site; `config.local.php`, database en `public/media` blijven ongemoeid.
- Standaardafbeeldingen staan in `public/assets/img/slots/` (niet in git). Die moeten op de server aanwezig blijven, anders valt een gewiste koppeling terug op een placeholder.
- De ZIP met de bron bevatte `app/Core/Config.php` en `config/config.php` niet; die heb ik alleen in mijn testomgeving nagemaakt en niet meegeleverd. Controleer of ze in je repository staan.
- Het mediaoverzicht waarschuwt nog niet dat een foto op een pagina gebruikt wordt; archiveren van zo'n foto laat de site terugvallen op de standaard (zie hierboven). Dat kan een vervolgstap zijn.
- Niet getest: weergave in een browser en MySQL (alleen standaard-SQL gebruikt).
