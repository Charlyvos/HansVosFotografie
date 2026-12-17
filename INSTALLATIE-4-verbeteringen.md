# Installatie: mediakiezer, social-iconen, portfolio-archief en uploaden

## Lokaal (Mac)
1. Maak eerst een back-up van `storage/database/` en `public/media/photos/`.
2. Pak de ZIP uit over `~/Desktop/HansVosFotografie` (de mappen komen overeen).
3. In Terminal:

       cd ~/Desktop/HansVosFotografie
       php scripts/migrate.php

4. Testen:

       php tests/upload-portfolio.php

Bij grote foto's: controleer `upload_max_filesize` (minimaal 2M) en `post_max_size` (minimaal 8M):

       php -r 'echo ini_get("upload_max_filesize"), " ", ini_get("post_max_size"), PHP_EOL;'

## STRATO (MySQL), als je daar gaat publiceren
1. Back-up van database en `public/media/photos/`.
2. Upload de bestanden uit de ZIP (de map `tests/` is daar niet nodig).
3. Migratie 007: met SSH `php scripts/migrate.php`; zonder SSH het bestand
   `database/handmatig/007_portfolio_archive_mysql.sql` eenmalig in phpMyAdmin uitvoeren.
4. `public/media/photos/` moet schrijfbaar zijn en PHP moet GD met WebP hebben (het uploadpaneel meldt het als dat ontbreekt).
