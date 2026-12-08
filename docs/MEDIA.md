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
- **Actief of gearchiveerd:** `archived_at`, in dezelfde lijn als bij de diensten. **Let op:** de publieke site en het portfolio
  filteren hier nog niet op, omdat er nog niets is dat een foto archiveert. Dat filter hoort bij de mijlpaal die het archiveren bouwt.
  Zonder dat filter blijft een foto met `archived_at` dus zichtbaar.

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
- Filter op `archived_at` in `Portfolio` zodra er een archiveeractie is.

## Controle op bestaande gegevens (lokaal)

Voor en na installatie moeten de aantallen gelijk zijn (verwacht: 108 foto's, 323 WebP-bestanden):

```bash
sqlite3 storage/database/hansvos.sqlite "SELECT COUNT(*) FROM photos;"
ls public/media/photos/*.webp | wc -l
```
