ALTER TABLE users
    ADD COLUMN employee_code VARCHAR(24)
        CHARACTER SET ascii COLLATE ascii_bin NULL;

CREATE TABLE employee_code_counter (
    id TINYINT UNSIGNED NOT NULL,
    last_number BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB;

INSERT INTO employee_code_counter (id, last_number)
VALUES (1, 0);

CREATE TEMPORARY TABLE employee_code_mapping (
    employee_number BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    PRIMARY KEY (employee_number),
    UNIQUE KEY uq_mapping_user (user_id)
) ENGINE=InnoDB;

INSERT INTO employee_code_mapping (user_id)
SELECT id FROM users ORDER BY id ASC;

UPDATE users u
JOIN employee_code_mapping m ON m.user_id = u.id
SET u.employee_code = CONCAT(
    'NV',
    LPAD(
        CAST(m.employee_number AS CHAR),
        GREATEST(3, CHAR_LENGTH(CAST(m.employee_number AS CHAR))),
        '0'
    )
), u.updated_at = u.updated_at;

UPDATE employee_code_counter
SET last_number = (
    SELECT COALESCE(MAX(employee_number), 0)
    FROM employee_code_mapping
)
WHERE id = 1;

DROP TEMPORARY TABLE employee_code_mapping;

ALTER TABLE users
    ADD UNIQUE KEY uq_employee_code (employee_code);

DELIMITER $$

CREATE TRIGGER trg_users_employee_code
BEFORE INSERT ON users
FOR EACH ROW
BEGIN
    DECLARE next_number BIGINT UNSIGNED;

    UPDATE employee_code_counter
    SET last_number = last_number + 1
    WHERE id = 1;

    SELECT last_number INTO next_number
    FROM employee_code_counter
    WHERE id = 1;

    IF next_number IS NULL THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Employee code counter unavailable';
    END IF;

    SET NEW.employee_code = CONCAT(
        'NV',
        LPAD(
            CAST(next_number AS CHAR),
            GREATEST(3, CHAR_LENGTH(CAST(next_number AS CHAR))),
            '0'
        )
    );
END$$

CREATE TRIGGER trg_users_employee_code_immutable
BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
    IF NOT (NEW.employee_code <=> OLD.employee_code) THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Employee code cannot be changed';
    END IF;
END$$

DELIMITER ;

ALTER TABLE users
    MODIFY COLUMN employee_code VARCHAR(24)
    CHARACTER SET ascii COLLATE ascii_bin
    NOT NULL DEFAULT '';
