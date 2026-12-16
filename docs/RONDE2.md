# Ronde 2: laatste functionele uitbreidingen voor de eerste livegang

Wat er is toegevoegd, hoe het werkt, wat er in de database verandert en wat u nog in de browser moet controleren.

## Installeren

1. Pak de ZIP uit over het project (alleen gewijzigde en nieuwe bestanden; er wordt niets overschreven dat niet in de ZIP staat).
2. Draai `php scripts/seed-content.php` (of `bash scripts/dev.sh seed`). Dit voert migratie 006 uit en neemt, als er bestaande lijsten
   zijn in `config/placeholder_content.php`, boeken/publicaties/prijzen/exposities eenmalig over. Het script verandert geen bestaande inhoud.
3. Kies in het CMS de vier homepagefoto's (Homepage-foto's). Zolang er niets gekozen is, toont de homepage onder "Een selectie" geen foto's.

## Onderdelen

| Onderdeel | Waar in het CMS | Opslag |
|---|---|---|
| 1. Vier homepagefoto's | Homepage-foto's (`/beheer/homepage/`) | tabel `settings`: `home.photo.1` t/m `home.photo.4` = `photos.id` |
| 2. Lightbox | publieke portfoliopagina (geen CMS) | geen; `public/assets/js/lightbox.js`, alleen op `/portfolio/` |
| 3. Mediacategorieën | Categorieën (`/beheer/categorieen/`) en per foto bij Media | bestaande tabellen `categories`, `category_translations`, `photo_category` |
| 4. Contactgegevens | Pagina's, Contact, blok Contactgegevens | tabel `settings`: `contact.email`, `contact.phone`, `contact.address` |
| 4. Langere contactteksten | Pagina's, Contact (rich-texteditor) | `page_content` met `field_type = richtext`, opgeschoond door `Rich::prepare` |
| 5. Socialmedia | Pagina's, Contact (ongewijzigd, LinkedIn verwijderd) | tabel `settings`: `social.youtube`, `social.instagram` |
| 6. Boeken, publicaties, prijzen, exposities | Boeken & exposities (`/beheer/lijsten/`) | `page_items` (pagina `about`, groepen `books`, `publications`, `awards`, `exhibitions`) + `page_item_translations`; nieuw: kolom `page_items.item_year` |
| 7. Dienstenfoto's | ongewijzigd | `page_items.media_id` (niet aangeraakt) |

### 1. Homepagefoto's
- Per positie (1 t/m 4) kiezen, vervangen of wissen; de positie is de volgorde op de homepage. Foto's komen uit de bestaande mediabibliotheek.
- Server-side gecontroleerd: foto bestaat, is niet gearchiveerd, heeft bruikbare formaten, staat nog niet op een andere positie (anders melding "staat al op positie N").
- De selectie is onafhankelijk van categorieën en van `is_featured`/`featured_sort` (die kolommen blijven bestaan maar worden niet meer gebruikt).
- Gearchiveerde, verdwenen of formaatloze foto's worden op de homepage overgeslagen: geen kapotte afbeelding, geen automatische aanvulling. Na terugzetten staat de foto weer op zijn positie. Het mediadetail meldt dit.
- Geen automatische terugval meer: op een lege installatie toont de homepage geen foto's (en dus ook geen placeholders).

### 2. Lightbox
Elke portfoliofoto met afbeelding is een link naar het grootste geoptimaliseerde formaat (2000 px). Zonder JavaScript opent die link gewoon. Met JavaScript: grote weergave met sluitknop, Escape, klik buiten de afbeelding, vorige/volgende (knoppen, pijltoetsen, vegen), teller en beschrijving; alleen de foto's van het zichtbare tabblad. Alleen de varianten uit `srcset` worden geladen, nooit originelen.

### 3. Mediacategorieën
Toevoegen (NL en EN naam verplicht), namen aanpassen, verwijderen alleen als er geen enkele foto aan gekoppeld is. De slug (`#naam`) wordt bij het toevoegen afgeleid en verandert niet bij hernoemen, zodat bestaande links en oude URL's blijven werken. De verborgen categorie `websitebeelden` (`is_visible = 0`) is vergrendeld: blijft verborgen, kan niet worden gewijzigd of verwijderd. Foto's koppelt u aan categorieën op de detailpagina van een foto (vinkjes); koppelingen met verborgen categorieën blijven bij het opslaan onaangeroerd. De foto-import is niet aangeraakt.

### 4. Contactgegevens
E-mail, telefoon en adres (een regel per regel) gelden voor alle talen; de labels blijven vertaald. Staat er niets in het CMS, dan geldt de bestaande configuratie (`contact.*` in `config`), zodat niets verdwijnt. Platte tekst; de website escapet alles. De twee langere teksten (`contact_page.intro`, `contact_page.area_text`) zijn rich-textvelden (vet, cursief, links): server-side opgeschoond met de bestaande `Rich`-sanitizer (scripts, eventhandlers, stijlen, iframes, afbeeldingen en onveilige links als `javascript:`, `data:` of `//host` worden verwijderd). Die sanitizer laat naast p, br, strong, em en a ook de bestaande koppen en lijsten toe; de editor biedt alleen vet, cursief en links aan. Een tekst die in de editor niet wordt gewijzigd blijft gewone tekst.

### 5. Socialmedia
LinkedIn is overal verwijderd (veld, pagina, footer, pictogram). Een eventuele oude rij `social.linkedin` in `settings` wordt genegeerd en niet verwijderd.

### 6. Boeken, publicaties, prijzen en exposities
Een herbruikbare structuur voor de vier soorten: jaar (optioneel), titel (NL verplicht, EN optioneel) en plaats/uitgever/toelichting (optioneel, per taal). Een leeg Engels veld toont de Nederlandse tekst. Toevoegen, bewerken, omhoog/omlaag en verwijderen (met bevestiging). In de aangeleverde bronbestanden bevat `config/placeholder_content.php` voor `publications` géén items; er is dus niets om te migreren. Staan er op uw eigen computer wel items in dat bestand, dan neemt `seed-content.php` ze letterlijk en eenmalig over.

## Databasewijzigingen

Eén migratie: `database/migrations/006_records.sql`: `ALTER TABLE page_items ADD COLUMN item_year VARCHAR(20) NULL;`

Waarom: de bestaande structuur voor herhaalde onderdelen (`page_items`) had geen plek voor het jaar van een boek, prijs of expositie. De kolom is leeg en optioneel; bestaande rijen (de diensten) en alle andere gegevens blijven ongewijzigd. Geen andere tabellen, geen resets, niets verwijderd. De overige onderdelen hebben geen databasewijziging nodig.

## Tests

- `php tests/ronde2.php` (nieuw, 139 controles) en `node tests/js/lightbox.test.js` (30 controles, `cd tests/js && npm install jsdom --no-save`).
- Bestaande suites zijn bijgewerkt waar ze het bewust vervangen gedrag vastlegden (zie het overzicht in de oplevering). De eerder geparkeerde testproblemen zijn niet aangeraakt.
- `php tests/baseline.php --check`: alleen de homepage (geen placeholder-tegels meer zonder gekozen foto's) en de portfoliopagina (lightbox-script en links) wijken bewust af van de nulmeting.

## Handmatig in de browser controleren

1. Lightbox op een echte telefoon en op desktop: openen, sluiten (knop, Escape, buiten tikken), vorige/volgende (knoppen, pijltoetsen, vegen), scrollen op de achtergrond geblokkeerd, geen horizontale scroll, knoppen goed bereikbaar (iPhone-notch/onderbalk).
2. Lightbox bij wisselen van tabblad en met filters; focus keert terug naar de aangeklikte foto.
3. Homepage-foto's kiezen met de echte mediabibliotheek (miniaturen, zoeken, paginering), vervangen, wissen, dubbele keuze, en het resultaat op de homepage (NL en EN, mobiel en desktop; bento-indeling met 1 t/m 4 foto's).
4. Een gekoppelde foto archiveren en terugzetten: homepage toont geen kapotte afbeelding.
5. Categorieën: toevoegen, hernoemen, verwijderen, foto's koppelen; het tabblad op de portfoliopagina en het menu; `websitebeelden` blijft onzichtbaar.
6. Contact: gegevens opslaan en in NL en EN bekijken; de rich-texteditor (vet, cursief, link) in de echte browser; geplakte tekst uit Word of een website.
7. Over Hans met en zonder items; opmaak van de lijsten met een leeg jaar en met een lange toelichting.
8. Dienstenpagina en uitgelichte diensten op de homepage met foto's.
9. Het nieuwe menu (Categorieën, Homepage-foto's, Boeken & exposities) op een smal scherm.
