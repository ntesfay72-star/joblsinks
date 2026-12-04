# WhatsApp-only job contact

- Removed the employer contact-method selector; the posting/edit form now asks only for a required WhatsApp number.
- Job cards show a direct WhatsApp chat button for active, non-expired vacancies with a valid number.
- Job details use the same direct employer WhatsApp action and no longer offer in-system applications or CV uploads.
- Employer job management no longer links to the legacy applicant board.
- Job API validation fixes the contact method to WhatsApp and requires a valid number on create/update.
- Removed the public job-application submission route. Existing application records are retained; no data is deleted.
- Added migration 008 to normalize existing contact methods and narrow the database enum to WhatsApp only.

## Deployment

Run `api/migrations/008_whatsapp_only_contact.sql` once against the production database after backing it up, then upload the updated files.
