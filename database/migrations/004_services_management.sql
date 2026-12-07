-- Mijlpaal 2c: dynamisch dienstenbeheer. Werkt op SQLite en MySQL (zie docs/DATABASE.md).
--
-- Een dienst is een rij in page_items (pagina 'services', groep 'services'). Bestaande rijen, vertalingen,
-- ankers en database-identiteiten blijven ongewijzigd.
--   page_items.is_visible    blijft de publicatiestatus (1 = gepubliceerd)
--   page_items.is_featured   de dienst staat op de homepage
--   page_items.archived_at   gearchiveerd: niet publiek, er wordt niets verwijderd
--   page_item_slug_aliases   oude ankers van een dienst, zodat bestaande links blijven werken
-- De eerste vier bestaande diensten blijven uitgelicht, zoals de homepage nu is.

ALTER TABLE page_items ADD COLUMN is_featured TINYINT NOT NULL DEFAULT 0;
ALTER TABLE page_items ADD COLUMN archived_at DATETIME NULL;

UPDATE page_items SET is_featured = 1 WHERE item_group = 'services' AND item_key IN ('architecture', 'corporate', 'construction', 'drone');

CREATE TABLE page_item_slug_aliases (
    id {{PK}},
    item_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    slug VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (item_id, lang, slug),
    FOREIGN KEY (item_id) REFERENCES page_items (id) ON DELETE CASCADE
){{ENGINE}};

CREATE INDEX idx_page_item_aliases_lookup ON page_item_slug_aliases (lang, slug);
