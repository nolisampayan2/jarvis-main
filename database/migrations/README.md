# Database migrations

`database/schema.sql` is the consolidated current baseline for a fresh database. A fresh installation imports that file directly and does not replay this directory.

Future changes to an existing database belong here as forward-only, data-preserving SQL files. Use sortable names such as `2027_01_15_001_add_example.sql`, test each migration against a backup, and record successful application in `schema_migrations`.

Migration rules:

- Never include credentials, development users, tokens, conversations, or memories.
- Prefer additive changes and staged backfills.
- Do not drop or rewrite production data without an explicit backup and recovery plan.
- Make a new migration immutable after it has been applied anywhere shared.
- Update `schema.sql` after every approved migration so it remains the complete fresh-install baseline.

For an existing JARVIS installation, apply `2026_12_03_001_add_user_recovery_codes.sql`
once before using the updated signup and recovery screens. It adds a nullable hash
column and records the migration without replacing existing data. Existing regular
users can generate a code under Settings after confirming their password.

AI rate-limit admission events use UTC `DATETIME(6)` timestamps and a strict `admitted_at > now - window` boundary. Events exactly 60 seconds or 24 hours old no longer count. Expired events are deleted opportunistically on approximately 1% of admitted requests in batches of 500. Production should additionally run `DELETE FROM ai_rate_limit_events WHERE admitted_at <= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR;` as a scheduled cleanup task. Old subject guard rows may be retained safely; a maintenance job may remove inactive rows only when no matching events remain.
