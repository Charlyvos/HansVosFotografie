# Mediabibliotheek: gebruiksgemak (live zoeken, 48 per pagina, categorie websitebeelden)

## Belangrijk vooraf

- Mijn eerste omgeving had geen PHP. Daarna kon ik PHP 8.3 installeren en heb ik de tests wel uitgevoerd (zie "Testresultaten").
  Dat was PHP **8.3**, niet 8.4, en zonder `exif`. **Draai de tests ook lokaal** (PHP 8.4, jouw database): `bash scripts/dev.sh test`.
- Het live zoeken is getest met Node + jsdom, niet in een echte browser. Probeer het eenmalig in je browser (stap 4 hieronder).
- Geen databasewijziging, geen migratie, geen reset. Geen commit of push.

## Bevindingen: categorie websitebeelden

| Vraag | Bevinding |
|---|---|
| Definitie in `photo-catalog/data/categories.json` | Categoriesleutel `websitebeelden` ("Websitebeelden") in `photo-catalog/index.php`. 22 foto's hebben alleen deze categorie (211 regels in totaal; 67 architectuur, 31 mensen, 13 luchtfotografie, 78 zonder categorie, 0 vrijwerk). |
| Verwerking door de import | `scripts/build-catalog-import.php` kende 4 categorieen; de 22 vielen stil onder "overgeslagen catalogusregels". `PhotoImporter` kende alleen de 4 mappen uit `placeholder_content.php`. |
| In de CMS-database? | Nee. Jouw controle: 4 zichtbare categorieen, geen `websitebeelden`. |
| Foto's / koppeling | Geen van de 22 staat in `catalog-staging` (daar staan de 108 geimporteerde foto's); jouw steekproef: 0 treffers. Er is dus geen koppeling die ontbreekt: de foto's zijn nooit geimporteerd. |
| Waarom niet in het filter | `MediaAdmin` leest de tabel `categories`; daar bestond de categorie niet. Het filter is correct. |

De 22 bestanden (pad in `photos-clean`): `2024/11/20241117_153147.jpg`, `2024/08/aan-de-muur-1-1536x864-1.jpg`, `.../aan-de-muur-2-1536x864-1.jpg`,
`.../aan-de-muur-3-1536x864-1.jpg`, `2025/08/berkenbos-De-Grootte-Peel.jpg`, `2025/08/Boom-aan-de-Libische-zee-.jpg`, `2025/08/boom-in-het-land-.jpg`,
`2025/08/Dode-boom-.jpg`, `2024/10/huiskamer-1-.jpg`, `2024/10/huiskamer-2-.jpg`, `2025/08/infra-maasheggen-07-2025-54-2-bewerkt.jpg`,
`2024/10/kantoor-1-.jpg`, `2024/10/kantoor-2-.jpg`, `2025/08/Kefalonia-.jpg`, `2025/08/klein-meer-bij-de-Vilt-Beugen-.jpg`, `2025/08/Kruisbeeld-langs-de-weg-.jpg`,
`2024/09/landscapes.jpg`, `2024/10/Maasvlakte-Rotterdam-.jpg`, `2024/08/Met-Zenit-E-camera-1978.jpg`, `2025/08/olijfboom.jpg`, `2025/08/treurwilg-.jpg`,
`2025/08/wolken-en-bergen-Keffalonia-Griekenland-.jpg`.

**Controle van alle 22 (wat ik wel en niet kon vaststellen):**
- Tegen de staging: alle 22 bestandsnamen ontbreken in `content-import/catalog-staging`; er zijn geen dubbele bestandsnamen binnen de 22, geen botsing met een andere catalogusregel en geen overlap in de bestandssleutel (slug) met de gestagede foto's. (Gecontroleerd in deze ZIP.)
- Tegen jouw database en `photos-clean`: de bestanden en de database zaten niet in mijn ZIP, dus dit kon ik niet zelf zien. Daarom is er een alleen-lezen controlescript. Draai het vóór de import:

  ```bash
  cd ~/Desktop/HansVosFotografie
  php scripts/check-website-images.php
  ```

  Per bestand meldt het: `NIEUW`, `BESTAAT AL` (zelfde bestandssleutel), `ZELFDE INHOUD, ANDERE NAAM` (zelfde SHA-256 onder een andere naam; de importer zou dit als aparte foto opslaan, met een melding), `ONTBREEKT in fotomap`
  (bijvoorbeeld omdat `clean-photos.py` bestanden kleiner dan 1000x600 overslaat, wat mogelijk is bij `aan-de-muur-*` of `landscapes`), en of de categorie al bestaat. Het script schrijft niets.
- **Dubbele imports:** de identiteit (`file_key` = naam + MD5) is ongewijzigd, dus een foto die al bestaat wordt overgeslagen. De categorie wordt op slug (`websitebeelden` of `website-images`) opgezocht en nooit dubbel aangemaakt. Dat is getest (opnieuw importeren, nieuwe importerinstantie, bestaande categorie).

## Wat is gewijzigd

**1. Live zoeken**
- `public/assets/js/admin-media.js` (nieuw): 300 ms debounce, gelijke zoekopdracht geeft geen verzoek, lopende verzoeken worden afgebroken, alleen het resultatengebied wordt vervangen (geen `innerHTML`), categorie en status blijven, nooit een paginanummer.
- Zonder JavaScript werkt het GET-formulier met de knop Filteren zoals voorheen. De zoeklogica en parameterbinding in `MediaAdmin` zijn ongewijzigd.
- `app/Admin/AdminController.php`: het mediaoverzicht vraagt `scripts`; alleen dan krijgt de CSP `script-src 'self'; connect-src 'self'`. Alle andere beheerpagina's houden de strikte CSP. Inline scripts blijven verboden.
- `app/Views/admin/layout.php` (optionele `scripts`), `app/Views/admin/media.php` (`data-live-search`, `data-media-results`, `role="status"`, `decoding="async"`), `public/assets/css/admin.css` (een regel voor `aria-busy`).

**2. Categorie websitebeelden**
- `app/Core/PhotoImporter.php`: verborgen categorie (`is_visible = 0`), alleen aangemaakt als de importmap een map `websitebeelden` met bestanden heeft; bestaande categorie op slug wordt hergebruikt en niet gewijzigd.
- `scripts/build-catalog-import.php`: mapping `'websitebeelden' => 'websitebeelden'`.
- `scripts/check-website-images.php` (nieuw, alleen lezen).
- Niet aangeraakt: `placeholder_content.php` (anders zou er een publieke tab komen), bestaande categorieen, vertalingen, fotokoppelingen.

**3. 48 per pagina**
- `app/Admin/MediaAdmin.php`: `listing($get, ?int $perPage)`; `OVERVIEW_PER_PAGE = 48`; `overviewPerPage()` leest `media.per_page` (12-100, anders 48); de al geladen categorieen worden hergebruikt (5 queries wordt 4, constant bij elke paginagrootte).
- De paginakiezer voor pagina-afbeeldingen roept `listing()` ongewijzigd aan en blijft 24.
- Thumbnails: kleinste bestaande WebP (640 px), `loading="lazy"`, geen originelen. Geheugen: een pagina is 48 lichte rijen plus HTML van enkele tientallen KB; de test laat geen merkbare geheugengroei zien bij 100 foto's. 60 is mogelijk via `config.local.php`, ik koos 48 als veilige standaard.

**Tests en scripts**
- `tests/media-ux.php` (nieuw, 68 controles), `tests/js/admin-media.test.js` (nieuw, optioneel, 11 controles).
- `scripts/dev.sh`: nieuwe test staat **vooraan** in de testlus, zodat de bestaande controle op `media media-admin;` blijft kloppen.
- `tests/media-admin.php` (twee minimale ingrepen, omdat de opdracht dit gedrag zelf wijzigt):
  1. `'media' => ['per_page' => 24]` in de bestaande config-merge: de ongeveer tien paginerings-controles gaan uit van 24 per pagina bij 30 testfoto's en testen zo ongewijzigd dezelfde logica. De standaard 48 wordt in `tests/media-ux.php` getest.
  2. Eén controle "geen `<script`" is "geen inline script" geworden, omdat het overzicht nu een extern script laadt.
- Docs: `docs/MEDIA.md`, `docs/CMS.md` (CSP-regel).

## Testresultaten (PHP 8.3.6 in mijn omgeving, SQLite, zonder `exif`)

| Test | Resultaat |
|---|---|
| `tests/media-ux.php` (nieuw) | 68 van 68 |
| `tests/media-admin.php` | 109 van 109 |
| `tests/media.php` | 58 van 58 |
| `tests/smoke.php` | 139 van 139 |
| `tests/cms.php` | 85 van 85 |
| `tests/content.php` | 66 van 66 |
| `tests/page-images.php` | 74 van 74 (met nulmeting aanwezig) |
| `tests/pages.php` | 116 van 117 (zie bestaande problemen) |
| `tests/services.php` | 142 van 145 (zie bestaande problemen) |
| `php tests/baseline.php --check` | alles identiek (66 vergelijkingen). De nulmeting maakte ik met `--write` op de **oorspronkelijke** code uit je ZIP en vergeleek ik met de gewijzigde code. Jouw eigen `tests/baseline/` is niet aangeraakt en zit niet in deze ZIP. |
| jsdom-test `admin-media.test.js` | 11 van 11 |

**Bestaande testproblemen (niet door mij veroorzaakt, identiek op de oorspronkelijke code, niet aangepast):**
- `tests/pages.php`: "Dienstenpagina: de paginatekst wordt opgeslagen, dienstgegevens uit het formulier worden genegeerd".
- `tests/services.php`: "Meerdere keren verplaatsen werkt", "Het overzicht toont de nieuwe volgorde met nummers" en "Migratie 004 gebruikt alleen de gedocumenteerde plaatshouders ... verwijdert niets".
- De controle "nulmeting aanwezig" in `pages`, `page-images` en `services` faalt alleen zolang `tests/baseline/` ontbreekt.

Niet getest: MySQL (alleen standaard-SQL gebruikt: gebonden `LIMIT`/`OFFSET`, `COALESCE`, `LIKE ... ESCAPE '!'`, geen `GROUP BY`; de nieuwe importerqueries zijn gewone SELECT/INSERT), PHP 8.4, `exif`, en een echte browser.

## Installatie lokaal

1. Pak de ZIP uit **over** je projectmap (alleen gewijzigde en nieuwe bestanden; er worden geen bestanden verwijderd).
2. `cd ~/Desktop/HansVosFotografie && bash scripts/dev.sh test` (en `php tests/baseline.php --check`).
3. Geen migratie nodig. Optioneel in `config/config.local.php`: `'media' => ['per_page' => 60]`.
4. Handmatig in de browser: `bash scripts/dev.sh start`, open `/beheer/media/`, typ in het zoekveld (na ~300 ms wordt gefilterd, de categorie en status blijven, de adresbalk toont geen `pagina`), controleer dat Enter en de knop Filteren nog werken, en dat 48 foto's staan met paginering eronder. Ontwikkelaarstools, tabblad Console: geen CSP-fouten.

## Websitebeelden importeren (aparte, bewuste stap; pas na jouw controle)

```bash
php scripts/check-website-images.php                  # alleen lezen: wat is nieuw, wat bestaat al
rm -r content-import/catalog-staging                  # alleen symbolische links, de foto's blijven in photos-clean
php scripts/build-catalog-import.php                  # bouwt de importmap opnieuw, nu met websitebeelden
bash scripts/dev.sh import --dry-run --source=content-import/catalog-staging
bash scripts/dev.sh import --source=content-import/catalog-staging
```

Bestaande foto's worden overgeslagen, de 22 nieuwe krijgen een verborgen categorie "Websitebeelden" en verschijnen alleen in de mediabibliotheek en het filter, niet op de publieke site.
Maak vooraf een back-up van `storage/database/hansvos.sqlite` en `public/media/photos`. Controleer na afloop het aantal foto's (verwacht 108 + het aantal nieuwe uit het controlescript).
