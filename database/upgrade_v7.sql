-- MoneyMentor v7 database upgrade: stock-photo credits and AI drafts on articles.
-- The API also does this by itself on the first request after updating; this file is for running it by hand
-- (phpMyAdmin → SQL tab). MariaDB/TiDB syntax; on MySQL 8 remove "IF NOT EXISTS" from the ALTER lines.
ALTER TABLE articles ADD COLUMN IF NOT EXISTS image_credit VARCHAR(160) NULL;
ALTER TABLE articles ADD COLUMN IF NOT EXISTS image_credit_url VARCHAR(300) NULL;
ALTER TABLE articles ADD COLUMN IF NOT EXISTS image_source_url VARCHAR(300) NULL;
ALTER TABLE articles ADD COLUMN IF NOT EXISTS ai_generated TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE articles ADD COLUMN IF NOT EXISTS review_notes TEXT NULL;
CREATE TABLE IF NOT EXISTS app_meta (name VARCHAR(40) PRIMARY KEY, value VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
REPLACE INTO app_meta (name, value) VALUES ('schema_version', '7');
