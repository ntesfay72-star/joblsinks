-- JOB LINKS: enforce WhatsApp as the only job contact method.
-- Existing jobs are normalized before narrowing the enum.
UPDATE jobs SET contact_method = 'whatsapp';
ALTER TABLE jobs
  MODIFY COLUMN contact_method ENUM('whatsapp') NOT NULL DEFAULT 'whatsapp';
