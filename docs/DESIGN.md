# Ontwerp

Het ontwerp volgt de twee mockups (homepage, en de montage met Portfolio, Over Hans, Diensten, Fotoprints, Workshops, Contact en fotoweergave):
donker en licht afwisselend, grote kop met foto, editorial uitstraling, een vaste header.

## Bestanden

| Onderdeel | Bestand |
|---|---|
| Stijlblad | `public/assets/css/site.css` |
| JavaScript (header, menu, portfolio-tabs, onthullen) | `public/assets/js/site.js` |
| Layout met metadata | `app/Views/layout.php` |
| Pagina's | `app/Views/pages/` (home, portfolio, about, services, prints, workshops, contact, not-found) |
| Teksten NL en EN | `lang/nl.php`, `lang/en.php` |

## Herbruikbare onderdelen (`app/Views/partials/`)

| Onderdeel | Gebruik |
|---|---|
| `header.php`, `footer.php`, `logo.php`, `lang-switch.php` | Navigatie, voet, woordmerk (tijdelijk tekst), NL / EN |
| `page-hero.php` | Kop van binnenpagina's, met achtergrondfoto (`slot`) |
| `button.php` | Knop: `outline-light`, `outline-dark`, `solid-dark`, `solid-light` |
| `eyebrow.php` | Klein kopje met lijn |
| `photo.php` | Foto uit de database, testfoto of placeholder, met `srcset` |
| `contact-form.php` | Formulier (donker of licht) |

Aanroepen: `<?= partial('button', ['href' => '/contact/', 'label' => 'Contact', 'variant' => 'solid-dark']) ?>`.

## Homepage

Volgorde en kleur: hero (donker), Over Hans (licht), Diensten (donker), portfolioselectie (licht), contact (donker).

- **Diensten:** vier uitgelichte diensten (Architectuur-, Bedrijfs-, Bouw- en Dronefotografie), dezelfde titels en teksten als op de dienstenpagina. Redactionele kolommen met nummer, compacte foto, titel en korte tekst; elk blok verwijst naar de dienst op de dienstenpagina, en een knop naar alle zes.
- **Portfolioselectie:** weinig tekst, grote foto's in een asymmetrische compositie met verschillende formaten (`App\Core\Bento`, kiest het blok op basis van liggend of staand).
- **Hero:** achtergrondfoto (`hero` in `public/assets/img/slots/`) met een subtiele donkere overlay; op kleine schermen een gelijkmatige overlay voor leesbaarheid.

## Portfolio

- Tabs: `.tabs`, rij links, actieve tab met onderstreping, op mobiel horizontaal scrollbaar.
- Masonry: `.masonry` met CSS-kolommen. 1 kolom onder 36em, 2 kolommen vanaf 36em, 3 kolommen vanaf 62em. Elke foto heeft `aspect-ratio` uit zijn eigen afmetingen (database), wordt dus nooit bijgesneden en veroorzaakt geen verspringen tijdens het laden. De browser verdeelt de foto's gelijkmatig over de kolommen, zodat er geen grote lege ruimtes ontstaan. Een foto staat onder de vorige in dezelfde kolom (volgorde per kolom, zoals bij Pinterest).
- Placeholders krijgen wisselende vaste beeldverhoudingen, zodat het raster ook zonder foto's realistisch oogt.

## Kleuren en typografie

Variabelen bovenin `site.css`. Lettertype: Inter als dat geinstalleerd is, anders Helvetica Neue of het systeemlettertype. Een eigen lettertype wordt later zelf gehost (geen Google Fonts, vanwege privacy).

## Testfoto's voor de overige plekken

Echte portfoliofoto's gaan via het importscript (`docs/PORTFOLIO_IMPORT.md`). Voor de overige plekken zet je een bestand in
`public/assets/img/slots/` (`.jpg`, `.webp` of `.png`); zonder bestand verschijnt een placeholder met het label "Placeholder".

| Bestandsnaam | Plek |
|---|---|
| `hero` | Hero homepage, ook gebruikt voor Open Graph |
| `hero-portfolio`, `hero-about`, `hero-services`, `hero-prints`, `hero-workshops`, `hero-contact` | Kop van de pagina |
| `tile-architectuur`, `tile-mensen`, `tile-lucht`, `tile-vrij` | Categorietegels zolang er geen foto's in de database staan |
| `select-1` t/m `select-4` | Selectie homepage zolang er geen foto's in de database staan |
| `portrait` | Portret in "Een leven in fotografie" |
| `about-photo` | Foto op Over Hans |
| `contact-bg` | Achtergrond contactsectie homepage |
| `service-architecture`, `service-corporate`, `service-construction`, `service-drone`, `service-people`, `service-realestate` | Foto per dienst |
| `print-example-1`, `print-example-2` | Voorbeelden van prints |
| `video-0` t/m `video-3` | Beeld bij de videotegels |
| `workshop-camera`, `workshop-darkroom` | Foto's bij de workshops |
| `cat-{categorie}-{nummer}` | Alleen voor het uitproberen van het bento-raster met placeholders |

De map staat in `.gitignore`.

## Responsive gedrag

- Vanaf 62em (ongeveer 990 px): volledige navigatie met uitklapmenu's.
- Onder 62em: menuknop met schermvullend menu, submenu's klappen open met het pijltje; het fotoraster in twee kolommen.
- Onder 48em: secties onder elkaar, tegels in twee kolommen of een kolom.
- Animaties (verschijnen bij scrollen, wisselen van tab, hover) staan uit bij `prefers-reduced-motion`.

## Bekende tijdelijke punten

- Geen fullscreen fotoweergave (lightbox) in het portfolio; de mockup toont die wel.
- Categorieen en diensten in het menu komen uit `config/placeholder_content.php` zolang er geen categorieen in de database staan.
- Het woordmerk is tekst; het logo in vectorvorm volgt.
