# Paginainhoud in de database (mijlpaal 2a)

De bewerkbare teksten van de publieke site staan in de database. De beheerpagina's om ze te wijzigen komen in
mijlpaal 2b. Deze mijlpaal legt het fundament en laat de publieke site exact hetzelfde uitzien.

## Hoe het werkt

1. `config/page_types.php` beschrijft per pagina welke secties en velden er zijn (zeven pagina's, geen 404-pagina).
2. `scripts/seed-content.php` zet de bestaande teksten uit `lang/nl.php` en `lang/en.php`, de paginatitels en
   beschrijvingen, de adressen uit `config/routes.php` en de zes diensten in de database als beginwaarden.
3. `App\Core\Content` leest die waarden. `Lang::get()` kijkt eerst in de database en valt anders terug op `lang/*.php`.
   De templates zijn daarom niet veranderd.

**Terugval:** is de database leeg, ontbreken de tabellen, of is een waarde leeg, dan gebruikt de site de tekst uit
`lang/*.php`. De site toont dus nooit een lege pagina. Een veld leegmaken in het CMS betekent daarom: terug naar de
standaardtekst.

**Eén bron:** zodra de inhoud is overgenomen, wint de database. De taalbestanden blijven bestaan als beginwaarde en
als vangnet, en voor interface-teksten (menu, formulierfouten, knoppen van het formulier), die geen paginainhoud zijn.

## Tabellen (migratie 003)

| Tabel | Inhoud |
|---|---|
| `pages` (uitgebreid) | `page_type`, `is_system` (Home en Contact), `sort_order` |
| `page_translations` (uitgebreid) | `title` (paginatitel en menulabel), `seo_title`, `seo_description`, `slug`, `is_published` |
| `page_content` | bewerkbare velden per pagina en taal: `field_key`, `field_type`, `field_value`, `origin` (`seed` of `edited`), `media_id` |
| `page_items` en `page_item_translations` | de diensten (titel, anker en tekst per taal, volgorde, publicatie, homepage, archief); sinds 2c beheerd onder `/beheer/diensten/`, zie `docs/CMS.md` |
| `page_item_slug_aliases` | oude ankers van een dienst (migratie 004) |

`media_id` is nog leeg en heeft bewust geen verwijzing: de mediabibliotheek volgt later. Er is geen afbeeldingsfunctionaliteit gebouwd.

**Wat in 2a nog niet gebruikt wordt:** `slug` en `is_published` worden wel gevuld maar nog niet gelezen. De adressen
komen nog uit `config/routes.php`, en offline zetten werkt pas in 2b.

## Het seed-script

```bash
php scripts/seed-content.php --dry-run   # alleen tonen wat er zou gebeuren
php scripts/seed-content.php             # uitvoeren
```

- Voegt alleen toe wat ontbreekt. Een bestaande rij wordt nooit gewijzigd, ook niet als de waarde afwijkt van `lang/*.php`.
- Opnieuw draaien is veilig en doet dan niets ("nieuw" staat op 0).
- Neemt de Nederlandse én Engelse inhoud over en meldt wat er in een taalbestand ontbreekt.
- Draait in een transactie: gaat er iets mis, dan wordt er niets half geschreven.

## Een veld toevoegen (later)

Een regel toevoegen in `config/page_types.php` met een bestaande vertaalsleutel, daarna het seed-script draaien.
Een nieuwe databasemigratie is daarvoor niet nodig.

## Testen

```bash
bash scripts/dev.sh test            # smoke, CMS en content
php tests/baseline.php --check      # vergelijking met de nulmeting van de oorspronkelijke site
```

De nulmeting (`tests/baseline/`) wordt niet in git gezet. Zie de installatiestappen in het opleveringsbericht.
