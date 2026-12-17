# Mediabibliotheek: datamodel en veilige opslag (mijlpaal 3a)

De tabel `photos` is en blijft de enige bron voor foto's. Er is geen tweede mediasysteem. Deze mijlpaal legt alleen het
fundament; er is nog geen beheerinterface, upload, portfolio-CMS of wijziging aan het publieke ontwerp.

## Migratie 005 (`database/migrations/005_media_library.sql`)

Alleen nieuwe, lege kolommen en gewone indexen op `photos`. Er wordt niets verwijderd of gewijzigd.

| Kolom | Betekenis |
|---|---|
| `sha256` | SHA-256 van het oorspronkelijke bestand |
| `original_filename` | bestandsnaam van het origineel |
| `original_width`, `original_height` | pixelafmetingen van het origineel zoals in het bestand opgeslagen (vóór EXIF-draaiing; `width`/`height` zijn de afmetingen van de WebP-versies na draaiing) |
| `original_bytes` | bestandsgrootte van het origineel in bytes |
| `archived_at` | gearchiveerd (leeg = actief) |

- **Bestaande foto's:** alle nieuwe kolommen blijven leeg (NULL). Er wordt niets verzonnen of teruggerekend. De originelen
  staan buiten het project, dus de echte waarden zijn niet uit de database af te leiden.
- **`file_key`, `variants` en afbeeldings-URL's** zijn ongewijzigd. De importidentiteit (bestandsnaam plus eerste 12 tekens
  van de MD5) is ongewijzigd.
- **Geen unieke index op `sha256`.** Er is een gewone index (`idx_photos_sha256`). Een unieke index komt pas als de gevolgen voor
  bestaande gegevens zijn gecontroleerd (zie "Later").
- **Actief of gearchiveerd:** `archived_at` (leeg = actief), in dezelfde lijn als bij de diensten. Sinds mijlpaal 3b filteren de publieke
  fotoqueries hierop (`archived_at IS NULL`, zie hieronder) en kan een foto in het beheer worden gearchiveerd en teruggezet.

## Wat de importer nu vastlegt (alleen nieuwe foto's)

SHA-256, oorspronkelijke bestandsnaam, originele afmetingen en bestandsgrootte. Bestaande foto's worden bij opnieuw draaien
overgeslagen en niet aangevuld. Staat dezelfde inhoud al onder een andere naam in de database, dan geeft de import een melding
("let op: dezelfde inhoud") en slaat de foto toch op als aparte foto: de identiteit verandert niet.

## Veilige bestandsopslag (`App\Core\MediaStorage`)

Alle bestanden in `public/media/photos/` gaan via `MediaStorage`:

- **Nooit overschrijven.** Bestaat een naam al (bestand, map of symbolische link), dan wordt er niets geschreven en meldt de import
  "Bestand bestaat al en wordt niet overschreven". Dit geldt ook voor losse bestanden zonder databaserij.
- **Eerst controleren, dan schrijven.** Alle bestandsnamen van een foto worden vooraf gecontroleerd; bij een conflict wordt er niets aangemaakt.
- **Tijdelijke bestanden** (`.tmp-...`) worden eerst geschreven en daarna onder hun naam gezet (`link()`, daarna verwijderen).
  Ze beginnen met een punt en worden niet publiek uitgeleverd.
- **Opruimen bij een fout mag alleen wat in dezelfde foto-import is aangemaakt.** `MediaStorage::discard()` weigert elk ander bestand,
  ook als het een zelfde naam heeft. Na een geslaagde import is alles definitief (`keep()`).
- Bestandsnamen: letters, cijfers, punt, streepje en underscore; geen paden of verborgen bestanden.

## `media_id` en foreign keys: besluit

`page_content.media_id` en `page_items.media_id` (migratie 003) zijn nullable, hebben geen foreign key en worden nergens gebruikt.
**Uitgesteld.** SQLite kan achteraf geen foreign key aan een bestaande tabel toevoegen zonder de tabel te herbouwen
(`page_content` bevat alle paginateksten), en dat is voor kolommen die nog nergens gebruikt worden onnodig risico.
Beslis dit in de mijlpaal die `media_id` voor het eerst gebruikt: dan is de verwijzing naar `photos(id)` met een gerichte
migratie of met controle in de applicatie te regelen, met de dan geldende gegevens.

## Later

- Controleren of er dubbele `sha256`-waarden bestaan, nadat bestaande foto's zijn aangevuld, en dan pas een unieke index overwegen.
- Bestaande foto's aanvullen met `sha256` en afmetingen kan alleen vanuit de originelen op de computer van Hans; dat is een aparte, bewuste stap.

## Controle op bestaande gegevens (lokaal)

Voor en na installatie moeten de aantallen gelijk zijn (verwacht: 108 foto's, 323 WebP-bestanden):

```bash
sqlite3 storage/database/hansvos.sqlite "SELECT COUNT(*) FROM photos;"
ls public/media/photos/*.webp | wc -l
```

## Mediabeheer (mijlpaal 3b)

Beheer onder `/beheer/media/`, alleen voor ingelogde beheerders. Geen upload, geen metadata-bewerking, geen verwijdering en geen migratie:
alleen bestaande foto's bekijken en `archived_at` zetten of leegmaken.

| Route | Doet |
|---|---|
| `GET /beheer/media/` | overzicht: raster met thumbnails, zoeken op bestandsnaam (`zoek`), categorie (`categorie`), status (`status`: actief, gearchiveerd, alle), paginering (`pagina`, 24 per pagina) |
| `GET /beheer/media/{id}/` | detail: afbeelding, metadata, bestanden op schijf, categorieën, homepage-gebruik, archiveerknop |
| `POST /beheer/media/{id}/actie/` | `action=archive` of `restore`, met CSRF-token; daarna 303 naar het detail |

- Code: `App\Admin\MediaAdmin`, routes in `AdminController::media()`, views `admin/media.php` en `admin/media-detail.php`.
- **Archiveren wijzigt alleen `archived_at`.** Ook `updated_at` blijft gelijk, zodat terugzetten de oorspronkelijke gegevens exact terugbrengt. Categorieën,
  `is_featured`, `featured_sort` en alle bestanden blijven ongewijzigd. Dubbel archiveren of terugzetten doet niets ("Er is niets gewijzigd").
- Logboek: `photo_archive` en `photo_restore`, met uitsluitend het foto-id.
- **Publieke site:** `Portfolio::dbPhotos()` (portfolio, terugvalselectie) en de uitgelichte-fotoquery in `Portfolio::selection()` filteren op
  `p.archived_at IS NULL`. Er zijn geen andere publieke fotoqueries. Dit maakt de publieke site afhankelijk van migratie 005: zonder die kolom
  tonen `Portfolio` (dat fouten stil afvangt) placeholders. Draai `bash scripts/dev.sh migrate` vóór het live zetten.
- **Homepage-gebruik** in het detail komt uit `Portfolio::selection()` zelf (niet nagebouwd). Onderscheid: expliciet uitgelicht, automatische terugval
  (eerste actieve foto per categorie, als er minder dan vier uitgelichte zijn), uitgelicht maar buiten de selectie, niet op de homepage, gearchiveerd.
  Voor een gearchiveerde foto wordt niet beweerd of ze eerder in de terugval stond: dat wordt nergens bewaard.
- Getoond wordt alleen aantoonbaar gebruik. `photo_project`, `projects.cover_photo_id`, `page_translations.og_photo_id` en de `media_id`-kolommen worden
  door de applicatie niet gebruikt en komen daarom niet in het overzicht. Een latere mijlpaal die ze gaat gebruiken moet zelf op `archived_at` filteren.
- Thumbnails zijn de kleinste bestaande variant van minstens 480 px (dus 640 px); er worden geen bestanden gemaakt. Een foto zonder geldige varianten
  krijgt een lege plek. Ontbrekende metadata (NULL bij foto's van voor migratie 005) staat als "Niet vastgelegd".
- SQL: vaste tekst met gebonden parameters (ook `LIMIT`/`OFFSET` als integer), `LIKE ... ESCAPE '!'`, geen `GROUP BY`; getest op SQLite, niet op MySQL.
- Een gearchiveerde foto blijft via haar bestandsadres bereikbaar: archiveren verwijdert of verplaatst niets.
- Test: `php tests/media-admin.php`.


## Gebruiksgemak: live zoeken, 48 per pagina, categorie websitebeelden

- **Live zoeken** (`public/assets/js/admin-media.js`): het zoekveld zoekt 300 ms na de laatste toets. Alleen het resultatengebied (`[data-media-results]`)
  wordt vervangen; categorie en status blijven gelijk en er is nooit een paginanummer (dus pagina 1). Een gelijke zoekopdracht geeft geen verzoek en een
  lopend verzoek wordt afgebroken. Zonder JavaScript werkt het GET-formulier met de knop Filteren. De zoeklogica in `MediaAdmin` is ongewijzigd.
  De Content-Security-Policy krijgt alleen op dit overzicht `script-src 'self'; connect-src 'self'` erbij (`AdminController::headers()`).
- **Foto's per pagina:** het overzicht toont standaard 48 (`MediaAdmin::OVERVIEW_PER_PAGE`); instelbaar met `'media' => ['per_page' => 60]` in
  `config/config.local.php` (12 tot en met 100, anders 48). `listing()` zelf blijft 24 en wordt zo door de paginakiezer voor pagina-afbeeldingen gebruikt.
  Het aantal queries is constant (4: aantal, categorieen, foto's, categorieen per foto), de thumbnails zijn de kleinste bestaande variant (640 px) met
  `loading="lazy"` en `decoding="async"`; er worden geen originelen of grote varianten geladen.
- **Categorie websitebeelden:** een verborgen categorie (`is_visible = 0`) die `PhotoImporter` aanmaakt als de importmap een map `websitebeelden` met bestanden
  heeft (`PhotoImporter::HIDDEN_CATEGORIES`). Een bestaande categorie met slug `websitebeelden` of `website-images` wordt hergebruikt, nooit dubbel. De publieke site
  toont alleen zichtbare categorieen, dus er komt geen tab, menu-item of oude URL bij. Controle vooraf, alleen lezen: `php scripts/check-website-images.php`.
- Tests: `php tests/media-ux.php`; optioneel het scriptgedrag met `tests/js/admin-media.test.js`.

## Uploaden in het beheer

Media, knop "Foto's uploaden". De browser maakt de webformaten (640, 1280, 2000 px) zonder metadata; het origineel
wordt niet verstuurd. Browsers zonder WebP-export (Safari) sturen JPEG/PNG, de server maakt daar WebP van.
`App\Core\PhotoUploader` controleert en bewaart via `MediaStorage` (nooit overschrijven). Grenzen: origineel 80 MB,
webformaat 8 MB (of lager: `upload_max_filesize`). Dezelfde foto (SHA-256) wordt niet dubbel toegevoegd.

## Portfolio-items archiveren

Beheer, "Portfolio". Zet alleen `photos.portfolio_archived_at` (migratie 007). Los van `archived_at` (hele website).
Geldt voor de portfoliopagina; homepagekeuze en afbeeldingen van pagina's en diensten veranderen niet.
