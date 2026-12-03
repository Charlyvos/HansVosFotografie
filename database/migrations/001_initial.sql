-- Eerste databaseschema. Werkt op SQLite en MySQL (zie app/Core/Migrator.php voor de plaatshouders).
-- Regels: geen MySQL-gereserveerde woorden als kolomnaam, VARCHAR voor alles met een UNIQUE-index.

CREATE TABLE users (
    id {{PK}},
    username VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(150) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME NULL,
    UNIQUE (username)
){{ENGINE}};

CREATE TABLE photos (
    id {{PK}},
    file_key VARCHAR(120) NOT NULL,
    width INT NULL,
    height INT NULL,
    variants TEXT NULL,
    photo_year SMALLINT NULL,
    colour_mode VARCHAR(10) NULL,
    is_featured TINYINT NOT NULL DEFAULT 0,
    featured_sort INT NOT NULL DEFAULT 0,
    print_available TINYINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (file_key)
){{ENGINE}};

CREATE INDEX idx_photos_featured ON photos (is_featured, featured_sort);

CREATE TABLE photo_translations (
    photo_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    title VARCHAR(255) NULL,
    description TEXT NULL,
    location VARCHAR(255) NULL,
    alt_text VARCHAR(500) NULL,
    PRIMARY KEY (photo_id, lang),
    FOREIGN KEY (photo_id) REFERENCES photos (id) ON DELETE CASCADE
){{ENGINE}};

CREATE TABLE categories (
    id {{PK}},
    sort_order INT NOT NULL DEFAULT 0,
    is_visible TINYINT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
){{ENGINE}};

CREATE TABLE category_translations (
    category_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(190) NOT NULL,
    description TEXT NULL,
    seo_title VARCHAR(255) NULL,
    seo_description VARCHAR(500) NULL,
    PRIMARY KEY (category_id, lang),
    UNIQUE (lang, slug),
    FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE CASCADE
){{ENGINE}};

CREATE TABLE projects (
    id {{PK}},
    sort_order INT NOT NULL DEFAULT 0,
    is_visible TINYINT NOT NULL DEFAULT 1,
    project_year SMALLINT NULL,
    cover_photo_id {{FK}} NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cover_photo_id) REFERENCES photos (id) ON DELETE SET NULL
){{ENGINE}};

CREATE TABLE project_translations (
    project_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(190) NOT NULL,
    description TEXT NULL,
    location VARCHAR(255) NULL,
    seo_title VARCHAR(255) NULL,
    seo_description VARCHAR(500) NULL,
    PRIMARY KEY (project_id, lang),
    UNIQUE (lang, slug),
    FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
){{ENGINE}};

CREATE TABLE photo_category (
    photo_id {{FK}} NOT NULL,
    category_id {{FK}} NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (photo_id, category_id),
    FOREIGN KEY (photo_id) REFERENCES photos (id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE CASCADE
){{ENGINE}};

CREATE INDEX idx_photo_category_order ON photo_category (category_id, sort_order);

CREATE TABLE photo_project (
    photo_id {{FK}} NOT NULL,
    project_id {{FK}} NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (photo_id, project_id),
    FOREIGN KEY (photo_id) REFERENCES photos (id) ON DELETE CASCADE,
    FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
){{ENGINE}};

CREATE INDEX idx_photo_project_order ON photo_project (project_id, sort_order);

CREATE TABLE pages (
    id {{PK}},
    page_key VARCHAR(60) NOT NULL,
    is_published TINYINT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (page_key)
){{ENGINE}};

CREATE TABLE page_translations (
    page_id {{FK}} NOT NULL,
    lang CHAR(2) NOT NULL,
    title VARCHAR(255) NOT NULL,
    body TEXT NULL,
    seo_title VARCHAR(255) NULL,
    seo_description VARCHAR(500) NULL,
    og_photo_id {{FK}} NULL,
    PRIMARY KEY (page_id, lang),
    FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE CASCADE,
    FOREIGN KEY (og_photo_id) REFERENCES photos (id) ON DELETE SET NULL
){{ENGINE}};

CREATE TABLE settings (
    setting_key VARCHAR(120) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
){{ENGINE}};

CREATE TABLE redirects (
    id {{PK}},
    old_path VARCHAR(190) NOT NULL,
    new_path VARCHAR(255) NOT NULL,
    status_code SMALLINT NOT NULL DEFAULT 301,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (old_path)
){{ENGINE}};

CREATE TABLE login_attempts (
    id {{PK}},
    scope VARCHAR(30) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
){{ENGINE}};

CREATE INDEX idx_login_attempts_lookup ON login_attempts (scope, ip_hash, attempted_at);
