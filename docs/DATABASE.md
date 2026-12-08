# Database

Standaard SQLite (`storage/database/hansvos.sqlite`). Overstappen naar MySQL is voorbereid, maar nog niet getest.

## Werkwijze

- Schemawijzigingen staan als genummerde SQL-bestanden in `database/migrations/` (`001_initial.sql`, daarna `002_...`).
- `bash scripts/dev.sh migrate` (of `php scripts/migrate.php`) voert alleen de nog niet uitgevoerde bestanden uit.
- Uitgevoerde migraties worden bijgehouden in de tabel `schema_migrations`. Pas een uitgevoerde migratie nooit aan: maak een nieuwe.

## Één schema voor SQLite en MySQL

De SQL-bestanden gebruiken drie plaatshouders, die `app/Core/Migrator.php` per driver invult:

| Plaatshouder | SQLite | MySQL |
|---|---|---|
| `{{PK}}` | `INTEGER PRIMARY KEY AUTOINCREMENT` | `INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY` |
| `{{FK}}` | `INTEGER` | `INT UNSIGNED` |
| `{{ENGINE}}` | (leeg) | `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` |

Regels voor nieuwe migraties, zodat ze op beide werken:

- Alleen standaard-SQL. Geen SQLite-specifieke functies of MySQL-specifieke syntaxis.
- `VARCHAR(n)` voor kolommen met een UNIQUE-index, niet `TEXT`.
- Geen kolomnamen die in MySQL gereserveerd zijn (`key`, `value`, `position`, `year`, `order`, enzovoort).
- Geen `--`-commentaar midden in een regel met SQL. Commentaarregels moeten met `--` beginnen.
- Eén statement eindigt met `;` aan het eind van de regel.
- Kolommen `updated_at` worden door de applicatie bijgewerkt, niet door de database.
- Foreign keys aan een bestaande tabel toevoegen kan in SQLite alleen met een tabelherbouw: vermijd dat bij tabellen met gegevens.

## Overstappen naar MySQL (later)

1. Maak een lege database aan en vul in `config/config.local.php` in:
   ```php
   'db' => ['driver' => 'mysql', 'mysql' => ['host' => '...', 'name' => '...', 'user' => '...', 'password' => '...']],
   ```
2. `php scripts/migrate.php` bouwt het schema.
3. Inhoud overzetten via een exportscript (nog te maken, indien nodig).

## Tabellen

| Tabel | Inhoud |
|---|---|
| `photos` | Foto's: bestandssleutel, afmetingen, formaten (JSON), jaartal, kleur of zwart-wit, uitgelicht, print beschikbaar. Sinds migratie 005 ook `sha256`, `original_filename`, `original_width`, `original_height`, `original_bytes` en `archived_at` (leeg voor bestaande foto's, zie `docs/MEDIA.md`) |
| `photo_translations` | Titel, omschrijving, locatie, alt-tekst per taal |
| `categories`, `category_translations` | Categorieën met titel, slug en SEO-velden per taal |
| `projects`, `project_translations` | Projecten en series, met titel, slug, locatie en SEO-velden per taal |
| `photo_category`, `photo_project` | Veel-op-veel koppelingen met volgorde |
| `pages`, `page_translations` | Paginateksten en SEO per taal |
| `page_content`, `page_items`, `page_item_translations`, `page_item_slug_aliases` | Paginavelden en diensten (migratie 003 en 004, zie `docs/CONTENT.md` en `docs/CMS.md`). Diensten: `is_visible` gepubliceerd, `is_featured` homepage, `archived_at` gearchiveerd. `media_id` in `page_content` en `page_items` is nog ongebruikt en heeft bewust geen foreign key (zie `docs/MEDIA.md`) |
| `settings` | Instellingen (sleutel en waarde) |
| `redirects` | Redirects van oude URL's |
| `users` | Beheerders (wachtwoord als hash) |
| `login_attempts` | Voor het beperken van inlogpogingen |
| `schema_migrations` | Uitgevoerde migraties |

Slugs van vaste pagina's (Home, Portfolio, Over Hans, ...) staan niet in de database maar in `config/routes.php`.
