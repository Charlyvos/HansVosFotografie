# Open punten

## Nog van Hans nodig

| Onderwerp | Waar komt het |
|---|---|
| Echte foto's voor het portfolio (nu placeholders), zie `docs/PORTFOLIO_IMPORT.md` | Portfolio, homepage |
| Foto's voor de koppen van elke pagina, het portret en de overige plekken (lijst in `docs/DESIGN.md`) | Alle pagina's |
| Titels, locaties en jaartallen per foto | Portfolio |
| Boeken, publicaties, prijzen en exposities (jaartal, titel, plaats of uitgever), in `config/placeholder_content.php` onder `publications` | Over Hans |
| Prijzen en formaten van fotoprints, en de juiste naam van het zwart-witpapier (op de site staat "Barytha") | Fotoprints |
| Links naar de vier video's (Lijnen lijnen lijnen, Landschappen, Praag, Parkeerplaatsen) | Fotoprints (`config/placeholder_content.php`) |
| Foto's van prints aan de muur (voorbeelden) | Fotoprints |
| Teksten per dienst. De teksten zijn kort en gebaseerd op wat er op de huidige site staat | Diensten |
| Mag er een referentielijst of opdrachtgevers genoemd worden | Diensten |
| Contactgegevens: e-mail, telefoon, adres. Eerst bevestigen, dan invullen in `config` | Contact |
| Welk e-mailadres is het primaire contactadres? De huidige site noemt er twee | Contact, formulier |
| Sociale-mediaprofielen die op de site mogen (YouTube, Instagram, LinkedIn staan in de mockup, LinkedIn staat niet op de huidige site) | Footer, contact |
| Logo in vectorvorm | Header, footer |
| Of de slogan "Photography is about seeing." in het Nederlands zo blijft | Homepage |
| Goedkeuring van de teksten in de ik-vorm (homepage en Over Hans) | Homepage, Over Hans |
| Privacyverklaring en voorwaarden | Footer (nog niet gemaakt) |

In de lokale omgeving staat bij inhoud die nog bevestigd moet worden een gele markering "Te bevestigen". Op de live site is die niet zichtbaar.

## Nog in te stellen

| Onderwerp | Hoe |
|---|---|
| Mail van het contactformulier | `docs/CONTACT_FORM.md` |
| Basis-URL en `noindex` uitzetten bij de livegang | `site_url` en `noindex` in `config.local.php` |
| `env` op `production` op de server (standaard) | `config.local.php` niet aanmaken met `env = local` op STRATO |
| Oude WordPress-URL's | Alleen `/afdrukken/` en de oude categorie-URL's zijn bekend. Een lijst van alle oude URL's (sitemap of Search Console) is nodig voor volledige redirects |
| PHP 8.4, SQLite, schrijfrechten en `.htaccess` op STRATO | Testen in de migratiefase |

## Bewust niet opgenomen

- Kaart op de contactpagina (geen bevestigd adres, en een kaart van een derde partij vraagt toestemming).
- Prijzen, formaten, referenties en biografische details die niet op de huidige site of in de aangeleverde gegevens staan.
- Fullscreen fotoweergave (lightbox): de mockup toont die, maar dit is nog niet gebouwd.
