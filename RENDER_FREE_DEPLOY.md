# Deploy JobLink on Render Free

This project is a PHP 8 + MySQL application (not a Node/Vite app). Deploy it as a Docker web service.

## Free-plan limitations

- Render's free web service sleeps after inactivity and may take time to wake.
- Its filesystem is ephemeral. Files uploaded to the service (profile photos, CVs, generated backups, logs) can disappear on redeploy/restart.
- Render does not provide a free managed MySQL database as part of this service. Use a separate MySQL provider and enter its host, port, database, username, and password in Render environment variables.
- This configuration does not make the app's email queue run on a schedule. `MAIL_DRIVER=log` is only a safe default; configure SMTP for real verification emails and arrange an external scheduler/worker if queued emails or cron tasks are needed.

## Deploy

1. Create a MySQL database with a provider that allows connections from Render. Create a database and a restricted database user.
2. Import `database.sql` into that database. For an existing database, apply only the migrations that have not already been run; do not import the fresh-install SQL over production data.
3. Push this folder's contents to GitHub.
4. In Render, choose **New + → Blueprint**, connect the repository, and select this `render.yaml`. Or create a **Web Service** using Docker and set the Dockerfile path to `./Dockerfile`.
5. Set these environment variables in Render using the values from your database provider:
   - `APP_URL`: your deployed `https://...onrender.com` URL (no trailing slash)
   - `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`
   - `JWT_SECRET`: use a long random secret (at least 32 characters); Render can generate it from the Blueprint.
6. Deploy. Check `https://YOUR-SERVICE.onrender.com/health.php` (should return `{"ok":true,"service":"joblink"}`), then open the home page.
7. Test database-backed API routes, employer signup, login, job listing, and WhatsApp contact. The health endpoint checks that the web process responds; it does not prove the database is connected.

## Important production setup

- Set `APP_ENV=production`; never commit `.env` or secrets to GitHub.
- Configure SMTP (`MAIL_DRIVER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`) if email OTP, password reset, or notifications are required. Do not leave `MAIL_DRIVER=log` for real users.
- For reliable uploads, use object storage (S3-compatible) and update the upload handling to store/retrieve files there, or use a host with persistent storage. A free Render web service alone is not suitable for permanent CV/photo uploads.
- The app's scheduled PHP scripts in `api/cron/` do not run automatically on a web service. Use an external scheduler or a separate worker.
- Set the frontend's public URL to HTTPS; the frontend calls the same-origin `/api` endpoint.
- Free instances can cold-start after inactivity. A slow first request after sleeping is expected.
- Do not use the bundled demo super-admin credentials in production. Remove/change the demo account immediately after importing the schema.

## Local Docker smoke test

```sh
docker build -t joblink .
docker run --rm -p 10000:10000 -e PORT=10000 joblink
```

Then open `http://localhost:10000/health.php`. Set DB environment variables to test API/database routes.
