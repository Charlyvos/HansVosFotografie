# CMS: beheeromgeving

Stand: mijlpaal 3b (mediabeheer). Beheer staat onder `/beheer/` en is alleen in het Nederlands.

## Wat er nu werkt

- Inloggen (`/beheer/inloggen/`) en uitloggen (knop bovenaan, alleen via POST met CSRF-token).
- Beveiligde sessies, CSRF-bescherming, begrensde inlogpogingen, logboek van beheeracties (tabel `admin_log`).
- Het aanmaken van de eerste beheerder, op twee manieren (hieronder).
- Een eenvoudige welkomstpagina als dashboard met een link naar het paginabeheer.
- **Centraal paginabeheer** onder `/beheer/paginas/` (mijlpaal 2b, zie hieronder).
- **Mediabeheer** onder `/beheer/media/` (mijlpaal 3b, zie hieronder).
- Foto's uploaden, het portfolio (foto's en categorieën), de navigatie en de website-instellingen volgen in latere mijlpalen.

De publieke website is niet veranderd. Ze gebruikt nog steeds geen sessies.

## Mediabeheer (mijlpaal 3b)

Foto's bekijken, zoeken, filteren, archiveren en terugzetten onder `/beheer/media/`. Zie `docs/MEDIA.md` voor de details (alleen `archived_at` wijzigt, publieke site filtert gearchiveerde foto's weg).

## Paginabeheer (mijlpaal 2b)

Eén centrale plek voor alle reguliere pagina's: `/beheer/paginas/`. Er is geen apart beheer voor de homepage, de diensten of iets anders.

### Overzicht

Een tabel met alle pagina's uit `config/page_types.php` (Homepage, Portfolio, Over Hans, Diensten, Fotoprints, Workshops, Contact), met per pagina: de naam, het paginatype, of de Nederlandse en Engelse inhoud aanwezig is (`42 van 42 velden`), de status en de actie Bewerken. De 404-pagina is een systeempagina en staat er niet in. Een pagina die wel in de database staat maar geen paginatype heeft, wordt getoond maar niet bewerkbaar gemaakt. Een pagina die nog niet is geseed, krijgt de melding om `php scripts/seed-content.php` te draaien.

De status komt uit `page_translations.is_published`. De publieke website gebruikt die waarde nog niet om pagina's te verbergen, daarom is er bewust geen schakelaar. Home en Contact zijn vergrendelde systeempagina's.

### Editor

`/beheer/paginas/{pagina}/{taal}/`, bijvoorbeeld `/beheer/paginas/about/nl/`. Elke taal is een eigen formulier en wordt apart opgeslagen. Het formulier toont alleen de velden van het paginatype, in de secties en met de labels uit `config/page_types.php`:

- **Paginagegevens:** paginatitel (ook in het menu), SEO-titel en beschrijving voor zoekmachines. Leeg laten van de laatste twee gebruikt de standaardwaarde.
- **Velden:** korte tekst (een regel, maximaal 255 tekens) en lange tekst (alinea's gescheiden door een lege regel, maximaal 4000 tekens). Platte tekst, geen HTML.
- **Diensten** (alleen op de dienstenpagina): geen velden maar een verwijzing naar het eigen dienstenbeheer onder `/beheer/diensten/` (mijlpaal 2c). De pagina-editor wijzigt alleen de teksten op de pagina zelf.

Een nieuw veld toevoegen blijft hetzelfde als in mijlpaal 2a: een regel in `config/page_types.php`, een bestaande vertaalsleutel gebruiken, `php scripts/seed-content.php` draaien. De editor toont het veld daarna vanzelf.

### Regels bij het opslaan

| Onderdeel | Gedrag |
|---|---|
| Toegang | Alleen ingelogde beheerders. Anderen worden doorgestuurd naar het inlogscherm. |
| CSRF | Elk formulier heeft het sessietoken. Zonder geldig token wordt niets opgeslagen en blijft wat u had ingevuld staan. |
| Validatie | Aan de serverkant. Verplichte velden mogen niet leeg zijn, lengtes worden bewaakt, ongeldige UTF-8 en lijsten in plaats van tekst worden geweigerd. |
| Alles of niets | Bij een fout wordt niets opgeslagen, ook niet de geldige velden. Elk veld met een fout is gemarkeerd. |
| Alleen het schema | Velden die niet in `config/page_types.php` staan, of bij een andere pagina horen, worden genegeerd. |
| Alleen wat verandert | Onveranderde velden worden niet herschreven. Alleen gewijzigde velden krijgen de oorsprong `edited`, de rest blijft `seed`. |
| Andere taal en pagina's | Blijven onaangeroerd. |
| XSS | Waarden zijn platte tekst en worden overal met `e()` geëscaped, in het beheer en op de publieke site. |
| Database | Alleen prepared statements, standaard-SQL, in een transactie. Geen migratie nodig. |
| Logboek | `page_saved` met pagina en taal in `admin_log`. Nooit de inhoud zelf. |

### Wat de publieke site doet

Niets nieuws. De templates lezen de teksten via `Lang::get()`, dat sinds mijlpaal 2a eerst in de database kijkt en terugvalt op `lang/*.php`. De diensten komen via `App\Models\Services` (zie Dienstenbeheer). Opgeslagen wijzigingen zijn dus direct zichtbaar. Het ongewijzigd opslaan van alle pagina's verandert de publieke HTML niet (getest).

## Dienstenbeheer (mijlpaal 2c)

Alle diensten beheert u onder `/beheer/diensten/`. Er is geen vaste lijst meer: de zes bestaande diensten zijn gewone diensten geworden en u kunt er zelf aan toevoegen.

### Wat u kunt doen

| Actie | Waar | Gevolg |
|---|---|---|
| Nieuwe dienst toevoegen | Overzicht, knop Nieuwe dienst toevoegen | Komt achteraan in de volgorde. Nederlandse en Engelse titel en beschrijving. |
| Bewerken | Overzicht, Bewerken | Titel en beschrijving per taal, gepubliceerd ja/nee, uitgelicht op de homepage ja/nee. |
| Archiveren / Reactiveren | Overzicht | Een gearchiveerde dienst staat nergens op de website. Er wordt niets verwijderd; reactiveren zet alles terug, met de vorige status (concept blijft concept). |
| Volgorde | Overzicht, Omhoog / Omlaag | De volgorde in het overzicht is de volgorde op de dienstenpagina, in het menu en op de homepage. Werkt zonder JavaScript. |

Permanent verwijderen bestaat bewust niet.

### Wat waar zichtbaar is

| Plek | Toont |
|---|---|
| Dienstenpagina | Alle gepubliceerde, niet-gearchiveerde diensten |
| Menu (submenu Diensten, op elke pagina) | Dezelfde diensten, dezelfde volgorde |
| Homepage | Alleen de uitgelichte diensten daarvan |

Een dienst die in een taal geen titel heeft, ontbreekt alleen in die taal. Een concept (niet gepubliceerd) is nergens zichtbaar. Publiceren kan pas als de titel en de beschrijving in alle talen zijn ingevuld; een concept mag onvolledig zijn, maar de Nederlandse titel is altijd verplicht.

Staan er diensten in de database (in welke status dan ook), dan is de database de enige bron. Alleen een database zonder enige dienst valt terug op de lijst in `config/placeholder_content.php`.

### Ankers

Elke dienst heeft per taal een anker (het deel na het `#`-teken, bijvoorbeeld `#dronefotografie` en `#drone-photography`).

- **Aanmaken:** het anker wordt automatisch afgeleid van de titel in die taal (kleine letters, cijfers en streepjes; Nederlandse en andere accenttekens worden gewone letters; `&` wordt `en`). Een dubbel anker krijgt `-2`, `-3`, enzovoort. Uniek betekent: per taal, ook ten opzichte van de oude ankers (aliassen) van andere diensten.
- **Stabiel:** het anker verandert nooit vanzelf. Ook niet als u de titel wijzigt, en niet als u alleen de Engelse titel wijzigt. De bestaande zes diensten houden hun ankers; die komen overeen met wat de generator van hun titel maakt.
- **Bewust aanpassen:** op de bewerkpagina staat per taal de keuze "Anker aanpassen aan de titel zoals die nu is ingevuld", standaard uit. Dan wordt het anker afgeleid van de huidige titel en blijft het oude anker bewaard als alias (tabel `page_item_slug_aliases`). Op de dienstenpagina staat dan een onzichtbaar element met het oude anker, zodat oude links naar die plek blijven werken. Een fragment (`#...`) kan niet server-side worden doorgestuurd; daarom een alias in plaats van een redirect. Er zijn dus geen extra redirects en geen dubbele inhoud.
- **Eén bron:** de diensten, hun ankers en hun volgorde komen overal uit `App\Models\Services` (dienstenpagina, homepage, menu, beheer). Er staan geen ankerlijsten in templates.
- Een alias van een gearchiveerde of verborgen dienst staat niet op de website.

### Regels en beveiliging

Dezelfde als bij het paginabeheer: alleen ingelogd, CSRF-token bij elk formulier en elke actie (ook archiveren en verplaatsen), validatie aan de serverkant, alles of niets opslaan, prepared statements, platte tekst met escaping, logboek zonder inhoud (`service_created`, `service_saved`, `service_archive`, `service_restore`, `service_up`, `service_down`).

### Databasewijzigingen (migratie 004)

| Wijziging | Betekenis |
|---|---|
| `page_items.is_featured` | De dienst staat op de homepage. Bestaande rijen: de eerste vier diensten (`architecture`, `corporate`, `construction`, `drone`) krijgen 1, zoals de homepage nu is. |
| `page_items.archived_at` | Gearchiveerd. Leeg voor alle bestaande diensten. |
| `page_item_slug_aliases` | Oude ankers (`item_id`, `lang`, `slug`), verwijdert zichzelf mee als de dienst op databaseniveau wordt verwijderd (cascade). |

`page_items.is_visible` blijft de publicatiestatus. Bestaande diensten, vertalingen, ankers, volgorde en database-id's blijven ongewijzigd (getest op een database met eigen id's). Het seed-script zet bij een nieuwe database dezelfde vier diensten op de homepage en brengt een gearchiveerde of hernoemde dienst niet terug.

### Handmatige controle van het dienstenbeheer (in de browser)

1. Log in en open Diensten: zes diensten, vier met Homepage Ja.
2. Voeg een dienst toe (bijvoorbeeld Interieurfotografie, Interior photography, gepubliceerd en uitgelicht). Controleer `/diensten/`, `/en/services/`, het menu en de homepage, en klik op de links: elke link springt naar de juiste dienst.
3. Wijzig alleen de Engelse titel: het Engelse anker en alle links blijven gelijk.
4. Wijzig de Nederlandse titel zonder het vinkje: het anker blijft gelijk. Doe het daarna met het vinkje: het nieuwe anker werkt, en de oude link (bijvoorbeeld `/diensten/#dronefotografie`) springt nog steeds naar de dienst.
5. Archiveer de nieuwe dienst: weg van de website en uit het menu. Reactiveer: terug op dezelfde plek.
6. Verplaats een dienst omhoog of omlaag en controleer de volgorde op de dienstenpagina.
7. Zet de diensten terug zoals u ze wilt hebben.

### Bekende grenzen van het dienstenbeheer

- Een afbeelding koppelen kan pas met de mediamodule (volgende mijlpaal). De website toont tot die tijd de bestaande beeldplek; een nieuwe dienst krijgt een placeholder. Er is bewust geen uploadveld.
- Verplaatsen werkt per stap omhoog of omlaag, zonder slepen (dat vraagt JavaScript).
- Een aanpassing van het anker verandert de volgorde en alle andere ankers niet. Oude ankers blijven gewoon bewaard; er is geen scherm om aliassen te verwijderen.
- Op de homepage staat elke uitgelichte dienst; er is geen maximum. Het ontwerp is voor vier kaarten gemaakt; meer wordt een tweede rij.
- Twee beheerders die tegelijk dezelfde dienst bewerken: de laatste die opslaat wint.
- De pagina Diensten moet in de database staan (`php scripts/seed-content.php`); anders kunt u geen diensten toevoegen.
- `config/placeholder_content.php` (de standaardlijst) wordt alleen nog gebruikt voor het seeden en voor een database zonder enige dienst.

## Diagnose opgemaakte tekst

`/beheer/diagnose/` (alleen ingelogd, alleen lezen) controleert of de server opgemaakte tekst veilig kan verwerken (PHP-extensie `dom`). Zie `docs/RICH_TEXT.md`.

## De eerste beheerder aanmaken

### Manier 1: in de Terminal (lokaal, of op een server met SSH)

```bash
cd ~/Desktop/HansVosFotografie
bash scripts/dev.sh migrate
php scripts/create-admin.php
```

Het script vraagt om een gebruikersnaam, een weergavenaam (mag leeg) en twee keer het wachtwoord. Het wachtwoord wordt niet op het scherm getoond en komt nergens in een bestand of commando terecht.

### Manier 2: via de website (bedoeld voor STRATO zonder SSH)

Deze pagina bestaat alleen zolang er nog geen beheerder is en er een installatiecode is ingesteld.

1. Maak een lange, willekeurige code. In een Terminal op je Mac:

   ```bash
   php -r 'echo bin2hex(random_bytes(16)), "\n";'
   ```

2. Zet die code in `config/config.local.php` op de plek waar de site draait. Dat bestand staat niet in git. Voeg de sleutel `admin` toe aan wat er al staat, bijvoorbeeld:

   ```php
   <?php
   return [
       'admin' => ['setup_code' => 'HIER-DE-CODE-VAN-STAP-1'],
       // ... overige instellingen die er al staan, zoals 'site_url', 'mail' en 'noindex'
   ];
   ```

   De code moet minimaal 24 tekens lang zijn. Een kortere code wordt genegeerd.

3. Open `https://uw-domein/beheer/installatie/`, vul de installatiecode in en kies een gebruikersnaam en wachtwoord.
4. **Haal daarna de `setup_code` weer uit `config.local.php`.** Zodra er een beheerder bestaat, werkt de pagina al niet meer, maar een code die blijft staan hoort nergens te liggen.

Eisen aan het wachtwoord: minimaal 12 tekens, hooguit 72 bytes, niet de gebruikersnaam bevatten en minimaal 5 verschillende tekens.

## Wat er is beveiligd

| Onderdeel | Hoe |
|---|---|
| Wachtwoorden | `password_hash` (bcrypt), nooit leesbaar opgeslagen, niet in het logboek |
| Sessiecookie | HttpOnly, SameSite=Strict, Secure zodra de site via https wordt bezocht, alleen onder `/beheer` |
| Sessiebestanden | in `storage/sessions` (buiten de publieke map), strikte modus tegen overgenomen sessie-ID's |
| Sessieduur | 2 uur inactiviteit of 12 uur in totaal |
| Inloggen | nieuw sessie-ID en nieuw CSRF-token bij elke login, dezelfde melding voor een onbekende gebruiker en een fout wachtwoord |
| Pogingen | maximaal 5 mislukte inlogpogingen per 15 minuten per IP-adres (anoniem opgeslagen) |
| CSRF | geheim token per sessie in elk formulier, vergeleken met `hash_equals` |
| Uitloggen | alleen POST met token |
| SQL en XSS | alleen prepared statements, alle uitvoer met `e()` |
| Headers | beheerpagina's: geen cache, `noindex`, niet inkaderbaar, strikte Content-Security-Policy |

## Testen

```bash
cd ~/Desktop/HansVosFotografie
bash scripts/dev.sh test
```

Dit draait `tests/smoke.php` (publieke site), `tests/cms.php` (CMS-fundament), `tests/content.php` (paginainhoud, mijlpaal 2a) `tests/pages.php` (paginabeheer, mijlpaal 2b) en `tests/services.php` (dienstenbeheer, mijlpaal 2c), `tests/media.php` (mediaopslag, 3a) en `tests/media-admin.php` (mediabeheer, 3b). De tests gebruiken een tijdelijke database en een sessie in het geheugen. De vergelijking met de nulmeting van de publieke site doe je apart: `php tests/baseline.php --check`.

**Wat de geautomatiseerde tests niet dekken:** de echte PHP-sessiecookie in een browser. Controleer dat handmatig:

1. `bash scripts/dev.sh start` en open `http://127.0.0.1:8000/beheer/`. Je wordt doorgestuurd naar het inlogscherm.
2. Log in. Open de ontwikkelaarstools van je browser, tabblad Opslag of Application, Cookies. Er is een cookie `hvbeheer` met pad `/beheer`, HttpOnly en SameSite=Strict. De cookie is lokaal niet Secure, omdat je via http werkt. Op de echte site (https) wel.
3. Open `http://127.0.0.1:8000/` (de publieke site). Er verschijnt daar geen `hvbeheer`-cookie bij de publieke pagina's.
4. Klik op Uitloggen en probeer daarna `/beheer/` opnieuw: je komt weer op het inlogscherm.

## Bekende grenzen

- De beheeromgeving heeft https nodig op de echte site. Zonder https wordt de cookie niet als Secure gemarkeerd.
- Beperking van pogingen werkt per IP-adres. Achter een gedeeld IP-adres (kantoor) tellen pogingen samen.
- Wachtwoord vergeten: in deze mijlpaal is er geen herstelpagina. Een extra beheerder aanmaken kan met `php scripts/create-admin.php` (alleen met Terminal-toegang).
- De Content-Security-Policy staat geen scripts toe, behalve op het mediaoverzicht (`script-src 'self'` en `connect-src 'self'`, voor het live zoeken, zie `docs/MEDIA.md`) en op een pagina-editor met rich-textvelden (alleen `script-src 'self'`, voor de opmaakeditor, zie `docs/RICH_TEXT.md`; in milestone 2.1 heeft nog geen enkele pagina zo'n veld). Inline scripts blijven overal verboden. Een volgende pagina met JavaScript (foto-upload) moet zelf `scripts` aanvragen in `AdminController::page()`; `connect-src` komt er alleen bij met `'connect' => true`.

## Handmatige controle van het paginabeheer (in de browser)

De geautomatiseerde tests dekken de logica, niet de weergave. Controleer eenmalig:

1. `bash scripts/dev.sh start`, log in op `http://127.0.0.1:8000/beheer/` en klik op Pagina's beheren.
2. Het overzicht toont zeven pagina's, bij elke pagina Nederlands en Engels als aanwezig.
3. Open Over Hans, wijzig de titel bij Stijl en sla op. Er verschijnt een groene melding. Open `http://127.0.0.1:8000/over-hans/`: de nieuwe titel staat er. De Engelse pagina `http://127.0.0.1:8000/en/about/` is niet veranderd.
4. Wis een verplicht veld en sla op: een rode melding, het veld is gemarkeerd, de rest van uw invoer staat er nog, en er is niets opgeslagen.
5. Zet de wijzigingen terug zoals u ze wilt hebben.

De controle van het dienstenbeheer staat hieronder.

## Bekende grenzen van het paginabeheer

- Alleen platte tekst. Lange tekst wordt op de publieke pagina in een alinea getoond; de templates zijn in deze mijlpaal bewust niet aangepast, dus lege regels tussen alinea's worden daar nog niet als aparte alinea's weergegeven.
- Boeken, publicaties, prijzen en exposities op Over Hans staan nog in `config/placeholder_content.php` en zijn dus nog niet via het CMS te beheren. Dat geldt ook voor de links van de vier video's op Fotoprints, de contactgegevens en de sociale-mediaprofielen (instellingen), en voor foto's en afbeeldingen (mediabibliotheek, portfolio).
- Titels van portfoliocategorieën en hun volgorde horen bij het portfoliobeheer in een latere mijlpaal.
- Ankers en adressen van pagina's zijn niet bewerkbaar, om SEO-waarde en bestaande links te beschermen.
- Twee beheerders die tegelijk dezelfde pagina en taal bewerken: de laatste die opslaat wint. Er is geen bewerkingsslot.
- Pagina's verbergen (`is_published`) staat in het datamodel maar wordt door de publieke site nog niet gebruikt.
