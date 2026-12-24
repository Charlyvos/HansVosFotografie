# Installatie: meerdere foto's selecteren, bulkcategorie en fototitels

Basis: commit `a6c221c` op `main`. **Geen databasemigratie nodig.**

## Installeren (lokaal)

1. Controleer met `git status` en `git log --oneline -1` dat je op `a6c221c` staat zonder eigen wijzigingen.
2. Kopieer `storage/database/` als back-up.
3. Pak de ZIP uit in de hoofdmap van het project en laat bestaande bestanden vervangen.
4. Draai `scripts/dev.sh test`. Voor de nulmeting: `php tests/baseline.php --check`.
5. Ververs de browser.

Op STRATO (later): alleen `app/` en `public/assets/` uit de ZIP zijn nodig.

## Zo werkt het

- Vink foto’s aan in Media. De actiebalk onderaan toont het aantal.
- Kies een categorie, klik op Toewijzen en bevestig.
- De categorie wordt **toegevoegd**. Andere categorieën en de portfoliovolgorde blijven bestaan; de foto komt achteraan.
- De selectie geldt voor de huidige pagina. Wat door zoeken of filteren verdwijnt, valt uit de selectie.
- Zonder JavaScript zijn de selectievakjes verborgen; per foto wijzigen blijft werken.

## Namen in het beheer

De Nederlandse titel wordt getoond. Zonder titel: de bestandsnaam zonder extensie en technische codes, of “Foto zonder titel” bij een cameranaam of nummer. Er wordt niets aan bestanden of sleutels veranderd. De bestandsnaam staat nog op de detailpagina. Zoeken werkt nu ook op titel.

## Handmatig controleren

- [ ] Enkele en alle foto’s selecteren, wissen en toewijzen.
- [ ] Zoeken, filteren, bladeren en uploaden met een selectie.
- [ ] De actiebalk op een telefoon.
- [ ] Titels in Media, Portfolio en de fotokiezers.
- [ ] Portfoliovolgorde is na een bulktoewijzing ongewijzigd.
