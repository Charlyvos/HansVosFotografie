-- Mijlpaal 2a: paginainhoud in de database. Werkt op SQLite en MySQL (zie docs/DATABASE.md).
--
-- pages / page_translations bestaan al (migratie 001) en worden uitgebreid.
-- page_content bewaart de bewerkbare velden per pagina en taal; page_items bewaart herhaalde onderdelen
-- (nu: de zes diensten). media_id is bewust nog leeg en zonder verwijzing: de mediabibliotheek volgt later.

ALTER TABLE pages ADD COLUMN page_type VARCHAR(40) NOT NULL DEFAULT 'standard';
ALTER TABLE pages ADD COLUMN is_system TINYINT NOT NULL DEFAULT 0;
ALTER TABLE pages ADD COLUMN sort_order INT NOT NULL DEFAULT 0;

ALTER TABLE page_translations ADD COLUMN slug VARCHAR(190) NULL;
ALTER TABLE page_translations ADD COLUMN is_published TINYINT NOT NULL DEFAULT 1;

CREATE TABLE page_content (
    id {{PK}},
    page_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    field_key VARCHAR(120) NOT NULL,
    field_type VARCHAR(20) NOT NULL DEFAULT 'text',
    field_value TEXT NULL,
    media_id {{FK}} NULL,
    origin VARCHAR(10) NOT NULL DEFAULT 'seed',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (page_id, lang, field_key),
    FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE CASCADE
){{ENGINE}};

CREATE TABLE page_items (
    id {{PK}},
    page_id {{FK}} NOT NULL,
    item_group VARCHAR(40) NOT NULL,
    item_key VARCHAR(60) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_visible TINYINT NOT NULL DEFAULT 1,
    media_id {{FK}} NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (page_id, item_group, item_key),
    FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE CASCADE
){{ENGINE}};

CREATE INDEX idx_page_items_order ON page_items (page_id, item_group, sort_order);

CREATE TABLE page_item_translations (
    item_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    slug VARCHAR(190) NULL,
    title VARCHAR(255) NULL,
    body TEXT NULL,
    origin VARCHAR(10) NOT NULL DEFAULT 'seed',
    PRIMARY KEY (item_id, lang),
    FOREIGN KEY (item_id) REFERENCES page_items (id) ON DELETE CASCADE
){{ENGINE}};
