-- MoneyMentor v9 database upgrade: real logout (revoked tokens).
-- The API also does this by itself on the first request after updating; this file is for running it by hand.
CREATE TABLE IF NOT EXISTS revoked_tokens (
  jti CHAR(32) PRIMARY KEY,
  expires_at DATETIME NOT NULL,
  KEY idx_revoked_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
REPLACE INTO app_meta (name, value) VALUES ('schema_version', '9');
