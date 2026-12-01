-- SmartDine & KDS
-- Migration 09: Per-Shift 30s Dynamic QR & 6-Digit PIN Attendance

CREATE TABLE IF NOT EXISTS attendance_qr_challenges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    intent ENUM('check_in', 'check_out') NOT NULL,
    token_hash CHAR(64)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,
    qr_token VARCHAR(80)
        CHARACTER SET ascii
        COLLATE ascii_bin
        DEFAULT NULL,
    pin_code CHAR(6)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,
    status ENUM('pending', 'used', 'cancelled') NOT NULL DEFAULT 'pending',
    used_method VARCHAR(20) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_att_qr_token_hash (token_hash),
    KEY idx_att_qr_user_status (user_id, status, expires_at),
    CONSTRAINT fk_att_qr_challenges_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_qr_attempts (
    user_id INT NOT NULL,
    failed_count INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    blocked_until DATETIME DEFAULT NULL,
    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_att_qr_attempts_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

ALTER TABLE employee_attendance
    ADD COLUMN IF NOT EXISTS check_in_method VARCHAR(20) NOT NULL DEFAULT 'qr_dynamic',
    ADD COLUMN IF NOT EXISTS check_out_method VARCHAR(20) DEFAULT NULL;
