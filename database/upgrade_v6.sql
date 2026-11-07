-- MoneyMentor v6 database upgrade
-- Run once on an existing MoneyMentor database (phpMyAdmin → SQL tab, or the mysql command line).
-- Safe to run more than once. Written for XAMPP's MariaDB ("ADD COLUMN IF NOT EXISTS"
-- is MariaDB/TiDB syntax; on MySQL 8 remove "IF NOT EXISTS" from the ALTER lines).

-- ===== New columns on existing tables =====
ALTER TABLE users ADD COLUMN IF NOT EXISTS password_changed_at DATETIME NULL;
ALTER TABLE contact_messages ADD COLUMN IF NOT EXISTS reply TEXT NULL;
ALTER TABLE contact_messages ADD COLUMN IF NOT EXISTS replied_at DATETIME NULL;
ALTER TABLE scam_alerts ADD COLUMN IF NOT EXISTS summary_pcm TEXT NULL;
ALTER TABLE scam_alerts ADD COLUMN IF NOT EXISTS emailed_at DATETIME NULL;

-- ===== Password reset links (token stored hashed, valid 1 hour) =====
CREATE TABLE IF NOT EXISTS password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_resets_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Scams reported by visitors (reviewed by admins, can become alerts) =====
CREATE TABLE IF NOT EXISTS scam_reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL DEFAULT '',
  channel VARCHAR(20) NOT NULL,             -- call, sms, whatsapp, email, social, website, in_person, other
  scammer_contact VARCHAR(190) NOT NULL DEFAULT '',  -- number, account, link or handle they used
  description TEXT NOT NULL,
  lost_money TINYINT(1) NOT NULL DEFAULT 0,
  amount_lost DECIMAL(14,2) NULL,
  status ENUM('new', 'reviewed', 'published', 'rejected') NOT NULL DEFAULT 'new',
  alert_id INT UNSIGNED NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_reports_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Who to call: bank fraud lines and agencies (managed by admins) =====
CREATE TABLE IF NOT EXISTS help_contacts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  kind ENUM('bank', 'agency') NOT NULL DEFAULT 'bank',
  ussd VARCHAR(40) NOT NULL DEFAULT '',     -- code to block the account, e.g. *123*911#
  phone VARCHAR(120) NOT NULL DEFAULT '',
  url VARCHAR(300) NOT NULL DEFAULT '',
  note VARCHAR(300) NOT NULL DEFAULT '',
  sort_order INT NOT NULL DEFAULT 0,
  status ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_help_status (status, kind, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Expense tracking (actual spending, compared with the budget plan) =====
CREATE TABLE IF NOT EXISTS expenses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  category VARCHAR(80) NOT NULL,
  type ENUM('need', 'want', 'saving') NOT NULL DEFAULT 'need',
  note VARCHAR(200) NOT NULL DEFAULT '',
  spent_on DATE NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_expenses_user (user_id, spent_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Ask an expert (answered by admins; good answers become a public FAQ) =====
CREATE TABLE IF NOT EXISTS questions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  topic VARCHAR(30) NOT NULL DEFAULT 'other',
  question TEXT NOT NULL,
  answer TEXT NULL,
  status ENUM('pending', 'answered') NOT NULL DEFAULT 'pending',
  is_public TINYINT(1) NOT NULL DEFAULT 0,
  answered_by INT UNSIGNED NULL,
  answered_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_questions_user (user_id),
  INDEX idx_questions_status (status, is_public)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Optional YouTube video for a lesson =====
CREATE TABLE IF NOT EXISTS lesson_videos (
  module_id VARCHAR(40) NOT NULL,
  lesson_id VARCHAR(60) NOT NULL,
  youtube_id VARCHAR(20) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_id, lesson_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Tells the API this database is already on version 6 (skips its automatic upgrade) =====
CREATE TABLE IF NOT EXISTS app_meta (
  name VARCHAR(40) PRIMARY KEY,
  value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
REPLACE INTO app_meta (name, value) VALUES ('schema_version', '6');

-- ===== Starter help contacts (only if the table is empty) =====
-- Agencies are published. Bank codes are drafts: confirm each with the bank, then publish in Admin → Help contacts.
INSERT INTO help_contacts (name, kind, ussd, url, note, sort_order, status)
SELECT * FROM (
  SELECT 'NPF National Cybercrime Centre (NPF-NCCC)' AS name, 'agency' AS kind, '' AS ussd, 'https://nccc.npf.gov.ng/' AS url, 'Report online fraud and cybercrime to the Nigeria Police Force.' AS note, 10 AS sort_order, 'published' AS status
  UNION ALL SELECT 'Economic and Financial Crimes Commission (EFCC)', 'agency', '', 'https://www.efcc.gov.ng/', 'Report financial fraud, Ponzi schemes and advance-fee scams.', 20, 'published'
  UNION ALL SELECT 'FCCPC: approved digital lenders', 'agency', '', 'https://fccpc.gov.ng/registration-of-digital-money-lenders/approvals-of-dmls/', 'Check a loan app before you borrow, and report harassment by lenders.', 30, 'published'
  UNION ALL SELECT 'Securities and Exchange Commission (SEC) Nigeria', 'agency', '', 'https://sec.gov.ng/', 'Check whether an investment scheme is registered and read SEC warnings.', 40, 'published'
  UNION ALL SELECT 'Central Bank of Nigeria (CBN): consumer protection', 'agency', '', 'https://www.cbn.gov.ng/', 'Escalate a complaint if your bank does not resolve it.', 50, 'published'
  UNION ALL SELECT 'Access Bank', 'bank', '*901*911#', '', '', 10, 'draft'
  UNION ALL SELECT 'Ecobank', 'bank', '*326*911#', '', '', 20, 'draft'
  UNION ALL SELECT 'Fidelity Bank', 'bank', '*770*911#', '', '', 30, 'draft'
  UNION ALL SELECT 'First Bank', 'bank', '*894*911#', '', '', 40, 'draft'
  UNION ALL SELECT 'FCMB', 'bank', '*329*911#', '', '', 50, 'draft'
  UNION ALL SELECT 'GTBank', 'bank', '*737*51*74#', '', '', 60, 'draft'
  UNION ALL SELECT 'Polaris Bank', 'bank', '*833*911#', '', '', 70, 'draft'
  UNION ALL SELECT 'Sterling Bank', 'bank', '*822*911#', '', '', 80, 'draft'
  UNION ALL SELECT 'UBA', 'bank', '*919*9#', '', '', 90, 'draft'
  UNION ALL SELECT 'Union Bank', 'bank', '*826*6#', '', '', 100, 'draft'
  UNION ALL SELECT 'Wema Bank', 'bank', '*945*911#', '', '', 110, 'draft'
  UNION ALL SELECT 'Zenith Bank', 'bank', '*966*911#', '', '', 120, 'draft'
) seed
WHERE NOT EXISTS (SELECT 1 FROM help_contacts);
