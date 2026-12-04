# PostgreSQL conversion status — not production-ready

This work-in-progress branch adds a PDO compatibility layer for a subset of common MySQL SQL expressions and updates two known upsert statements to explicit PostgreSQL `ON CONFLICT` syntax. PHP syntax checks pass and four translator smoke tests pass.

## Important remaining blockers

This is **not a complete or production-verified conversion**. In particular:

- PostgreSQL boolean columns are not compatible with MySQL-style numeric boolean comparisons/assignments throughout the application.
- MySQL-only admin backup/export code (`mysqldump`, `SHOW TABLES`, `SHOW CREATE TABLE`, backtick quoting) has not been converted to PostgreSQL.
- MySQL migration files are still present and are not PostgreSQL migration scripts.
- SQL translation is deliberately partial and does not validate SQL grammar or schema constraints.
- The schema has not been applied to a live PostgreSQL server; controller workflows have not been integration-tested.
- Email, upload persistence, authorization, and production security settings still require deployment testing.

Do not deploy this package for real users or treat it as production-ready. Use a disposable test database only. A release can be marked production-ready only after the schema and all query paths are explicitly converted, applied to PostgreSQL, and exercised by integration tests.
