# Rich text: fundament, beveiliging en editor (milestone 1 en 2.1)

Milestone 1 legde het technische fundament (sanitizer, validatie, weergave). **Milestone 2.1 voegt de editor toe** (`admin-rich.js`),
maar activeert **geen enkel veld**: `config/rich_text.php` is nog leeg, de pagina-editor ziet er voor Hans hetzelfde uit en de publieke
website en alle bestaande teksten zijn niet veranderd. Wat de editor nodig heeft om een veld echt te gebruiken (opslaan als rich text,
weergave in de templates, publieke `.rich`-opmaak) komt in de volgende milestones. Zie "De editor (milestone 2.1)" hieronder.

## Bestanden

| Bestand | Rol |
|---|---|
| `app/Core/Rich.php` | Sanitizer, validatie voor opslag, weergave, diagnose en (2.1) de profielen per veld |
| `public/assets/js/admin-rich.js`, `public/assets/css/admin.css` | De editor (2.1) |
| `tests/rich-editor.php`, `tests/js/admin-rich.test.js` | Tests van de editor (2.1) |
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

## CSP en het scripts-mechanisme

De beheer-CSP is standaard `default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'`
(geen scripts). Een beheerpagina kan een eigen script vragen door `'scripts' => ['bestand.js']` aan `AdminController::page()` mee te geven;
`AdminController::headers()` zet dan `script-src 'self'` in de CSP, alleen voor die pagina. `connect-src 'self'` komt er alleen bij als de pagina
dat ook vraagt met `'connect' => true` (nu alleen het mediaoverzicht, voor het live zoeken). Inline scripts en inline stijlen blijven overal verboden.

| Pagina | CSP |
|---|---|
| Mediaoverzicht | `script-src 'self'; connect-src 'self'` (ongewijzigd) |
| Pagina-editor, alleen als de pagina een rich-textveld heeft | `script-src 'self'` (geen `connect-src`) |
| Alle andere beheerpagina's, en de pagina-editor zonder rich-textvelden | strikt, zonder scripts |

## De editor (milestone 2.1)

**Wat het is:** een eigen, kleine editor in een los bestand, `public/assets/js/admin-rich.js` (geen bibliotheek, geen Node, geen buildproces, geen CDN),
met stijlen in `public/assets/css/admin.css` (`.rich-editor`). Hij gebruikt `contenteditable` en `document.execCommand` voor de beperkte bewerkingen.

**Knoppen:** vet, cursief, gewone alinea, kop 2, kop 3, opsomming, genummerde lijst, link, opmaak verwijderen. Sneltoetsen: Ctrl/Cmd+B, I en K.
De toolbar is een `role="toolbar"` met echte knoppen (pijltjestoetsen verplaatsen de focus), het tekstvak heeft `role="textbox"` en is aan het
label van het veld gekoppeld.

**Link:** een eigen paneel (geen browserprompt) met webadres, "Openen in een nieuw tabblad" (standaard uit), Toepassen, Link verwijderen en Annuleren.
Staat de cursor in een bestaande link, dan toont het paneel die link en kan hij worden aangepast of verwijderd. Adressen worden bruikbaar gemaakt:
`www.example.nl` wordt `https://www.example.nl`, een e-mailadres wordt `mailto:`, een telefoonnummer wordt `tel:`. Een relatief pad moet met `/` beginnen.
Een nieuw tabblad geeft altijd `target="_blank" rel="noopener noreferrer"`.

### Profielen

| Profiel | Knoppen |
|---|---|
| **L** (beperkt) | vet, cursief, link, opmaak verwijderen. Geen koppen, geen lijsten. |
| **V** (uitgebreid) | ook gewone alinea, kop 2, kop 3, opsomming en genummerde lijst. |

Het profiel stuurt **alleen de knoppen en de omzetting in de editor** (geplakte of geladen koppen en lijsten worden in L gewone alinea's).
**De server-side sanitizer is voor elk veld gelijk** en laat in alle gevallen de volledige toegestane lijst door. Dat is in 2.1 een bewuste keuze: een
tweede set regels in de sanitizer hoort niet in een fundament-milestone. Wil je later ook server-side afdwingen dat een L-veld geen koppen of lijsten
bevat, dan kan `Rich::prepare()` en `Rich::render()` daarvoor een profielparameter krijgen.

### Een veld activeren (nog niet in 2.1)

1. Zet de veldsleutel in `config/rich_text.php`, met profiel: `'fields' => ['about.intro_1' => 'L', 'about.style_text' => 'V']`. Een gewone lijst met sleutels mag ook en
   krijgt profiel L. Alleen velden van het type `longtext` worden een editor.
2. De pagina-editor zet dan `data-rich="L"` of `"V"` (en `data-rich-max`) op de textarea en laadt `admin-rich.js`; zonder rich-velden gebeurt dat niet.
3. **Voordat een veld echt gebruikt kan worden is nog nodig (milestone 2.2 en verder), en dit is in 2.1 bewust niet gebouwd:**
   het paginabeheer moet de waarde opslaan via `Rich::prepare()` met `field_type = 'richtext'` en bestaande platte tekst naar HTML omzetten voor de editor,
   en het template van het veld moet `rich()` gebruiken. Tot die tijd slaat het paginabeheer HTML in zo'n veld op als gewone tekst (geescaped, onschadelijk).
   **Zet daarom in 2.1 geen sleutels in `config/rich_text.php`.** Een test bewaakt dat de lijst leeg is.

### Werking en de textarea

- De bestaande `<textarea name="f[veld]">` blijft het formulierveld, met dezelfde `id` en `name`. De editor verbergt hem en vult hem bij elke wijziging, bij het
  verlaten van het vak en bij het verzenden van het formulier met de actuele HTML. Er is geen tweede formulierveld en er is geen eigen opslag.
- `required` verhuist naar `aria-required` op het tekstvak (een verborgen verplicht veld blokkeert anders het formulier).
- De tekenteller telt zichtbare tekens tegen `data-rich-max` (4000). De server blijft leidend.

### Zonder JavaScript

De textarea blijft staan. Bij elk rich-veld toont de pagina een duidelijke waarschuwing dat de gebruiker dan ruwe HTML ziet; zodra de editor start, verdwijnt die waarschuwing.
Ondersteunt de browser de editor niet, of gaat er bij het starten iets mis, dan blijft de textarea zichtbaar en bruikbaar.

### Veiligheid van de editor (JavaScript is geen beveiligingslaag)

- **De server beslist.** Alles wat de browser verstuurt gaat bij het opslaan door `Rich::prepare()` en wordt bij elke weergave opnieuw opgeschoond. Er is geen tweede sanitizer.
- Het script zet **nooit** HTML-tekst in de pagina (geen `innerHTML =`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `eval`). Geladen inhoud en geplakte
  HTML worden in een inert `DOMParser`-document gelezen en daarna **knoop voor knoop opnieuw opgebouwd** met `createElement` en `createTextNode` uit een toegestane
  lijst (`p br strong em h2 h3 ul ol li a`). Scripts, stijlen, afbeeldingen, iframes, svg, formulieren en alle attributen behalve een veilige `href` (en `target` met `rel`) vallen weg.
- Plakken: de standaardactie wordt altijd geblokkeerd. Geplakte HTML wordt omgezet zoals hierboven; Google Docs (`<b style="font-weight:normal">`) en Word (spans met stijlen,
  `mso`-klassen) worden daarbij goed behandeld; lukt dat niet, dan wordt de platte tekst ingevoegd. Slepen van inhoud naar het tekstvak is geblokkeerd.
- Links: dezelfde regels als `Rich::safeHref()` (alleen `http`, `https`, `mailto`, `tel`, relatieve paden en ankers). Het script toont een melding bij een niet toegestaan adres,
  maar de server controleert opnieuw.
- Geen netwerkverzoeken, geen browseropslag, geen externe bronnen. De CSP staat alleen `script-src 'self'` toe.

### Handmatige controle in een browser (nodig na 2.1, en bij 2.2)

De geautomatiseerde tests dekken de logica en de markup, maar niet het echte bewerken. Controleer in Chrome, Safari en Firefox zodra een veld actief is:
vet, cursief, kop, lijst, link invoegen, link aanpassen, link verwijderen, opmaak wissen, plakken uit Word, Google Docs en een webpagina, sneltoetsen, toetsenbordbediening
van de toolbar en het linkpaneel, en een kleiner scherm.

## Tests

`php tests/rich-text.php` (ook onderdeel van `bash scripts/dev.sh test`): normale HTML, onveilige HTML (scripts, eventhandlers, javascript-links en vermomde varianten,
data-URL's, inline CSS, iframes, geneste en malformed HTML, 800 willekeurige combinaties met een onafhankelijke controle van de uitvoer, extreme nesting), validatie en limieten,
het onderscheid tussen gewone tekst en rich text, het gedrag zonder DOMDocument (gesimuleerd), de beheerdiagnose en het behoud van het bestaande gedrag.
De vergelijking met de publieke nulmeting blijft `php tests/baseline.php --check`.

**Milestone 2.1:** `php tests/rich-editor.php` (ook onderdeel van `bash scripts/dev.sh test`): bestanden, statische veiligheidscontrole van het script, configuratie en profielen,
de pagina-editor zonder en met (in het geheugen) actief gemaakte velden, CSP, server-side beveiliging, en dat de publieke uitvoer niet verandert.
Het gedrag van het script zelf test je met `tests/js/admin-rich.test.js` (Node + jsdom, optioneel; zie het bestand voor de opdracht). jsdom kent geen echte `contenteditable`
en `execCommand`: die worden nagebootst, dus dit dekt activatie, profielen, veilig laden en plakken, het linkpaneel en de URL-controle, maar niet het echte bewerken.

## Bewust niet in milestone 1 en 2.1

Milestone 1: de editor, het aanpassen van de pagina-editor, het dienstenbeheer, een formaatkolom voor diensten, het aanwijzen van velden in `config/rich_text.php`, en het gebruik van
`rich()` in templates.

Milestone 2.1 (de editor zelf) is wel gebouwd, maar **levert nog geen actieve rich-textvelden op**. Nog steeds niet gebouwd: velden activeren in `config/rich_text.php`; opslaan als
`richtext` in het paginabeheer en het omzetten van bestaande platte tekst; templates omzetten naar `rich()`; publieke `.rich`-vormgeving; dienstenbeheer en migratie 006;
server-side afdwingen van het profiel.
