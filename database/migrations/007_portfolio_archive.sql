-- Portfolio-items archiveren, los van archiveren in de mediabibliotheek (archived_at). Werkt op SQLite en MySQL.
-- Alleen een nieuwe, lege kolom en een index: alle bestaande foto's blijven actief in het portfolio.

ALTER TABLE photos ADD COLUMN portfolio_archived_at DATETIME NULL;

CREATE INDEX idx_photos_portfolio_archived ON photos (portfolio_archived_at);
