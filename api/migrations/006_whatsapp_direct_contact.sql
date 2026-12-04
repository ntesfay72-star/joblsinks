-- JobSeeker 2026-11-27: optional employer WhatsApp contact on job posts.
-- Run once against an existing JobSeeker database.
ALTER TABLE jobs
  ADD COLUMN contact_method ENUM('apply','whatsapp','both') NOT NULL DEFAULT 'apply' AFTER deadline,
  ADD COLUMN whatsapp_number VARCHAR(20) NULL AFTER contact_method;
