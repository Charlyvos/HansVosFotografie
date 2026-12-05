-- Mijlpaal 1 van het CMS: beheerders uitbreiden en een logboek voor beheeracties.
-- Werkt op SQLite en MySQL (zie docs/DATABASE.md voor de regels).

ALTER TABLE users ADD COLUMN is_active TINYINT NOT NULL DEFAULT 1;
ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL;

CREATE TABLE admin_log (
    id {{PK}},
    user_id {{FK}} NULL,
    event VARCHAR(40) NOT NULL,
    detail VARCHAR(255) NULL,
    ip_hash CHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
){{ENGINE}};

CREATE INDEX idx_admin_log_created ON admin_log (created_at);
