# Milestone 1: rich-textfundament en beveiliging

Basis: de broncode van commit `bf2a4e9`. Geen commit, geen push, geen migratie, geen datamigratie.

## Belangrijk vooraf
- Ik heb de tests zelf uitgevoerd met **PHP 8.3.6** (libxml 2.9.14), niet met 8.4. Draai ze lokaal ook: `bash scripts/dev.sh test` en `php tests/baseline.php --check`.
- Er is **geen editor, geen CSS en geen JavaScript** toegevoegd, en **geen enkel veld is rich text** (`config/rich_text.php` is leeg). Geen enkele template gebruikt de nieuwe functie. De publieke site is daarom niet veranderd.

## 1. Gewijzigde en nieuwe bestanden, en waarom
| Bestand | Status | Reden |
|---|---|---|
| `app/Core/Rich.php` | nieuw | Sanitizer, validatie voor opslag, weergave, beschikbaarheidscontrole en diagnose |
| `config/rich_text.php` | nieuw | Expliciete lijst van velden die rich text mogen zijn (nu leeg) |
| `app/Core/Content.php` | klein gewijzigd | Leest `field_type` mee in de bestaande query en biedt `Content::isRich()`; verder ongewijzigd |
| `app/helpers.php` | klein gewijzigd | Functie `rich($sleutel, $klasse)` toegevoegd |
| `app/Admin/AdminController.php`, `app/Views/admin/diagnose.php` | gewijzigd, nieuw | Route `/beheer/diagnose/` (alleen ingelogd, alleen lezen): de diagnose voor hosting zonder SSH. Geen bestaande route of header gewijzigd |
| `scripts/check-rich-text.php` | nieuw | Dezelfde diagnose op de opdrachtregel; staat buiten de publieke map |
| `tests/rich-text.php` | nieuw | 83 controles |
| `scripts/dev.sh` | klein gewijzigd | Nieuwe test vooraan in de testlus (zo blijft de bestaande controle op `media media-admin;` kloppen) |
| `docs/RICH_TEXT.md` | nieuw | Architectuur, beveiliging, diagnose en CSP-voorbereiding |
| `docs/CMS.md`, `README.md` | klein gewijzigd | Verwijzing naar de diagnose; `dom` bij de vereisten (zonder `dom` blijft de site gewoon werken) |

## 2. Architectuur
`Rich::sanitize()` leest HTML met `DOMDocument`, maar bouwt de uitvoer **zelf** op uit een toegestane lijst (elementen `p br strong em h2 h3 ul ol li a`). De serializer van de parser en regexes op HTML worden niet gebruikt.
`Rich::prepare()` valideert voor opslag (UTF-8, 100.000 bytes ruw, 20.000 bytes HTML, 4.000 zichtbare tekens gelijk aan `PageAdmin::LONGTEXT_MAX`, te diepe nesting).
`rich()` toont een veld en schoont rich text bij elke weergave opnieuw op. Details: `docs/RICH_TEXT.md`.

## 3. Hoe gewone tekst van rich text wordt onderscheiden
Zonder heuristiek. Rich text vereist **twee expliciete voorwaarden**: (a) de veldsleutel staat in `config/rich_text.php`, en (b) de opgeslagen waarde heeft `page_content.field_type = 'richtext'` (de kolom bestaat al sinds migratie 003, dus geen migratie). Alles anders, inclusief alle huidige teksten, is gewone tekst en wordt met `e()` geescaped in precies de opmaak van de templates (`<p class="...">`). Een test bewijst dat `rich()` voor gewone tekst byte-voor-byte de huidige paginauitvoer geeft.

## 4. Beveiligingsmaatregelen
Toegestane lijst voor elementen en attributen; geen attributen behalve `href` en `target="_blank"` (met automatische `rel="noopener noreferrer"`) op `a`; `script`, `style`, `iframe`, `object`, `embed`, `form`, `svg`, `math`, `template` enzovoort worden met inhoud verwijderd; strenge linkcontrole (alleen http, https, mailto, tel, relatief en `#anker`, ook entiteit-, procent- en dubbel gecodeerde en onzichtbare-tekenvarianten geweigerd, `//host` en backslashes geweigerd); platgeslagen lijsten en links; sanitize bij opslaan (`prepare`) en bij weergave; geen DOM, dan weigeren en nooit doorlaten; te diepe nesting weigeren in plaats van stil afkappen. Client-side code is geen beveiligingslaag.

Tijdens het testen vond ik twee zwakke plekken in mijn eerste versie en heb die opgelost: een niet gesloten `<embed>` slokte de rest van de tekst op (veilig, maar met verlies), en zeer diep geneste HTML werd stil leeggemaakt (nu een duidelijke fout).

## 5. `ext-dom` controleren
- **STRATO zonder SSH:** log in op het beheer en open `/beheer/diagnose/`. Alleen ingelogd, alleen lezen, geen gevoelige gegevens.
- **Opdrachtregel:** `php scripts/check-rich-text.php` (foutcode bij een probleem).
- **Ontbreekt dom:** rich text wordt veilig geweigerd met een duidelijke melding en een logregel; gewone tekst werkt gewoon.

## 6. Testresultaten (PHP 8.3.6, SQLite)
| Test | Resultaat |
|---|---|
| `tests/rich-text.php` (nieuw) | 83 van 83 |
| `tests/media-ux.php`, `media-admin.php`, `media.php` | 68/68, 109/109, 58/58 |
| `tests/smoke.php`, `cms.php`, `content.php` | 139/139, 85/85, 66/66 |
| `tests/page-images.php` | 74/74 (nulmeting aanwezig) |
| `tests/pages.php` | 116 van 117; `tests/services.php`: 142 van 145 |
| `php tests/baseline.php --check` | alles identiek aan de nulmeting (66 vergelijkingen) |

De mislukte controles in `pages` (1) en `services` (3) zijn de vier eerder **geparkeerde** problemen, ongewijzigd en niet aangeraakt. De nulmeting maakte ik op de ongewijzigde code uit je ZIP; jouw eigen `tests/baseline/` zit niet in deze ZIP. Er is **geen bestaande test aangepast**.

De rich-texttests zijn ook met drie opzettelijke fouten in de code (alle links toestaan, script niet meer verwijderen, de configuratielijst negeren) gedraaid: die geven respectievelijk 7, 6 en 1 mislukte controles, dus de tests merken zulke fouten op.

## 7. Aandachtspunten voor STRATO
- `ext-dom` is nog niet geverifieerd: controleer `/beheer/diagnose/` vóór milestone 2.
- De tests zijn met libxml 2.9.14 gedraaid. STRATO kan een andere libxml-versie hebben; de veiligheidscontrole (`audit()` in de test, onafhankelijk van de sanitizer) bekijkt alleen de uitvoer, en daarom is draaien op STRATO-achtige omstandigheden zinvol. MySQL is hier niet van toepassing (geen databasewijziging).

## 8. Bewust buiten scope
Editor en `.rich`-CSS, pagina-editor, dienstenbeheer (een expliciete marker voor `page_item_translations.body` is een besluit voor milestone 3, mogelijk met een formaatkolom), `connect-src` optioneel maken in `AdminController::headers()` (milestone 2; nu ongewijzigd), dienstafbeeldingen, contact en sociale media, boeken en exposities, fotoprints en workshops, navigatie en instellingen, publieke vormgeving, de vier geparkeerde testproblemen.

## 9. Installatie
Pak de ZIP uit over je projectmap. Geen migratie nodig. Daarna: `bash scripts/dev.sh test`, `php tests/baseline.php --check` en `php scripts/check-rich-text.php`. Het mediaoverzicht en de rest werken ongewijzigd.
