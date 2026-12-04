-- New job posts default to direct WhatsApp contact. Existing job choices are preserved.
ALTER TABLE jobs
  MODIFY COLUMN contact_method ENUM('apply','whatsapp','both') NOT NULL DEFAULT 'whatsapp';
