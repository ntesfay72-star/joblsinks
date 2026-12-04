-- Job Seeker v2 upgrade. Run ONCE against a v1 database:
--   mysql -u root -p job_seeker < api/migrations/002_v2_upgrade.sql
-- Back up first (v1 data is migrated in place).
USE job_seeker;

ALTER TABLE users
  MODIFY role ENUM('seeker','employer','admin','superadmin') NOT NULL DEFAULT 'seeker',
  ADD COLUMN suspended TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN last_login DATETIME NULL,
  ADD COLUMN failed_logins TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN locked_until DATETIME NULL,
  ADD COLUMN company_name VARCHAR(150) NULL,
  ADD COLUMN company_description TEXT NULL,
  ADD COLUMN website VARCHAR(255) NULL,
  ADD COLUMN totp_secret VARCHAR(64) NULL,
  ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN email_digest TINYINT(1) NOT NULL DEFAULT 1;

-- Existing jobs keep their current status ('active'/'closed'); new jobs default to 'pending' (moderation).
ALTER TABLE jobs
  MODIFY status ENUM('pending','approved','rejected','active','closed','draft') NOT NULL DEFAULT 'pending',
  ADD COLUMN views INT UNSIGNED NOT NULL DEFAULT 0,
  ADD INDEX idx_jobs_category_status (category_id, status);
-- (jobs(status, created_at) already exists from v1 as idx_jobs_status_created)

ALTER TABLE applications ADD INDEX idx_app_user_status (user_id, status);
ALTER TABLE saved_jobs ADD INDEX idx_saved_user (user_id);

-- ---------------------------------------------------------------
-- v2 tables
-- ---------------------------------------------------------------
CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id INT UNSIGNED NULL,
  action VARCHAR(80) NOT NULL,
  target_type VARCHAR(40) NULL,
  target_id INT UNSIGNED NULL,
  meta JSON NULL,
  ip VARCHAR(64) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_audit_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_audit_admin_created (admin_id, created_at),
  INDEX idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE site_settings (
  setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
  setting_value TEXT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE job_views (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  ip VARCHAR(64) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_jv_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_jv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_jv_job_created (job_id, created_at),
  INDEX idx_jv_user_created (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  data JSON NULL,
  read_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notif_user (user_id, read_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE job_reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  reason ENUM('spam','scam','inappropriate','duplicate','other') NOT NULL DEFAULT 'other',
  details TEXT NULL,
  status ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_report (job_id, user_id),
  CONSTRAINT fk_rep_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_rep_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_rep_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE feedback (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  email VARCHAR(190) NULL,
  rating TINYINT UNSIGNED NULL,
  message TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_fb_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_fb_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE application_history (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  application_id INT UNSIGNED NOT NULL,
  status ENUM('pending','reviewed','accepted','rejected') NOT NULL,
  changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ah_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE,
  INDEX idx_ah_app (application_id, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed the status history of existing applications with their current status
INSERT INTO application_history (application_id, status, changed_at)
SELECT id, status, applied_at FROM applications;

INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES
 ('site_name','JobSeeker'),('currency','USD'),('etb_rate','120'),
 ('max_resume_mb','5'),('max_jobs_per_employer','50'),('auto_approve','0');

-- Super admin: superadmin@demo.com / SuperAdmin@123  (CHANGE THIS PASSWORD AFTER FIRST LOGIN)
INSERT INTO users (name, email, password, role)
VALUES ('Super Admin','superadmin@demo.com','$2y$10$NzRxO8/efIwARvOUeuGNJOnsn39NU1NJyCjSG4uc6nRD4CpsPTr22','superadmin')
ON DUPLICATE KEY UPDATE role='superadmin';
