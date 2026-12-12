# Rich text: fundament en beveiliging (milestone 1)

Deze milestone legt alleen het technische fundament. Er is **nog geen editor** en **nog geen enkel veld is rich text**: de publieke
website en alle bestaande teksten zijn niet veranderd. De editor komt in milestone 2.

## Bestanden

| Bestand | Rol |
|---|---|
| `app/Core/Rich.php` | Sanitizer, validatie voor opslag, weergave en diagnose |
| `config/rich_text.php` | Welke velden rich text MOGEN zijn (nu leeg) |
| `app/Core/Content.php` | Leest per waarde of die expliciet als rich text is opgeslagen (`isRich()`) |
| `app/helpers.php` | `rich($sleutel, $klasse)`: de renderfunctie voor templates |
| `scripts/check-rich-text.php` | Diagnose op de opdrachtregel |
| `app/Admin/AdminController.php`, `app/Views/admin/diagnose.php` | Diagnosepagina `/beheer/diagnose/` |
| `tests/rich-text.php` | Tests |

## Gewone tekst en rich text worden nooit door elkaar gehaald

Er is **geen herkenning van HTML aan de inhoud**. Een waarde wordt pas als HTML behandeld als aan twee expliciete voorwaarden is voldaan:

1. **Het veld mag rich text zijn:** de veldsleutel staat in `config/rich_text.php`.
2. **De opgeslagen waarde is expliciet rich text:** de rij in `page_content` heeft `field_type = 'richtext'`.

Alles anders is gewone tekst en wordt precies zoals voorheen met `e()` geescaped weergegeven, in de opmaak van de bestaande templates
(`<p class="...">tekst</p>`). Dat geldt ook voor: tekst uit `lang/*.php`, bestaande opgeslagen teksten (`field_type = 'longtext'`),
een `richtext`-marker op een veld dat niet in de configuratie staat, en een geregistreerd veld met een gewone-tekstwaarde.
Bestaande content wordt niet omgezet of herschreven en er is geen databasemigratie: `field_type` is al een tekstkolom van migratie 003.

Een veld dat later rich wordt (milestone 2) krijgt dus: sleutel in `config/rich_text.php`, en de editor slaat bij opslaan
`field_type = 'richtext'` op. Tot een beheerder het veld opslaat blijft de oude platte tekst gewoon staan en wordt die gewoon getoond.

Andere opslagplaatsen (bijvoorbeeld `page_item_translations.body` van de diensten, of nieuwe tabellen) hebben nog geen marker. Daar moet
milestone 3 of later een expliciete oplossing voor kiezen (waarschijnlijk een formaatkolom met een migratie). Dit is nu bewust niet gebouwd.

## Weergave: `rich()`

```php
<?= rich('about.style_text', 'section__text') ?>
```

- Gewone tekst: `<p class="section__text">tekst</p>` (identiek aan de huidige templates).
- Rich text: `<div class="section__text rich">...opgeschoonde HTML...</div>`; de HTML wordt bij **elke weergave** opnieuw opgeschoond.
- Leeg na opschonen: er wordt niets getoond.
- Geen DOMDocument: nooit HTML, alleen de geescapete tekst.
- Een template moet zelf van `<p ...><?= e(t('...')) ?></p>` naar `<?= rich('...', '...') ?>` worden gezet. Dat gebeurt per veld in milestone 2.
  In milestone 1 gebruikt geen enkele template `rich()`.

## De sanitizer (`Rich::sanitize()`)

De uitvoer wordt **door onze eigen code opgebouwd** uit een toegestane lijst; de HTML-serializer van de parser wordt niet gebruikt en er worden geen
regexes op HTML gebruikt. DOMDocument leest alleen de invoer.

| Onderdeel | Regel |
|---|---|
| Elementen | `p`, `br`, `strong`, `em`, `h2`, `h3`, `ul`, `ol`, `li`, `a` |
| Genormaliseerd | `b` naar `strong`, `i` naar `em`, `div` en andere blokken naar `p`, `h1` naar `h2`, `h4` tot en met `h6` naar `h3` |
| Verwijderd met inhoud | `script`, `style`, `iframe`, `object`, `embed`, `form`, `input`, `button`, `select`, `textarea`, `svg`, `math`, `template`, `noscript`, `img`, `link`, `meta`, `base`, `video`, `audio`, `canvas` en meer |
| Onbekend maar onschuldig | de tag verdwijnt, de tekst blijft (`span`, `u`, `font`, tabellen, enzovoort) |
| Attributen | geen. Alleen op `a`: `href` en `target="_blank"` (dat krijgt altijd `rel="noopener noreferrer"`). Een eigen `rel` of andere `target` wordt genegeerd |
| Links | alleen `http`, `https`, `mailto`, `tel`, relatieve paden en `#ankers` |
| Structuur | alleen blokken op het hoogste niveau; lijsten bevatten alleen `li`; geneste lijsten en geneste links worden platgeslagen; dubbele opmaak (strong in strong) wordt samengevoegd; lege blokken verdwijnen |
| Tekens | geldige UTF-8, stuurtekens weg, tekst altijd geescaped |

**Links** worden streng beoordeeld: spaties, stuurtekens en backslashes worden geweigerd; entiteiten en procentcodering worden (ook dubbel) gedecodeerd
en onzichtbare Unicode-tekens verwijderd voordat het schema wordt bekeken; het schema van de ruwe en de gedecodeerde vorm moet gelijk en toegestaan zijn
(dus `java&#x09;script:`, `&#106;avascript:`, `%6Aavascript:`, `JaVaScRiPt:` en `data:`/`vbscript:` vallen af); `//host` en `\\host` worden geweigerd;
`http(s)` vereist een host; `mailto` een geldig adres; `tel` alleen cijfers en leestekens. Een onveilige link verliest zijn `href` en behoudt zijn tekst.

**Limieten:** ruwe invoer maximaal 100.000 bytes, opgeschoonde HTML maximaal 20.000 bytes, zichtbare tekst maximaal 4.000 tekens
(`Rich::MAX_TEXT`, gelijk aan `PageAdmin::LONGTEXT_MAX`; een test bewaakt dat). Te diep geneste HTML (de parser kapt stil af bij 256 niveaus) wordt geweigerd.

## Opslaan: `Rich::prepare($raw, $maxText = 4000)`

Geeft `['html' => ..., 'error' => ...]`. Gebruik bij elke opslag van rich text (milestone 2): geen tekst of ongeldige UTF-8, te lang, te diep, geen DOMDocument
en te veel tekens geven een Nederlandse foutmelding en bewaren niets; lege invoer of invoer die alleen uit verboden elementen bestaat geeft een lege tekst zonder fout.
De server is altijd de enige beveiligingslaag; JavaScript in de browser telt niet mee.

## DOMDocument controleren (`ext-dom`)

Zonder `DOMDocument` weigert de applicatie rich text veilig: `Rich::sanitize()` gooit een uitzondering, `Rich::prepare()` geeft een foutmelding,
`rich()` toont alleen geescapete tekst en logt een melding (een keer per verzoek). Er is **nooit** een terugval op ongefilterde HTML. Gewone tekst en de rest van de site werken gewoon.

- **STRATO zonder SSH:** log in op het beheer en open `https://uw-domein/beheer/diagnose/`. De pagina is alleen voor ingelogde beheerders, alleen lezen en toont geen
  gevoelige gegevens (PHP-versie, of dom, libxml en mbstring aanwezig zijn en een kleine opschoontest). Er hoeft dus geen los diagnosebestand op de server te komen.
- **Met opdrachtregel (lokaal of SSH):** `php scripts/check-rich-text.php` (eindigt met een foutcode als er iets ontbreekt).
- **Als dom ontbreekt:** vraag STRATO de PHP-extensie `dom` (pakket php-xml) in te schakelen, of kies een PHP-versie waar die standaard in zit.
  Lokaal (Homebrew PHP) zit hij er standaard in.

## CSP en het scripts-mechanisme (voor milestone 2)

De beheer-CSP is ongewijzigd. Een beheerpagina kan een eigen script vragen door `'scripts' => ['bestand.js']` aan `AdminController::page()` mee te geven;
`AdminController::headers()` zet dan `script-src 'self'; connect-src 'self'` in de CSP, alleen voor die pagina (nu alleen het mediaoverzicht). Voor de editor is
`connect-src` niet nodig: milestone 2 maakt dat onderdeel optioneel, zodat de pagina-editor alleen `script-src 'self'` krijgt. Inline scripts en inline stijlen blijven verboden,
dus de editor moet een extern bestand zijn en zijn stijl in `admin.css` hebben.

## Tests

`php tests/rich-text.php` (ook onderdeel van `bash scripts/dev.sh test`): normale HTML, onveilige HTML (scripts, eventhandlers, javascript-links en vermomde varianten,
data-URL's, inline CSS, iframes, geneste en malformed HTML, 800 willekeurige combinaties met een onafhankelijke controle van de uitvoer, extreme nesting), validatie en limieten,
het onderscheid tussen gewone tekst en rich text, het gedrag zonder DOMDocument (gesimuleerd), de beheerdiagnose en het behoud van het bestaande gedrag.
De vergelijking met de publieke nulmeting blijft `php tests/baseline.php --check`.

## Bewust niet in milestone 1

De editor (JavaScript, knoppen, CSS voor `.rich`), het aanpassen van de pagina-editor, het dienstenbeheer, een formaatkolom voor diensten, het aanwijzen van velden in
`config/rich_text.php`, en het gebruik van `rich()` in templates.
