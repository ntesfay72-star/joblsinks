-- JobSeeker v3 upgrade: Gmail SMTP queue, multi-currency, admin tooling.
-- Run once on a v2 database:  mysql -u root -p job_seeker < api/migrations/004_smtp_currency_responsive.sql
-- (Fresh installs get this automatically: it is appended to database.sql.)

-- ---------- users ----------
ALTER TABLE users
  ADD COLUMN locale ENUM('en','am','ti') NOT NULL DEFAULT 'en' AFTER role,
  ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER email,
  ADD COLUMN email_bounced TINYINT(1) NOT NULL DEFAULT 0 AFTER email_verified,
  ADD COLUMN pending_email VARCHAR(190) NULL AFTER email_bounced,
  ADD COLUMN preferred_currency CHAR(3) NULL,
  ADD COLUMN notify_prefs JSON NULL,
  ADD COLUMN digest_frequency ENUM('instant','daily','weekly','off') NOT NULL DEFAULT 'weekly',
  ADD COLUMN profile_reminded_at DATETIME NULL,
  ADD INDEX idx_users_created (created_at);

-- Everyone who registered before v3 is treated as verified (they could not receive a link).
UPDATE users SET email_verified = 1;
UPDATE users SET digest_frequency = IF(email_digest = 1, 'weekly', 'off');

-- ---------- tokens / devices ----------
CREATE TABLE email_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  type ENUM('verify','change_email') NOT NULL,
  email VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_et_hash (token_hash),
  INDEX idx_et_user (user_id, type),
  CONSTRAINT fk_et_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE known_devices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  device_hash CHAR(64) NOT NULL,
  ip VARCHAR(64) NULL,
  user_agent VARCHAR(255) NULL,
  first_seen TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_kd (user_id, device_hash),
  CONSTRAINT fk_kd_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- email queue + log ----------
CREATE TABLE email_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  to_email VARCHAR(190) NOT NULL,
  template VARCHAR(60) NOT NULL,
  locale CHAR(2) NOT NULL DEFAULT 'en',
  payload JSON NULL,
  subject VARCHAR(255) NULL,
  status ENUM('pending','processing','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error TEXT NULL,
  dedupe_key VARCHAR(120) NULL,
  scheduled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_eq_dedupe (dedupe_key),
  INDEX idx_eq_pick (status, scheduled_at),
  INDEX idx_eq_user (user_id, sent_at),
  INDEX idx_eq_sent (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE email_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  queue_id BIGINT UNSIGNED NULL,
  to_email VARCHAR(190) NOT NULL,
  template VARCHAR(60) NOT NULL,
  status ENUM('sent','retry','failed','bounced') NOT NULL,
  error TEXT NULL,
  smtp_response VARCHAR(500) NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_el_created (created_at, status),
  INDEX idx_el_queue (queue_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- ops tables ----------
CREATE TABLE error_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level VARCHAR(20) NOT NULL DEFAULT 'error',
  message TEXT NOT NULL,
  context TEXT NULL,
  url VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_err_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE cron_runs (
  name VARCHAR(60) NOT NULL PRIMARY KEY,
  last_run_at DATETIME NOT NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'ok',
  message VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE job_matches (
  job_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  score TINYINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (job_id, user_id),
  CONSTRAINT fk_jm_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_jm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- jobs / applications / donations ----------
ALTER TABLE jobs
  ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'USD' AFTER salary_max,
  ADD COLUMN rejection_reason VARCHAR(500) NULL,
  ADD COLUMN expiring_notified TINYINT(1) NOT NULL DEFAULT 0,
  ADD INDEX idx_jobs_currency (currency);

ALTER TABLE applications MODIFY status ENUM('pending','reviewed','accepted','rejected','withdrawn') NOT NULL DEFAULT 'pending';
ALTER TABLE application_history MODIFY status ENUM('pending','reviewed','accepted','rejected','withdrawn') NOT NULL;

UPDATE donations SET currency = UPPER(currency);
ALTER TABLE donations
  MODIFY currency CHAR(3) NOT NULL DEFAULT 'USD',
  MODIFY status ENUM('pending','paid','failed','refunded') NOT NULL DEFAULT 'pending',
  ADD COLUMN payment_intent VARCHAR(255) NULL,
  ADD COLUMN refund_id VARCHAR(255) NULL,
  ADD COLUMN refunded_at DATETIME NULL;

-- ---------- currencies ----------
-- exchange_rate_to_usd = how many units of this currency equal 1 USD (USD = 1, ETB = 130 ...).
CREATE TABLE currencies (
  code CHAR(3) NOT NULL PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  symbol VARCHAR(8) NOT NULL,
  decimal_places TINYINT NOT NULL DEFAULT 2,
  exchange_rate_to_usd DECIMAL(18,8) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  position TINYINT NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE currency_history (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  code CHAR(3) NOT NULL,
  rate DECIMAL(18,8) NOT NULL,
  source VARCHAR(30) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_code_date (code, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO currencies (code, name, symbol, decimal_places, exchange_rate_to_usd, is_active, is_default, position) VALUES
 ('USD','US Dollar','$',2,1,1,1,0),
 ('ETB','Ethiopian Birr','Br',2,130,1,0,1),
 ('EUR','Euro','€',2,0.92,1,0,2),
 ('GBP','British Pound','£',2,0.79,1,0,3),
 ('AED','UAE Dirham','AED',2,3.6725,1,0,4);
INSERT INTO currency_history (code, rate, source)
  SELECT code, exchange_rate_to_usd, 'manual' FROM currencies;

-- ---------- settings ----------
INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES
 ('logo_url',''),('favicon_url',''),('support_email','support@example.com'),('support_phone',''),
 ('default_language','en'),('default_currency','USD'),('donation_currency','USD'),('donation_amounts','3,5,10'),
 ('allowed_file_types','pdf,doc,docx'),
 ('enable_recommendations','1'),('enable_weekly_digest','1'),('allow_employer_registration','1'),('maintenance_mode','0'),
 ('email_per_user_hour','10'),('email_daily_limit','500'),
 ('require_email_verification','1'),('match_threshold','70');
