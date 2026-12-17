-- Alleen voor de MySQL-productiedatabase zonder SSH: eenmalig uitvoeren in phpMyAdmin (tab SQL), na een back-up.
-- Niet nodig als je php scripts/migrate.php kunt draaien.

ALTER TABLE photos ADD COLUMN portfolio_archived_at DATETIME NULL;

CREATE INDEX idx_photos_portfolio_archived ON photos (portfolio_archived_at);

INSERT INTO schema_migrations (version) VALUES ('007_portfolio_archive');
