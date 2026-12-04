# JobLink / JobSeeker — job board with PHP API

## Render deployment

For the Docker-based Render free-plan setup, follow [`RENDER_FREE_DEPLOY.md`](RENDER_FREE_DEPLOY.md). The repository includes a `Dockerfile`, `render.yaml`, Apache configuration, and a lightweight health endpoint. Render's free filesystem is ephemeral, so use external object storage for durable uploads and an external MySQL provider for the database.



Vanilla HTML/CSS/ES-module JS frontend · PHP 8 + MySQL 8 REST API · JWT · EN / አማርኛ / ትግርኛ · light/dark · Stripe "Buy me a coffee".

> **Status honesty (v3):** v3 was statically checked (`php -l`, `node --check`, import/export and locale-key cross-checks) and the responsive filters/tabs/sheets were exercised in headless Chromium at 375/390/768/1024/1440 px against a *mock* API. **Not run against a live MySQL, Gmail SMTP, Stripe (incl. refunds / extra currencies), ip-api.com, cron, or real phones/tablets.** The Amharic/Tigrinya strings (UI and emails) are machine-written and need native review. Run the tables at the end of this file before going live.

> **Status honesty (v2):** this build was written and statically checked (`php -l`, `node --check`, locale-key parity, import/export cross-check, route smoke test without a DB). It was **not** run end-to-end against a live MySQL, Stripe, SMTP, `mysqldump`, a TOTP app, a CDN, or a real browser. Run the QA checklist below before going live.

## v4 security and notifications

- New seeker/employer signups require a six-digit email OTP before a session is issued. Codes are stored as SHA-256 hashes, expire after 10 minutes, allow at most five attempts, and can be resent after a 60-second cooldown.
- Passwords require at least 8 characters with uppercase, lowercase and a number. Unverified accounts cannot log in or apply.
- Application status emails are sent for the initial `pending` state and every actual transition to `reviewed`, `accepted`, or `rejected`. Decision emails are transactional and are not disabled by application-newsletter preferences.
- Existing admin TOTP two-factor authentication and email/password login remain available. SMS OTP/social identity providers are not configured in this package and require provider credentials/integration.

### Upgrade v3 → v4
1. Back up your database and uploaded files.
2. Run `mysql -u root -p job_seeker < api/migrations/005_otp_auth_status_emails.sql`.
3. Upload the updated project files and merge any environment settings from `.env.example` (no new secrets are required for email OTP).
4. Configure SMTP in `.env` and run the email worker cron shown below. For local testing, `MAIL_DRIVER=log` and `MAIL_SYNC=1` write outgoing OTP/status messages to `storage/mail.log`.
5. Clear browser/service-worker caches or reload once after deployment; the static cache version was bumped.

Fresh installs use the updated `database.sql` and do not need migration 005.

## Employer WhatsApp contact preference

- New job posts default to **Contact me directly on WhatsApp**. The employer must enter a WhatsApp number with country code before publishing.
- For each job, the employer can switch to **Apply here and send a CV through JobSeeker** or **Show both WhatsApp and CV application**.
- Existing job preferences are preserved; the database migration changes only the default for newly inserted jobs.
- Upgrade an existing database with `mysql -u root -p jobseeker < api/migrations/007_whatsapp_default_contact.sql`.

## Layout
```
public/        web root (HTML, assets, sw.js, manifest.json, admin/ panel)
api/           PHP API (controllers, helpers, middleware, routes, migrations, cron, cache/)
storage/       backups (denied by .htaccess)
database.sql   full v2 schema + seeds (fresh install)
api/migrations/002_v2_upgrade.sql   upgrade an existing v1 database
api/migrations/004_smtp_currency_responsive.sql   v2 → v3 upgrade (also appended to database.sql)
```

## Fresh install
1. `composer install` · copy `.env.example` → `.env` and set `DB_*`, `JWT_SECRET` (long random), `STRIPE_*`, `APP_URL`.
2. `mysql -u root -p < database.sql`
3. Dev server: `php -S localhost:8000 -t public public/router.php`
4. Open `http://localhost:8000` and `http://localhost:8000/admin/login.html`.

## Upgrading from v1
1. **Back up** the database and `public/uploads`.
2. `mysql -u root -p jobseeker < api/migrations/002_v2_upgrade.sql` (adds roles, moderation, audit logs, settings, notifications, reports, feedback, application history, indexes).
3. `composer update` (adds `phpmailer/phpmailer`), merge the new keys from `.env.example` into `.env`.
4. Existing jobs keep working: seeded/old jobs are `active`; **new** employer jobs default to `pending` unless Settings → *Auto-approve* is on.
5. Make `api/cache/` and `storage/backups/` writable by the web user.

## Admin
| | |
|---|---|
| URL | `/admin/login.html` |
| Super Admin | `superadmin@demo.com` / `SuperAdmin@123` |

**Change this password immediately** (create your own super-admin by promoting an account, then remove the seed user, or update the hash). Admin passwords must contain upper-case, lower-case and a number (≥ 8 chars). 5 failed logins lock the account for 15 minutes. Admin sessions last 2 h and refresh automatically.

- **Admin** can: dashboard, users (suspend/delete), jobs moderation, reports, categories, donations, feedback, audit logs, impersonation is Super-Admin only.
- **Super Admin** additionally: admins, settings, backup, role changes, impersonation (token carries `imp` claim; a banner shows while impersonating; every action is audit-logged).
- Optional **HTTP Basic Auth** in front of `/admin`: see the commented block in `public/admin/.htaccess` (`htpasswd -c /etc/jobseeker/.htpasswd admin`).

### Enable 2FA (Super Admin)
Admin → Settings → *Two-factor authentication* → **Set up 2FA** → scan the QR (generated in-browser by `qrcodejs` from cdnjs; if blocked, a manual key is shown) → enter the 6-digit code → Enable. Next login asks for the code. Implemented with a built-in RFC 6238 TOTP (no extra library).

### Backups
Settings → Backup downloads a `.sql.gz`. Uses `mysqldump` when available (`BACKUP_USE_MYSQLDUMP=1`, `MYSQLDUMP_PATH`), else a PHP dumper. `BACKUP_PATH` is the server-side copy location.

## New `.env` keys
`DB_PERSISTENT`, `MAIL_HOST/PORT/USER/PASS/FROM/ENCRYPTION` (empty = PHP `mail()`), `BACKUP_PATH`, `BACKUP_USE_MYSQLDUMP`, `MYSQLDUMP_PATH`, `CACHE_ENABLED`, `RATE_LIMIT_ENABLED`, `RATE_AUTH_PER_MIN` (5), `RATE_PAY_PER_MIN` (5), `RATE_ADMIN_PER_MIN` (10), `TRUST_PROXY`.

## Performance & PWA
Infinite scroll (IntersectionObserver + "Load more" fallback), skeletons, lazy images, debounced search (400 ms) / filters (300 ms), optimistic save/apply/status with rollback, 5-min in-memory GET cache, hover prefetch, dynamic `import()` for heavy modules, URL + sessionStorage filter state. Backend: paginated `{data,page,limit,total,hasMore}`, indexes, ETag/Cache-Control, gzip, file cache (5-min TTL, `api/cache/`), file token-bucket rate limiting.
Service worker (`public/sw.js`): static assets cache-first (network-first on localhost), public API GETs network-first with offline fallback, admin/authenticated requests never cached. **Bump `CACHE_VERSION` in `sw.js` on every deploy that changes assets.**

## Notes & limitations
- CSP allows `https://cdnjs.cloudflare.com` (jsPDF 2.5.1, qrcodejs). Self-host and tighten if you prefer.
- PDF export uses English labels: jsPDF's built-in fonts lack Ethiopic glyphs.
- Notifications use 60 s polling (not SSE). Approving a job sets status `active`.
- Uploads are never served directly; they stream through authorised API endpoints.
- Set `TRUST_PROXY=1` only behind a proxy you control (affects rate-limit IPs).

## Testing
**Rate limiting:** `for i in $(seq 1 8); do curl -s -o /dev/null -w "%{http_code}\n" -X POST localhost:8000/api/auth/login -H 'Content-Type: application/json' -d '{"email":"x@y.z","password":"bad"}'; done` → first 5 return 401, then **429** with `Retry-After`. Cache files live in `api/cache/rate`.
**Infinite scroll:** seed ≥ 30 active jobs, open `/`, scroll; network tab shows `GET /api/jobs?page=2&limit=10`… and the URL/filters persist on reload. Disable IntersectionObserver (or tab to the button) to test "Load more".

## Manual QA checklist
| # | Area | Steps | Expected | ✔ |
|---|------|-------|----------|---|
| 1 | Admin login | Seeded credentials | Dashboard, 4 charts render | ☐ |
| 2 | Lockout | 5 wrong passwords | 15-min lock message | ☐ |
| 3 | 2FA | Enable, log out/in | Code required; wrong code rejected | ☐ |
| 4 | Role gating | Log in as plain admin | No Admins/Settings/Backup; direct URL redirects | ☐ |
| 5 | Moderation | Employer posts job | Appears in Pending; seekers can't see it; approve → visible; employer notified | ☐ |
| 6 | Reject | Reject with reason | Employer notified; job hidden | ☐ |
| 7 | Users | Suspend / unsuspend / delete | Suspended user gets 403; audit entries written | ☐ |
| 8 | Impersonation | Impersonate employer | Banner shown; Exit restores admin session; audit entry | ☐ |
| 9 | Categories | CRUD | Reflected on home filters within 5 min (cache) | ☐ |
| 10 | Donations | Test payment | Row appears; totals update | ☐ |
| 11 | Backup | Run backup | `.sql.gz` downloads and restores | ☐ |
| 12 | Rate limit | See Testing | 429 after limit | ☐ |
| 13 | Search/filters | Keyword, salary slider, remote, posted-within, sort | Debounced, URL updates, session restore | ☐ |
| 14 | Infinite scroll | Scroll feed | Next pages append, skeletons shown | ☐ |
| 15 | Apply | Apply with resume | Optimistic state; timeline shows Pending; employer notified | ☐ |
| 16 | Kanban | Drag card between columns; bulk select | Status updates, rolls back on error | ☐ |
| 17 | Drafts | Save draft, then publish | Draft hidden from public | ☐ |
| 18 | Report | Report a job | Appears in Admin → Reports | ☐ |
| 19 | Offline | DevTools offline | Banner; cached jobs list opens | ☐ |
| 20 | i18n | Switch EN/አማ/ትግ, currency USD/ETB | All text translated; RTL-safe layout; prices convert | ☐ |
| 21 | Dark mode | Toggle on admin & public | Charts and tables stay legible | ☐ |
| 22 | Email | Configure SMTP, apply/approve | Emails delivered | ☐ |
| 23 | PDF export | My applications → Export | PDF downloads | ☐ |


---

# v3 additions

## Upgrading v2 → v3
1. Back up the database. 2. `mysql -u root -p jobseeker < api/migrations/004_smtp_currency_responsive.sql`. 3. `composer install` (PHPMailer). 4. Merge the new `MAIL_*`, `STRIPE_SUPPORTED_CURRENCIES`, `CURRENCY_AUTO_REFRESH`, `GEOIP_ENABLED` keys from `.env.example`. 5. Existing users are marked email-verified so nobody is locked out. 6. Add the cron lines below. 7. Bump nothing else: the service worker cache is `v3-1`.

## Gmail SMTP setup
Gmail no longer accepts your normal password for SMTP: Google blocks "less secure apps", so a login with the account password fails with `535 5.7.8 Username and Password not accepted`. You need an **App Password**:
1. Turn on **2-Step Verification** for the Gmail account (Google Account → Security).
2. Security → 2-Step Verification → **App passwords** → create one (name it "JobSeeker").
3. Copy the 16-character password (spaces optional) into `MAIL_PASSWORD`.
4. `.env`: `MAIL_DRIVER=smtp`, `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, `MAIL_ENCRYPTION=tls`, `MAIL_USERNAME=you@gmail.com`, `MAIL_FROM_ADDRESS=you@gmail.com`.
5. Admin → **Email health** → *Send test*. Locally you can set `MAIL_DRIVER=log` (writes `storage/mail.log`) and `MAIL_SYNC=1` (flush the queue at the end of each request, no cron).

**Limits.** A regular Gmail account sends about **500 messages/day** (Google Workspace ≈ 2,000). The app enforces `email_daily_limit` (default 500, Settings), 100/minute globally, and 10/hour per user (security emails are exempt); throttled emails stay queued and continue the next day. Gmail also rewrites the From address to the authenticated account unless it is a verified "Send mail as" alias. Once you pass a few hundred users move to Google Workspace, **SendGrid, Postmark, Amazon SES or Mailgun**: they all speak SMTP, so only `MAIL_HOST/PORT/USERNAME/PASSWORD` change.

## Cron
```
* * * * * php /var/www/api/cron/email_worker.php >> /var/log/email_worker.log 2>&1
15 3 * * * php /var/www/api/cron/currency_refresh.php >> /var/log/currency_refresh.log 2>&1   # optional
0 7 * * *  php /var/www/api/cron/daily.php >> /var/log/daily.log 2>&1                         # expiring jobs, profile reminders, admin summary, cleanup
0 8 * * *  php /var/www/api/cron/weekly_digest.php daily  >> /var/log/digest.log 2>&1
0 8 * * 1  php /var/www/api/cron/weekly_digest.php weekly >> /var/log/digest.log 2>&1
```
Every run writes a heartbeat to `cron_runs`, shown on Admin → System health (a job that has not run on time is flagged *Overdue*). The worker uses `SELECT … FOR UPDATE SKIP LOCKED`, so overlapping runs are safe, and loops ~50 s so the 2 s / 8 s / 30 s retry back-offs elapse inside one run. Failures after 3 retries are marked `failed` (Retry button in Email health); permanent recipient errors (5xx) flag `users.email_bounced`.

## How mail is sent
`EventBus::emit('app.status_changed', …)` → `NotificationService` (preferences, language, dedupe) → `EmailService::enqueue` → `email_queue` → worker → SMTP. Templates live in `api/templates/email/{en,am,ti}/<key>.{html,txt,subject}`; regenerate/edit, then missing languages fall back to English. Every non-security email carries a one-click unsubscribe link (JWT) and `List-Unsubscribe` headers; the link opens `unsubscribe.html`, which POSTs the token (so link scanners can't unsubscribe anyone).

## Adding a currency
Admin → Currencies → **Add currency** (code, name, symbol, decimals, units per 1 USD). It appears in the employer job form, preferred-currency selects and the salary filter immediately (the 5-minute file cache is invalidated on every edit). Use *Refresh rates from API* (open.er-api.com) to preview a diff before applying. A currency used by any job, donation or user preference cannot be deleted, only deactivated; the default currency can be neither. Donations are charged in the donation currency only if it is listed in `STRIPE_SUPPORTED_CURRENCIES`; otherwise the amount is converted to USD at the current rate. Verify in your Stripe dashboard which currencies your account supports.

## Testing each email
Set `MAIL_DRIVER=log` + `MAIL_SYNC=1` (or real SMTP + cron) and:

| Template | Trigger | Expected |
|---|---|---|
| auth.verify_email | Register | Link to `verify-email.html?token=…`, valid 24 h, single use |
| auth.verified | Click the verify link | "Email verified" |
| auth.new_device | Log in from a second browser/IP | Alert (first device is silent) |
| auth.reset_password / password_changed | Forgot password → reset | Link email, then confirmation |
| app.submitted_seeker / _employer | Seeker applies | Both receive an email |
| app.status_changed | Employer changes status | Seeker, localized status |
| app.withdrawn | Seeker withdraws | Employer |
| app.job_closed | Employer closes a job with applicants | Applicants |
| job.new_match | Approve a job whose skills match ≥ 70 % of a seeker with *Instant* alerts | Seeker (once per job) |
| job.weekly_digest | `php api/cron/weekly_digest.php weekly` | Matching seekers with *Weekly* |
| job.approved / job.rejected | Admin approves / rejects (with reason) | Employer, includes the reason |
| job.expiring_soon | `php api/cron/daily.php` with a deadline ≤ 3 days | Employer, once per job |
| account.suspended / reactivated / role_changed | Admin actions | User |
| account.profile_reminder | `daily.php` for seekers > 3 days old with an incomplete profile | Once per 30 days |
| pay.thanks / pay.refunded | Stripe webhook paid / Admin refund | Donor |
| admin.daily_summary | `daily.php` | Super admins |
| system.test / admin.message | Email health test / Users → Email selected | Recipient(s) |

## Responsive checklist
Open `/` and check at **375 (iPhone SE), 390 (iPhone 14), 768 (iPad), 1024 (iPad Pro), 1440**: no horizontal page scroll; desktop shows the sticky sidebar and applies filters live; 768/1024 show the sticky *Filters (N)* toolbar and a side drawer with **Apply**; 375/390 open a bottom sheet with accordion groups and a sticky **Show N results** footer, drag-to-close past 30 % height or a fast flick, Escape/backdrop/× also close and focus returns to the trigger. Chips scroll horizontally; *Clear all* appears with ≥ 2 filters; back/forward restore filters from the URL.

## QA table (v3)
| Area | Check | Pass |
|---|---|---|
| SMTP | Each event above arrives in en/am/ti within 60 s | ☐ |
| SMTP | Wrong App Password shows the SMTP error in Email health; fix + Retry delivers | ☐ |
| Verify | Link expires after 24 h; resend is rate-limited (≈ 1/min); unverified user sees the banner and cannot apply | ☐ |
| Unsubscribe | Link turns off the category; Profile → Email settings reflects it | ☐ |
| Currency | Change default → site-wide display updates; salary filter converts per job currency; deleting an in-use currency is blocked | ☐ |
| Donations | Widget uses `donation_currency` and suggested amounts; refund sets status *refunded* and emails the donor | ☐ |
| Tabs | Desktop underline bar; tablet scroll with fades; mobile "More ▾" sheet when > 6 tabs; arrow keys / Home / End work | ☐ |
| Filters | URL sync, back button, live pre-count, chips, sheet closes 4 ways | ☐ |
| Admin | Bulk user actions, CSV export (filters respected), bulk job approve/reject with reason, impersonation start/end in the audit log | ☐ |
| Maintenance | Setting on → visitors see the banner, admins still work | ☐ |
| A11y | Sheet traps focus, `role="dialog"`, reduced-motion respected | ☐ |

## v3 deviations / known limits
- Logo and favicon in Settings are URLs, not uploads.
- Filter "Most relevant" sorts by text relevance; "Best match" uses the seeker's skills (falls back to newest without a profile).
- Salary filter and sort convert via the stored rates, so they are approximations.
- Stripe may not support every currency; unsupported ones are charged in USD.
- Seeded Super Admin (`superadmin@demo.com` / `SuperAdmin@123`) must be changed before launch.


## 2026-11-27 public usability and WhatsApp update

- Employers can choose **Apply with CV**, **WhatsApp direct contact**, or **Both** on each job post.
- WhatsApp contact is optional and is validated server-side; the number is normalized to digits and displayed as a `wa.me` contact link on the public job detail page.
- Existing installations must run `api/migrations/006_whatsapp_direct_contact.sql`; fresh installations include the new columns in `database.sql`.
- The signup confirmation page now gives numbered Gmail inbox instructions and a direct **Open Gmail inbox** link. Email confirmation remains mandatory; the link is sent by the configured SMTP/email service.
- The home page includes a short three-step guide to make the main actions easier to understand.

### Before public launch
1. Configure production SMTP and verify confirmation, resend, password-reset and status emails using real inboxes.
2. Run migration 006 on the production database after taking a backup.
3. Replace demo/admin credentials and rotate all production secrets; do not use the seeded demo super-admin password.
4. Confirm HTTPS, correct `APP_URL`, upload/storage permissions, cron email worker, backups and restore procedure.
5. Test seeker and employer journeys on real Android phones and low-bandwidth connections; review Amharic and Tigrinya translations with native speakers.
6. Verify job moderation, reporting, spam/scam response, privacy policy, terms, contact/support details and data deletion process.
7. Test WhatsApp links with valid international phone numbers and confirm employers explicitly consent to publishing their number.

Live database, SMTP delivery, hosting, and real-device checks are not performed by editing this archive.
