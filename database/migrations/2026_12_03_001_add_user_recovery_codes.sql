ALTER TABLE users ADD COLUMN recovery_code_hash BINARY(32) NULL AFTER password_hash;

INSERT INTO schema_migrations (version)
VALUES ('2026_12_03_001_add_user_recovery_codes');
