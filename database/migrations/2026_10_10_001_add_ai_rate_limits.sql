-- Apply once to an existing JARVIS database before enabling api/chat.php.
-- This migration is additive and does not modify existing rows.

CREATE TABLE ai_rate_limit_subjects (
    subject_type VARCHAR(10) NOT NULL,
    subject_hash BINARY(32) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    PRIMARY KEY (subject_type, subject_hash),
    KEY idx_ai_rate_limit_subjects_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ai_rate_limit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_hash BINARY(32) NOT NULL,
    ip_hash BINARY(32) NOT NULL,
    admitted_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_ai_rate_limit_events_user_time (user_hash, admitted_at),
    KEY idx_ai_rate_limit_events_ip_time (ip_hash, admitted_at),
    KEY idx_ai_rate_limit_events_time (admitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (version)
VALUES ('2026_10_10_001_add_ai_rate_limits');
