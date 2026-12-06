# CMS: beheeromgeving

Stand: mijlpaal 2b (centraal paginabeheer). Beheer staat onder `/beheer/` en is alleen in het Nederlands.

## Wat er nu werkt

- Inloggen (`/beheer/inloggen/`) en uitloggen (knop bovenaan, alleen via POST met CSRF-token).
- Beveiligde sessies, CSRF-bescherming, begrensde inlogpogingen, logboek van beheeracties (tabel `admin_log`).
- Het aanmaken van de eerste beheerder, op twee manieren (hieronder).
- Een eenvoudige welkomstpagina als dashboard met een link naar het paginabeheer.
- **Centraal paginabeheer** onder `/beheer/paginas/` (mijlpaal 2b, zie hieronder).
- De mediabibliotheek, het portfolio (foto's en categorieën), de navigatie en de website-instellingen volgen in latere mijlpalen.

De publieke website is niet veranderd. Ze gebruikt nog steeds geen sessies.

## Paginabeheer (mijlpaal 2b)

Eén centrale plek voor alle reguliere pagina's: `/beheer/paginas/`. Er is geen apart beheer voor de homepage, de diensten of iets anders.

### Overzicht

Een tabel met alle pagina's uit `config/page_types.php` (Homepage, Portfolio, Over Hans, Diensten, Fotoprints, Workshops, Contact), met per pagina: de naam, het paginatype, of de Nederlandse en Engelse inhoud aanwezig is (`42 van 42 velden`), de status en de actie Bewerken. De 404-pagina is een systeempagina en staat er niet in. Een pagina die wel in de database staat maar geen paginatype heeft, wordt getoond maar niet bewerkbaar gemaakt. Een pagina die nog niet is geseed, krijgt de melding om `php scripts/seed-content.php` te draaien.

De status komt uit `page_translations.is_published`. De publieke website gebruikt die waarde nog niet om pagina's te verbergen, daarom is er bewust geen schakelaar. Home en Contact zijn vergrendelde systeempagina's.

### Editor

`/beheer/paginas/{pagina}/{taal}/`, bijvoorbeeld `/beheer/paginas/about/nl/`. Elke taal is een eigen formulier en wordt apart opgeslagen. Het formulier toont alleen de velden van het paginatype, in de secties en met de labels uit `config/page_types.php`:

- **Paginagegevens:** paginatitel (ook in het menu), SEO-titel en beschrijving voor zoekmachines. Leeg laten van de laatste twee gebruikt de standaardwaarde.
- **Velden:** korte tekst (een regel, maximaal 255 tekens) en lange tekst (alinea's gescheiden door een lege regel, maximaal 4000 tekens). Platte tekst, geen HTML.
- **Diensten** (alleen op de dienstenpagina): de zes diensten, elk met titel en tekst. Het anker (`#dronefotografie`) staat vast, zodat bestaande links blijven werken.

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

Niets nieuws. De templates lezen de teksten via `Lang::get()`, dat sinds mijlpaal 2a eerst in de database kijkt en terugvalt op `lang/*.php`. De diensten komen via `Content::items()`. Opgeslagen wijzigingen zijn dus direct zichtbaar. Het ongewijzigd opslaan van alle pagina's verandert de publieke HTML niet (getest).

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

Dit draait `tests/smoke.php` (publieke site), `tests/cms.php` (CMS-fundament), `tests/content.php` (paginainhoud, mijlpaal 2a) en `tests/pages.php` (paginabeheer, mijlpaal 2b). De tests gebruiken een tijdelijke database en een sessie in het geheugen. De vergelijking met de nulmeting van de publieke site doe je apart: `php tests/baseline.php --check`.

**Wat de geautomatiseerde tests niet dekken:** de echte PHP-sessiecookie in een browser. Controleer dat handmatig:

1. `bash scripts/dev.sh start` en open `http://127.0.0.1:8000/beheer/`. Je wordt doorgestuurd naar het inlogscherm.
2. Log in. Open de ontwikkelaarstools van je browser, tabblad Opslag of Application, Cookies. Er is een cookie `hvbeheer` met pad `/beheer`, HttpOnly en SameSite=Strict. De cookie is lokaal niet Secure, omdat je via http werkt. Op de echte site (https) wel.
3. Open `http://127.0.0.1:8000/` (de publieke site). Er verschijnt daar geen `hvbeheer`-cookie bij de publieke pagina's.
4. Klik op Uitloggen en probeer daarna `/beheer/` opnieuw: je komt weer op het inlogscherm.

## Bekende grenzen

- De beheeromgeving heeft https nodig op de echte site. Zonder https wordt de cookie niet als Secure gemarkeerd.
- Beperking van pogingen werkt per IP-adres. Achter een gedeeld IP-adres (kantoor) tellen pogingen samen.
- Wachtwoord vergeten: in deze mijlpaal is er geen herstelpagina. Een extra beheerder aanmaken kan met `php scripts/create-admin.php` (alleen met Terminal-toegang).
- De Content-Security-Policy staat nu geen scripts toe. Zodra een latere mijlpaal JavaScript in het beheer nodig heeft (foto-upload), wordt dat bewust aangepast.

## Handmatige controle van het paginabeheer (in de browser)

De geautomatiseerde tests dekken de logica, niet de weergave. Controleer eenmalig:

1. `bash scripts/dev.sh start`, log in op `http://127.0.0.1:8000/beheer/` en klik op Pagina's beheren.
2. Het overzicht toont zeven pagina's, bij elke pagina Nederlands en Engels als aanwezig.
3. Open Over Hans, wijzig de titel bij Stijl en sla op. Er verschijnt een groene melding. Open `http://127.0.0.1:8000/over-hans/`: de nieuwe titel staat er. De Engelse pagina `http://127.0.0.1:8000/en/about/` is niet veranderd.
4. Wis een verplicht veld en sla op: een rode melding, het veld is gemarkeerd, de rest van uw invoer staat er nog, en er is niets opgeslagen.
5. Open Diensten, wijzig de tekst van een dienst, sla op en bekijk `/diensten/` en de homepage.
6. Zet de wijzigingen terug zoals u ze wilt hebben.

## Bekende grenzen van het paginabeheer

- Alleen platte tekst. Lange tekst wordt op de publieke pagina in een alinea getoond; de templates zijn in deze mijlpaal bewust niet aangepast, dus lege regels tussen alinea's worden daar nog niet als aparte alinea's weergegeven.
- Boeken, publicaties, prijzen en exposities op Over Hans staan nog in `config/placeholder_content.php` en zijn dus nog niet via het CMS te beheren. Dat geldt ook voor de links van de vier video's op Fotoprints, de contactgegevens en de sociale-mediaprofielen (instellingen), en voor foto's en afbeeldingen (mediabibliotheek, portfolio).
- Titels van portfoliocategorieën en hun volgorde horen bij het portfoliobeheer in een latere mijlpaal.
- Ankers en adressen van pagina's zijn niet bewerkbaar, om SEO-waarde en bestaande links te beschermen.
- Twee beheerders die tegelijk dezelfde pagina en taal bewerken: de laatste die opslaat wint. Er is geen bewerkingsslot.
- Pagina's verbergen (`is_published`) staat in het datamodel maar wordt door de publieke site nog niet gebruikt.
