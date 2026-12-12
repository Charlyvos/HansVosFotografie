# Hans Vos Fotografie - nieuwe website

Eigen website (PHP 8.4, server-side gerenderd) met eigen beheeromgeving (nog te bouwen), Nederlands en Engels,
bedoeld voor STRATO shared hosting.

- Status en keuzes: `PROJECT_STATUS.md`
- Open punten en benodigde inhoud: `docs/OPEN_PUNTEN.md`
- Architectuur: `docs/ARCHITECTURE.md`, database: `docs/DATABASE.md`
- Ontwerp, onderdelen en testfoto's: `docs/DESIGN.md`
- Foto's in het portfolio zetten: `docs/PORTFOLIO_IMPORT.md`
- Contactformulier en mail: `docs/CONTACT_FORM.md`
- Inhoud van de huidige website: `docs/CONTENT_INVENTORY.md`

## Uitgangspunten

- Alles wordt eerst lokaal gebouwd en getest. Tijdens de ontwikkeling gaat niets naar STRATO.
- De bestaande WordPress-website blijft online en wordt niet gewijzigd.
- Originele foto's blijven op de computer van Hans. Alleen geoptimaliseerde versies komen op de server.

## Vereisten (Mac)

- PHP 8.2 of hoger, bij voorkeur 8.4, met `pdo_sqlite`, `mbstring`, `gd` (WebP), `exif`, `fileinfo`
- Voor opgemaakte tekst (rich text, vanaf milestone 2) ook `dom`; zonder die extensie blijft de site werken en wordt opgemaakte tekst veilig geweigerd (zie `docs/RICH_TEXT.md`)
- Node.js is voor het draaien van de website niet nodig

## Lokaal starten en stoppen

Alle opdrachten vanuit de projectmap:

```bash
cd ~/Desktop/HansVosFotografie
bash scripts/dev.sh start      # server starten (maakt ook de database aan)
bash scripts/dev.sh status     # draait de server?
bash scripts/dev.sh stop       # server stoppen
bash scripts/dev.sh restart    # opnieuw starten
bash scripts/dev.sh test       # automatische controles
bash scripts/dev.sh import     # foto's importeren in het portfolio (met --check: omgeving controleren)
bash scripts/dev.sh migrate    # databasemigraties uitvoeren
bash scripts/dev.sh logs       # laatste regels van het serverlog
```

De site draait daarna op http://127.0.0.1:8000/. Een andere poort: `PORT=8080 bash scripts/dev.sh start`.
Bij de eerste keer starten maakt het script `config/config.local.php` aan (met `env = local`). Daarmee is
http://127.0.0.1:8000/_status beschikbaar en zie je gele markeringen bij inhoud die nog bevestigd moet worden.

## Pagina's en URL's

| Pagina | Nederlands | Engels |
|---|---|---|
| Home | `/` | `/en/` |
| Portfolio | `/portfolio/` | `/en/portfolio/` |
| Over Hans | `/over-hans/` | `/en/about/` |
| Diensten | `/diensten/` | `/en/services/` |
| Fotoprints | `/fotoprints/` | `/en/prints/` |
| Workshops | `/workshops/` | `/en/workshops/` |
| Contact | `/contact/` | `/en/contact/` |
| Sitemap, robots | `/sitemap.xml`, `/robots.txt` | (zelfde) |

- Het portfolio is een pagina met tabs per categorie en een masonry-raster per tab. De gekozen categorie staat in het adres, bijvoorbeeld
  `/portfolio/#luchtfotografie` (Engels `/en/portfolio/#aerial-photography`).
- Oude categorie-URL's (`/portfolio/luchtfotografie/`) sturen door naar het juiste tabblad. `/afdrukken/` stuurt door naar `/fotoprints/`.
- URL's eindigen op een slash, net als op de huidige WordPress-site.
- Contact: `/contact/?onderwerp=print` (Engels `?subject=print`) kiest een onderwerp voor in het formulier.

## Mapstructuur

```
HansVosFotografie/
  app/              PHP-code
    Core/             Router, configuratie, database, migraties, mail, beveiliging, bento (homepage), foto-import
    Controllers/      Pagina's, contactformulier, status
    Models/           Portfolio, redirects, tijdelijke inhoud
    Views/            Templates (layout, pages, partials)
  config/           Configuratie, routes, redirects, tijdelijke inhoud
  database/         SQL-migraties
  lang/             Teksten NL en EN
  public/           Enige publiek bereikbare map (index.php, .htaccess, assets, media)
  storage/          Database, logs, mail (lokaal), sleutel (niet publiek)
  content-import/   Foto's om te importeren (raw/ staat in .gitignore)
  scripts/          dev.sh, migrate.php, import-photos.php, dev-router.php, STRATO-diagnose
  tests/            smoke.php
  docs/             Documentatie
```

## Configuratie

`config/config.php` bevat de standaardwaarden. Eigen instellingen komen in `config/config.local.php` (in `.gitignore`).

| Optie | Betekenis |
|---|---|
| `env` | `local` toont foutdetails, `/_status` en markeringen. Alles anders gedraagt zich als productie. |
| `site_url` | Basis-URL voor canonical, hreflang, Open Graph en sitemap. Leeg: afgeleid van het verzoek (alleen lokaal). |
| `noindex` | `true` houdt zoekmachines buiten (meta, header en robots.txt). Zet op `false` bij de livegang. |
| `db.driver` | `sqlite` (standaard) of `mysql` |
| `mail.*` | Contactformulier, zie `docs/CONTACT_FORM.md` |
| `contact.*` | Contactgegevens voor de contactpagina. Pas invullen na bevestiging. |
| `social.*` | Sociale-mediaprofielen (https-adressen) |

## Problemen oplossen

- Poort bezet: `PORT=8080 bash scripts/dev.sh start`
- Server start niet: `bash scripts/dev.sh logs`
- PHP-fouten en mailfouten: `storage/logs/php-error.log`
- Database opnieuw beginnen: zie `docs/PORTFOLIO_IMPORT.md`, onderdeel "Opnieuw beginnen"
