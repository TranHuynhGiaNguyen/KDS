-- SmartDine KDS
-- Migration: Login rate limiting
-- Purpose: Protect authentication against brute-force attempts.
-- This migration does not modify existing tables.

CREATE TABLE IF NOT EXISTS login_attempts (
    scope_key CHAR(64)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,

    failed_count INT UNSIGNED NOT NULL DEFAULT 0,

    window_started_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    blocked_until DATETIME DEFAULT NULL,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (scope_key),

    KEY idx_login_attempts_blocked_until (
        blocked_until
    ),

    KEY idx_login_attempts_updated_at (
        updated_at
    )

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;