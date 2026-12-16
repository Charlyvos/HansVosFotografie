-- Ronde 2: boeken, publicaties, prijzen en exposities beheerbaar maken. Werkt op SQLite en MySQL (zie docs/DATABASE.md).
--
-- Deze items zijn rijen in de bestaande tabellen page_items (pagina 'about', groep books, publications, awards of
-- exhibitions) met titel en toelichting per taal in page_item_translations. Het enige wat daar nog ontbrak is het jaar:
--   page_items.item_year   jaar of periode als korte tekst (bijvoorbeeld 2019 of 2018-2020); leeg mag
-- Alleen een nieuwe, lege, optionele kolom: bestaande rijen (de diensten) en alle andere gegevens blijven ongewijzigd.
-- De homepagefoto's, contactgegevens en mediacategorieen hebben geen databasewijziging nodig (tabel settings en de
-- bestaande tabellen categories, category_translations en photo_category).

ALTER TABLE page_items ADD COLUMN item_year VARCHAR(20) NULL;
