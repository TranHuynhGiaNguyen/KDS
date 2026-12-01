<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/attendance-qr.php';

/**
 * SmartDine & KDS
 * Module quản lý chấm công nhân viên.
 */

class AttendanceException extends RuntimeException {}

/**
 * Lấy kết nối database chung.
 */
function attendanceDb(): PDO
{
    $pdo = getDbConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Không thể kết nối database.'
        );
    }

    return $pdo;
}

/**
 * Kiểm tra và khóa tài khoản trong transaction.
 */
function attendanceLockUser(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        "SELECT id, employee_code, fullname, role, status
         FROM users
         WHERE id = ?
         FOR UPDATE"
    );

    $stmt->execute([$userId]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$user ||
        $user['status'] !== 'active' ||
        !in_array(
            $user['role'],
            ['admin', 'shift_manager', 'staff', 'kitchen'],
            true
        )
    ) {
        throw new AttendanceException(
            'Tài khoản không có quyền chấm công.'
        );
    }

    return $user;
}

function attendanceNormalizeMethod(string $method): string
{
    $clean = trim($method);
    return in_array($clean, ATTENDANCE_QR_ALLOWED_METHODS, true) ? $clean : 'manual';
}

/**
 * Lấy ca làm việc đang mở.
 */
function attendanceGetOpenShift(
    PDO $pdo,
    int $userId
): ?array {
    ensureAttendanceQrSchema($pdo);

    $stmt = $pdo->prepare(
        "SELECT id, user_id,
                check_in_at, check_out_at,
                check_in_method, check_out_method,
                GREATEST(
                    0,
                    TIMESTAMPDIFF(
                        SECOND,
                        check_in_at,
                        NOW()
                    )
                ) AS worked_seconds
         FROM employee_attendance
         WHERE open_user_id = ?
         LIMIT 1"
    );

    $stmt->execute([$userId]);

    $shift = $stmt->fetch(PDO::FETCH_ASSOC);

    return $shift ?: null;
}

/**
 * Ghi nhận vào ca bên trong transaction đã khóa tài khoản.
 */
function attendanceCheckInInTx(
    PDO $pdo,
    int $userId,
    string $method = 'manual'
): array {
    $method = attendanceNormalizeMethod($method);

    if (attendanceGetOpenShift($pdo, $userId)) {
        throw new AttendanceException(
            'Bạn đang có ca làm việc chưa kết thúc.'
        );
    }

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM employee_attendance
         WHERE user_id = ?
         AND check_out_at > NOW()"
    );

    $stmt->execute([$userId]);

    if ((int) $stmt->fetchColumn() > 0) {
        throw new AttendanceException(
            'Thời gian ca trước chưa hợp lệ.'
        );
    }

    $stmt = $pdo->prepare(
        "INSERT INTO employee_attendance (
            user_id,
            check_in_at,
            check_in_method
         ) VALUES (?, NOW(), ?)"
    );

    $stmt->execute([$userId, $method]);

    $shift = attendanceGetOpenShift(
        $pdo,
        $userId
    );

    if (!$shift) {
        throw new RuntimeException(
            'Không thể đọc ca vừa tạo.'
        );
    }

    return $shift;
}

/**
 * Chấm công vào ca.
 */
function attendanceCheckIn(
    PDO $pdo,
    int $userId,
    string $method = 'manual'
): array {
    ensureAttendanceQrSchema($pdo);

    $pdo->beginTransaction();

    try {
        attendanceLockUser($pdo, $userId);
        $shift = attendanceCheckInInTx($pdo, $userId, $method);
        $pdo->commit();

        return $shift;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/**
 * Ghi nhận ra ca bên trong transaction đã khóa tài khoản.
 */
function attendanceCheckOutInTx(
    PDO $pdo,
    int $userId,
    string $method = 'manual'
): array {
    $method = attendanceNormalizeMethod($method);

    $shift = attendanceGetOpenShift(
        $pdo,
        $userId
    );

    if (!$shift) {
        throw new AttendanceException(
            'Bạn chưa chấm công vào ca.'
        );
    }

    $stmt = $pdo->prepare(
        "UPDATE employee_attendance
         SET check_out_at = NOW(),
             check_out_method = ?
         WHERE id = ?
         AND user_id = ?
         AND check_out_at IS NULL
         AND check_in_at <= NOW()"
    );

    $stmt->execute([
        $method,
        $shift['id'],
        $userId
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new AttendanceException(
            'Không thể kết thúc ca làm việc.'
        );
    }

    $stmt = $pdo->prepare(
        "SELECT id, user_id,
                check_in_at, check_out_at,
                check_in_method, check_out_method,
                TIMESTAMPDIFF(
                    SECOND,
                    check_in_at,
                    check_out_at
                ) AS worked_seconds
         FROM employee_attendance
         WHERE id = ?
         AND user_id = ?"
    );

    $stmt->execute([
        $shift['id'],
        $userId
    ]);

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$result) {
        throw new RuntimeException(
            'Không thể đọc ca đã kết thúc.'
        );
    }

    return $result;
}

/**
 * Chấm công ra ca.
 */
function attendanceCheckOut(
    PDO $pdo,
    int $userId,
    string $method = 'manual'
): array {
    ensureAttendanceQrSchema($pdo);

    $pdo->beginTransaction();

    try {
        attendanceLockUser($pdo, $userId);
        $result = attendanceCheckOutInTx($pdo, $userId, $method);
        $pdo->commit();

        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/**
 * Lịch sử chấm công cá nhân.
 */
function attendanceGetHistory(
    PDO $pdo,
    int $userId,
    int $limit = 30
): array {
    ensureAttendanceQrSchema($pdo);

    $limit = max(1, min(100, $limit));

    $stmt = $pdo->prepare(
        "SELECT id, user_id,
                check_in_at, check_out_at,
                check_in_method, check_out_method,
                CASE
                    WHEN check_out_at IS NULL
                    THEN NULL
                    ELSE TIMESTAMPDIFF(
                        SECOND,
                        check_in_at,
                        check_out_at
                    )
                END AS worked_seconds
         FROM employee_attendance
         WHERE user_id = :user_id
         ORDER BY check_in_at DESC, id DESC
         LIMIT :row_limit"
    );

    $stmt->bindValue(
        ':user_id',
        $userId,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':row_limit',
        $limit,
        PDO::PARAM_INT
    );

    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Định dạng thời gian làm việc.
 */
function attendanceFormatDuration(int $seconds): string
{
    $seconds = max(0, $seconds);

    $hours = intdiv($seconds, 3600);

    $minutes = intdiv($seconds % 3600, 60);

    $remaining = $seconds % 60;

    return sprintf(
        '%02d:%02d:%02d',
        $hours,
        $minutes,
        $remaining
    );
}
