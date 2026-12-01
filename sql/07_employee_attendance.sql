
-- SmartDine & KDS
-- Migration 07: Employee Attendance

CREATE TABLE IF NOT EXISTS employee_attendance (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,

    check_in_at DATETIME NOT NULL,
    check_out_at DATETIME DEFAULT NULL,

    open_user_id INT GENERATED ALWAYS AS (
        CASE
            WHEN check_out_at IS NULL THEN user_id
            ELSE NULL
        END
    ) STORED,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_attendance_open_user (open_user_id),

    KEY idx_attendance_user_date (
        user_id, check_in_at
    ),

    KEY idx_attendance_date (check_in_at),

    CONSTRAINT fk_attendance_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE RESTRICT,

    CONSTRAINT chk_attendance_time
        CHECK (
            check_out_at IS NULL
            OR check_out_at >= check_in_at
        )

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS attendance_adjustments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    attendance_id BIGINT UNSIGNED NOT NULL,
    adjusted_by INT NOT NULL,

    old_check_in_at DATETIME NOT NULL,
    old_check_out_at DATETIME DEFAULT NULL,

    new_check_in_at DATETIME NOT NULL,
    new_check_out_at DATETIME DEFAULT NULL,

    reason VARCHAR(500) NOT NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    KEY idx_adjustment_attendance (
        attendance_id, created_at
    ),

    KEY idx_adjustment_user (adjusted_by),

    CONSTRAINT fk_adjustment_attendance
        FOREIGN KEY (attendance_id)
        REFERENCES employee_attendance(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_adjustment_user
        FOREIGN KEY (adjusted_by)
        REFERENCES users(id)
        ON DELETE RESTRICT,

    CONSTRAINT chk_adjustment_time
        CHECK (
            new_check_out_at IS NULL
            OR new_check_out_at >= new_check_in_at
        )

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
