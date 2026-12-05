# CMS: beheeromgeving

Stand: mijlpaal 1 (fundament). Beheer staat onder `/beheer/` en is alleen in het Nederlands.

## Wat er nu werkt

- Inloggen (`/beheer/inloggen/`) en uitloggen (knop bovenaan, alleen via POST met CSRF-token).
- Beveiligde sessies, CSRF-bescherming, begrensde inlogpogingen, logboek van beheeracties (tabel `admin_log`).
- Het aanmaken van de eerste beheerder, op twee manieren (hieronder).
- Een eenvoudige welkomstpagina als dashboard. Het echte dashboard, de mediabibliotheek en het beheer van teksten, diensten, portfolio, pagina's, instellingen en navigatie volgen in latere mijlpalen.

De publieke website is niet veranderd. Ze gebruikt nog steeds geen sessies.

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

Dit draait `tests/smoke.php` (publieke site) en daarna `tests/cms.php` (CMS-fundament). De CMS-tests gebruiken een tijdelijke database en een sessie in het geheugen.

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
