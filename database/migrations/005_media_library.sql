-- Mijlpaal 3a: fundament voor de mediabibliotheek. Werkt op SQLite en MySQL (zie docs/DATABASE.md).
--
-- De tabel photos blijft de enige bron. Er komt geen tweede mediasysteem.
-- Alleen nieuwe, lege kolommen en gewone indexen: bestaande rijen, file_key-waarden, formaten (variants)
-- en afbeeldings-URL's blijven ongewijzigd. Bestaande foto's krijgen geen verzonnen metadata: de nieuwe kolommen
-- blijven voor hen leeg (NULL) tot de echte waarden bekend zijn.
--   sha256              SHA-256 van het oorspronkelijke bestand (alleen voor nieuw geimporteerde foto's)
--   original_filename   bestandsnaam van het origineel
--   original_width/height   pixelafmetingen van het origineel zoals in het bestand opgeslagen (voor EXIF-draaiing)
--   original_bytes      bestandsgrootte van het origineel in bytes
--   archived_at         gearchiveerd (leeg = actief). Wordt nog niet door de publieke site gebruikt.
-- Bewust GEEN unieke index op sha256: eerst moeten de gevolgen voor bestaande gegevens bekend zijn.

ALTER TABLE photos ADD COLUMN sha256 CHAR(64) NULL;
ALTER TABLE photos ADD COLUMN original_filename VARCHAR(255) NULL;
ALTER TABLE photos ADD COLUMN original_width INT NULL;
ALTER TABLE photos ADD COLUMN original_height INT NULL;
ALTER TABLE photos ADD COLUMN original_bytes BIGINT NULL;
ALTER TABLE photos ADD COLUMN archived_at DATETIME NULL;

CREATE INDEX idx_photos_sha256 ON photos (sha256);
CREATE INDEX idx_photos_archived ON photos (archived_at);
