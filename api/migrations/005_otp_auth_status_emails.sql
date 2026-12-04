-- JobSeeker v4: email OTP signup verification and reliable application status emails.
-- Back up the database first, then run once:
-- mysql -u root -p job_seeker < api/migrations/005_otp_auth_status_emails.sql

ALTER TABLE email_tokens
  MODIFY type ENUM('verify','change_email','signup_otp') NOT NULL,
  ADD COLUMN attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER expires_at;

-- Existing accounts remain verified; only newly registered accounts must complete OTP verification.
UPDATE users SET email_verified = 1 WHERE email_verified IS NULL;
