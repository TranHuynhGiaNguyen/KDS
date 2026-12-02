-- SmartDine & NTKRestaurant KDS
-- Migration 10: Employee Work Schedules (Day & Week Roster + FOH/BOH Hourly Coverage)

CREATE TABLE IF NOT EXISTS employee_work_schedules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    work_date DATE NOT NULL,
    start_minute SMALLINT UNSIGNED NOT NULL,
    end_minute SMALLINT UNSIGNED NOT NULL,
    area VARCHAR(16) NOT NULL DEFAULT 'FOH',
    position_label VARCHAR(80) NOT NULL DEFAULT '',
    shift_type VARCHAR(16) NOT NULL DEFAULT 'FT',
    shift_name VARCHAR(60) NOT NULL DEFAULT '',
    note VARCHAR(255) NOT NULL DEFAULT '',
    created_by INT DEFAULT NULL,
    updated_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_work_sched_date (work_date),
    KEY idx_work_sched_user_date (user_id, work_date),
    CONSTRAINT fk_work_sched_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE,
    CONSTRAINT chk_work_sched_minutes
        CHECK (
            start_minute >= 360
            AND end_minute <= 1440
            AND end_minute > start_minute
        )
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedule_coverage_targets (
    area VARCHAR(16) NOT NULL,
    hour_slot TINYINT UNSIGNED NOT NULL,
    target_count TINYINT UNSIGNED NOT NULL DEFAULT 1,
    updated_by INT DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (area, hour_slot)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
