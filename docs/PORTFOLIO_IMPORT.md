# Foto's in het portfolio zetten

Het portfolio leest foto's uit de database. Zolang er geen categorieen in de database staan, toont de site placeholders.
Met `scripts/import-photos.php` zet je je echte foto's erin, tot het CMS er is.

## Wat het script doet

- Leest je originelen. Die worden nooit gewijzigd of verplaatst.
- Maakt per foto geoptimaliseerde WebP-bestanden in drie formaten (640, 1280 en 2000 px breed, nooit groter dan het origineel) in `public/media/photos/`.
- **Overschrijft nooit een bestaand bestand** en verwijdert bij een fout alleen bestanden die tijdens diezelfde foto-import zijn aangemaakt (zie `docs/MEDIA.md`).
- Corrigeert de EXIF-oriëntatie. Alle metadata, dus ook GPS-gegevens, blijft achter: de nieuwe bestanden bevatten die niet.
- Legt de foto vast in de database, met titel (uit de bestandsnaam, cameranamen als `DSC_1234` krijgen geen titel), jaartal (uit de opnamedatum, als die er is) en afmetingen.
- Slaat voor **nieuwe** foto's ook op: SHA-256, oorspronkelijke bestandsnaam, originele afmetingen en bestandsgrootte. Bestaande foto's worden niet aangevuld.
- Maakt de vier categorieen aan als ze nog niet bestaan.
- Een foto die in meerdere categoriemappen staat (zelfde bestand) wordt een keer verwerkt en aan meerdere categorieen gekoppeld.
- Opnieuw draaien is veilig: foto's die er al zijn worden overgeslagen. Dezelfde inhoud onder een andere bestandsnaam wordt een aparte foto, met een melding.
- Vereist migratie 005: `bash scripts/dev.sh migrate` (de import stopt met een melding als die ontbreekt).

## Eerst controleren of de omgeving klopt

```bash
cd ~/Desktop/HansVosFotografie
bash scripts/dev.sh import --check
```

Dit draait de hele keten met een kleine testafbeelding: maken, als JPEG lezen, verkleinen, als WebP schrijven, terug lezen, uitvoermap en databasetabellen en -kolommen.
Bij elke stap staat `ok` of `MISLUKT` met de reden. Ontbreekt er iets (GD, WebP-ondersteuning, schrijfrechten, een migratie), dan staat dat er duidelijk bij.
Dezelfde controle draait ook bij `bash scripts/dev.sh test`.

## Stappen

1. Maak in `content-import/raw/` een map per categorie en kopieer je foto's erin (kopieen, niet de enige exemplaren):

   ```
   content-import/raw/architectuur-industrie/
   content-import/raw/mensen-aan-het-werk/
   content-import/raw/luchtfotografie/
   content-import/raw/vrij-werk/
   ```

   De volgorde van de bestandsnamen (alfabetisch, cijfers op waarde) bepaalt de volgorde in het portfolio.
   Wil je een eigen volgorde, begin de bestandsnamen dan met `01-`, `02-`, enzovoort.

2. Proefrun, die niets schrijft:

   ```bash
   cd ~/Desktop/HansVosFotografie
   bash scripts/dev.sh import --dry-run
   ```

3. Eerst proberen met een paar foto's, daarna alles:

   ```bash
   bash scripts/dev.sh import --limit=5
   bash scripts/dev.sh import
   ```

4. Bekijk het resultaat op http://127.0.0.1:8000/portfolio/ (de server draait na `bash scripts/dev.sh start`).

## Opnieuw beginnen

```bash
bash scripts/dev.sh stop
rm storage/database/hansvos.sqlite
rm -r public/media/photos
bash scripts/dev.sh start
```

Let op: dit wist ook andere inhoud in die database. Verwijder je alleen de database en laat je `public/media/photos` staan, dan weigert de import
de bestaande bestanden te overschrijven en meldt "Bestand bestaat al en wordt niet overschreven". Dat is bedoeld: verwijder de map dan bewust zelf.

## Foutmeldingen

- Een foto die niet verwerkt kan worden (beschadigd, geen JPEG/PNG/WebP, te groot voor het geheugen, bestandsnaam bestaat al) geeft een melding met de bestandsnaam en de reden. De rest wordt gewoon verwerkt. Aan het eind staat een lijst van mislukte foto's, en de opdracht eindigt met een foutcode.
- Een mislukte foto laat niets achter: geen halve WebP-bestanden en geen rij in de database. Bestanden die al bestonden blijven altijd staan.
- Ontbreken de vereisten, dan start de import niet en staat er wat er mist.

## Goed om te weten

- Kleurprofielen: de verkleinde bestanden krijgen geen ingebed kleurprofiel (sRGB wordt aangenomen). Foto's in Adobe RGB of ProPhoto kunnen er daardoor iets anders uitzien. Exporteer ze het liefst als sRGB.
- Geheugen: grote foto's (50 megapixel en meer) kunnen veel geheugen kosten. Het script staat op 2 GB. Lukt een foto niet, dan meldt het script dat en gaat het door met de rest.
- Schijfruimte: reken op ongeveer 1 tot 1,5 MB per foto voor alle drie de formaten. Met 155 foto's is dat ruim 150 MB. Dat telt later mee bij de 5 GB op STRATO.
- Titels, locaties, jaartallen en bijschriften pas je later aan in het CMS. Tot dan staan er alleen de titels uit de bestandsnamen.
- Testfoto's voor andere plekken (hero, portret, enzovoort) zet je in `public/assets/img/slots/`, zie `docs/DESIGN.md`.
