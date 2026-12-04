# Render + PostgreSQL setup (development only until SQL conversion is complete)

1. Push this repository to GitHub.
2. In Render, create a Blueprint from the repository and review `render.yaml`.
3. Confirm Render offers the free PostgreSQL plan for your account/region. If not, create a supported PostgreSQL instance separately and set `DATABASE_URL` on the web service.
4. Import `database.sql` into the PostgreSQL database only after validating it in a disposable database. It is a converted starting schema and may need adjustments.
5. Set `APP_URL`, `JWT_SECRET`, mail provider settings, and any payment keys in the Render environment. Never commit `.env` or secrets.
6. Before testing end-to-end, complete PostgreSQL SQL rewrites in application controllers/services/cron tasks and run integration tests.

Render free services and free database availability, limits, and expiration policies can change. Verify current terms in the Render dashboard/docs before relying on free resources.
