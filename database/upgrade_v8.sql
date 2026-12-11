-- MoneyMentor v8 database upgrade: fair view counting (one view per visitor per article per day)
-- and a token version on each account (password changes sign out other devices reliably).
-- MariaDB/TiDB syntax; on MySQL 8 remove "IF NOT EXISTS" from the ALTER line.
ALTER TABLE users ADD COLUMN IF NOT EXISTS token_version INT UNSIGNED NOT NULL DEFAULT 0;
-- The API also does this by itself on the first request after updating; this file is for running it by hand.
CREATE TABLE IF NOT EXISTS article_views (
  article_id INT UNSIGNED NOT NULL,
  visitor CHAR(32) NOT NULL,
  day DATE NOT NULL,
  PRIMARY KEY (article_id, visitor, day),
  KEY idx_article_views_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS app_meta (name VARCHAR(40) PRIMARY KEY, value VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
REPLACE INTO app_meta (name, value) VALUES ('schema_version', '8');
