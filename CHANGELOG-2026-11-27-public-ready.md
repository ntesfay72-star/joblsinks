# JobSeeker public usability update — 2026-11-27

## Added
- Per-job employer contact choice: CV application, WhatsApp direct contact, or both.
- Optional employer WhatsApp number, validated on the server and normalized to an international digits-only number.
- Public WhatsApp contact action on job detail pages; WhatsApp-only posts no longer require a seeker to create an account or upload a CV to initiate contact.
- Gmail inbox confirmation guide with numbered steps and an Open Gmail button.
- Short three-step home-page guide for first-time and low-literacy users.
- Migration `api/migrations/006_whatsapp_direct_contact.sql` for existing databases.

## Deployment
- Back up the database and files first.
- Existing database: run migration 006 once.
- Fresh database: use the updated `database.sql`.
- Upload the updated archive contents while preserving `.env`, existing uploaded files, and storage data.
- Clear browser and service-worker caches after deployment.

## Validation status
- This archive contains source changes only.
- No live database migration, SMTP delivery, hosting deployment, security penetration test, or real-device test was performed.
