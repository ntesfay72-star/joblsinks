# JobLink updates — 2026-12-02

- Expanded job matching to combine the seeker's saved skills with meaningful terms from their profile bio/description. Recommendation results are ranked by match score and include a match explanation.
- Instant and scheduled job-match email alerts now evaluate both skills and profile description, with existing verified-email, notification preference, match-threshold, and deduplication checks retained.
- Removed the development reset-link display from the forgot-password page and stopped returning `dev_reset_link` from the API. Reset links are delivered only through the configured email pipeline; the UI retains a generic confirmation message.

## Deployment note

Configure production `APP_URL` and SMTP/email delivery in the server environment. Configure the existing daily/weekly digest cron jobs (`api/cron/weekly_digest.php daily` and `api/cron/weekly_digest.php weekly`) if seekers should receive scheduled summaries. Instant alerts are triggered when a job is published/activated through the app's event pipeline.
