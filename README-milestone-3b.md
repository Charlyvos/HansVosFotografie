# Milestone 3b – CMS-mediabeheer (installatienotities)

Dit bestand hoort niet in de repository; je mag het na het lezen weggooien.

## Belangrijk vooraf
- **Niets hiervan is uitgevoerd.** In de omgeving waarin dit is gebouwd is geen PHP beschikbaar. De PHP-code en de nieuwe test zijn dus
  alleen gelezen en met een lexer op haakjes gecontroleerd, **niet gedraaid**. Alleen de SQL (zoeken, filteren, selectie, archiefstatus) is
  gecontroleerd op SQLite (via Python) met het schema van migratie 001–005. Behandel de eerste testrun als de echte controle.
- De ZIP bevatte de map `config/` niet. De code raakt `config/` niet aan; de test leunt wel op `config/routes.php`, `config/page_types.php` e.d.
  zoals die lokaal staan.

## Gewijzigde en nieuwe bestanden (zelfde mappenstructuur als het project)
Nieuw:
- `app/Admin/MediaAdmin.php`
- `app/Views/admin/media.php`, `app/Views/admin/media-detail.php`
- `tests/media-admin.php`

Gewijzigd:
- `app/Models/Portfolio.php` – twee keer `AND p.archived_at IS NULL` (uitgelichte-fotoquery in `selection()` en `dbPhotos()`)
- `app/Admin/AdminController.php` – route `/beheer/media/…` (`media()`, `mediaAction()`, `mediaNotFound()`)
- `app/Views/admin/layout.php`, `app/Views/admin/dashboard.php` – link naar Media
- `public/assets/css/admin.css` – stijlen voor raster, filters, paginering en detail (alleen aan het eind toegevoegd)
- `scripts/dev.sh` – `media-admin` aan de testlus toegevoegd
- `docs/MEDIA.md`, `docs/CMS.md`

Geen migratie, geen wijziging aan `PhotoImporter`, `MediaStorage`, bestaande tests, de publieke CSS/JS of `tests/baseline.php`.

## Wat er is gebouwd
- `/beheer/media/`: raster met thumbnails (kleinste bestaande variant ≥ 480 px, dus 640 px), bestandsnaam (of bestandssleutel als de naam ontbreekt),
  afmetingen, grootte van het origineel (als bekend), categorieën, status en expliciete uitlichting. Zoeken op bestandsnaam, filter op categorie en
  status (standaard: actief), 24 per pagina, veilige invoer (ongeldige waarden vallen terug op de standaard, te hoge pagina = laatste pagina).
- `/beheer/media/{id}/`: afbeelding, metadata (ontbrekend = "Niet vastgelegd"), bestanden op schijf, categorieën en homepage-gebruik.
  Onderscheid: expliciet uitgelicht / automatische terugvalselectie / uitgelicht maar buiten de selectie / niet op de homepage / gearchiveerd.
  De homepage-status komt uit `Portfolio::selection()` zelf. Alleen aantoonbaar gebruik wordt getoond.
- Archiveren en terugzetten via `POST /beheer/media/{id}/actie/` (CSRF, ingelogd, 303-redirect, flashmelding, logboek `photo_archive` / `photo_restore`
  met alleen het id). Alleen `archived_at` verandert.
- Publieke site: gearchiveerde foto's verdwijnen uit het portfolio, de homepage-uitlichting en de terugvalselectie.

## Afwijking van wat eerder in het verificatierapport stond
`updated_at` wordt bij archiveren **niet** bijgewerkt (het rapport stelde dat voor). De opdracht eist "alleen `archived_at` verandert" en
"herstellen brengt de oorspronkelijke gegevens terug"; met een bijgewerkte `updated_at` zou dat niet exact kloppen.

## Aandachtspunten
- De publieke site hangt nu van migratie 005 af (kolom `archived_at`). `Portfolio` vangt databasefouten stil af; zonder die kolom zie je placeholders.
  Lokaal draait `bash scripts/dev.sh start` de migratie mee. Op STRATO: eerst migreren, dan de code.
- Als er geen expliciet uitgelichte foto's zijn (waarschijnlijk de huidige situatie), bestaat de homepage-selectie uit de eerste foto per categorie.
  Archiveren van zo'n foto laat de homepage de volgende actieve foto kiezen. Dat staat zo op de detailpagina.
- Gearchiveerde foto's blijven via hun bestandsadres in `/media/photos/` bereikbaar (er wordt niets verwijderd).
- Het aantal queries per overzichtspagina is vast (telling, lijst, categorieën, één query voor de categorieën van alle getoonde foto's); dit is niet gemeten.
- MySQL is niet getest. Gebruikte constructies: positionele parameters, `LIMIT ? OFFSET ?` met integerbinding, `LIKE … ESCAPE '!'`, `EXISTS`, geen `GROUP BY`.
- De nieuwe test beweert niet iets over de vier bekende fouten (1× `tests/pages.php`, 3× `tests/services.php`); die zijn niet aangeraakt.

## Testen
```bash
cd ~/Desktop/HansVosFotografie
php tests/media-admin.php          # de nieuwe test
bash scripts/dev.sh test           # alle tests (smoke cms content pages services media media-admin)
php tests/baseline.php --check     # bestaande nulmeting van de publieke site (ongewijzigd)
```
Verwacht: `media-admin` en de overige suites geven dezelfde uitslag als voorheen, behalve de vier bekende fouten. Meld mislukte controles met de regel erbij.

## Handmatige stappen
1. ZIP uitpakken in de projectmap (bestanden overschrijven waar ze al bestaan).
2. `bash scripts/dev.sh migrate` (er is geen nieuwe migratie, maar dit controleert 005) en `bash scripts/dev.sh restart`.
3. Inloggen op http://127.0.0.1:8000/beheer/ en Media openen. Controleer: raster, zoeken, een foto archiveren (verdwijnt uit /portfolio/ en eventueel
   de homepage), terugzetten (alles weer als eerst). Vergelijk eventueel de aantallen: `sqlite3 storage/database/hansvos.sqlite "SELECT COUNT(*) FROM photos;"`.
