-- JARVIS consolidated database baseline
-- Compatible with MariaDB 10.4+ and modern MySQL using InnoDB and utf8mb4.
--
-- This file intentionally does not create a database because shared-hosting
-- database names and permissions vary. Select the target database before import.
-- It contains no users, administrator accounts, secrets, or development data.

SET NAMES utf8mb4;

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(191) NOT NULL,
    email_normalized VARCHAR(191) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    recovery_code_hash BINARY(32) NULL,
    display_name VARCHAR(100) NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'user',
    status VARCHAR(30) NOT NULL DEFAULT 'active',
    session_version INT UNSIGNED NOT NULL DEFAULT 1,
    email_verified_at DATETIME NULL,
    password_changed_at DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email_normalized (email_normalized),
    KEY idx_users_role_status (role, status),
    KEY idx_users_status_created (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(160) NOT NULL DEFAULT 'New conversation',
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    last_message_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_conversations_user_deleted_last (user_id, deleted_at, last_message_at),
    KEY idx_conversations_user_status_updated (user_id, status, updated_at),
    CONSTRAINT fk_conversations_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id BIGINT UNSIGNED NOT NULL,
    role VARCHAR(20) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    model VARCHAR(100) NULL,
    input_tokens INT UNSIGNED NULL,
    output_tokens INT UNSIGNED NULL,
    metadata LONGTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_messages_conversation_id (conversation_id, id),
    KEY idx_messages_conversation_created (conversation_id, created_at),
    CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_preferences (
    user_id BIGINT UNSIGNED NOT NULL,
    theme VARCHAR(30) NOT NULL DEFAULT 'default',
    reduce_motion TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    high_contrast TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    memory_enabled TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_preferences_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_memories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    source_message_id BIGINT UNSIGNED NULL,
    memory_type VARCHAR(40) NOT NULL,
    content TEXT NOT NULL,
    importance TINYINT UNSIGNED NOT NULL DEFAULT 3,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    last_used_at DATETIME NULL,
    expires_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_memories_user_status_importance (user_id, status, importance),
    KEY idx_memories_user_type (user_id, memory_type),
    KEY idx_memories_expiry_status (expires_at, status),
    KEY idx_memories_source_message (source_message_id),
    CONSTRAINT fk_memories_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_memories_source_message FOREIGN KEY (source_message_id) REFERENCES messages (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose VARCHAR(30) NOT NULL DEFAULT 'password_reset',
    token_hash BINARY(32) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    request_ip_hash BINARY(32) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_reset_token_hash (token_hash),
    KEY idx_password_reset_user_expiry (user_id, expires_at),
    KEY idx_password_reset_expiry_used (expires_at, used_at),
    CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email_hash BINARY(32) NOT NULL,
    ip_hash BINARY(32) NOT NULL,
    succeeded TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_email_time (email_hash, attempted_at),
    KEY idx_login_attempts_ip_time (ip_hash, attempted_at),
    KEY idx_login_attempts_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE account_recovery_cases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    previous_email VARCHAR(191) NOT NULL,
    requested_email VARCHAR(191) NOT NULL,
    requested_email_normalized VARCHAR(191) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending_verification',
    ownership_method VARCHAR(50) NULL,
    ownership_summary VARCHAR(500) NULL,
    opened_by_admin_id BIGINT UNSIGNED NOT NULL,
    approved_by_admin_id BIGINT UNSIGNED NULL,
    verification_token_hash BINARY(32) NULL,
    verification_expires_at DATETIME NULL,
    replacement_verified_at DATETIME NULL,
    approved_at DATETIME NULL,
    completed_at DATETIME NULL,
    denied_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_recovery_verification_token_hash (verification_token_hash),
    KEY idx_recovery_user_status_created (user_id, status, created_at),
    KEY idx_recovery_email_status (requested_email_normalized, status),
    KEY idx_recovery_opened_created (opened_by_admin_id, created_at),
    KEY idx_recovery_approved_admin (approved_by_admin_id),
    KEY idx_recovery_expiry_status (expires_at, status),
    CONSTRAINT fk_recovery_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_recovery_opened_admin FOREIGN KEY (opened_by_admin_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_recovery_approved_admin FOREIGN KEY (approved_by_admin_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    recovery_case_id BIGINT UNSIGNED NULL,
    action VARCHAR(80) NOT NULL,
    result VARCHAR(20) NOT NULL,
    reason VARCHAR(500) NULL,
    metadata LONGTEXT NULL,
    ip_hash BINARY(32) NULL,
    user_agent_hash BINARY(32) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_admin_created (admin_user_id, created_at),
    KEY idx_audit_target_created (target_user_id, created_at),
    KEY idx_audit_action_created (action, created_at),
    KEY idx_audit_recovery_created (recovery_case_id, created_at),
    CONSTRAINT fk_audit_admin FOREIGN KEY (admin_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_audit_target FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_audit_recovery FOREIGN KEY (recovery_case_id) REFERENCES account_recovery_cases (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schema_migrations (
    version VARCHAR(100) NOT NULL,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
