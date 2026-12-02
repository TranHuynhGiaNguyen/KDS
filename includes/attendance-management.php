<?php

declare(strict_types=1);

require_once __DIR__ . '/attendance.php';

/**
 * Kiểm tra quyền quản lý chấm công.
 */
function attendanceRequireManager(
    PDO $pdo,
    int $actorId
): array {
    $stmt = $pdo->prepare(
        "SELECT id, fullname, role, status
         FROM users
         WHERE id = ?"
    );

    $stmt->execute([$actorId]);
    $actor = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$actor ||
        $actor['status'] !== 'active' ||
        !in_array(
            $actor['role'],
            ['admin', 'shift_manager'],
            true
        )
    ) {
        throw new AttendanceException(
            'Bạn không có quyền quản lý chấm công.'
        );
    }

    return $actor;
}

/**
 * Kiểm tra ngày hợp lệ.
 */
function attendanceValidateDate(string $date): void
{
    $parsed = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $date
    );

    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new AttendanceException(
            'Ngày không hợp lệ.'
        );
    }
}

/**
 * Danh sách nhân viên và trạng thái hôm nay.
 */
function attendanceManagerOverview(
    PDO $pdo,
    int $actorId
): array {
    attendanceRequireManager($pdo, $actorId);
    ensureAttendanceQrSchema($pdo);
    ensureAttendanceQrSchema($pdo);

    $stmt = $pdo->query(
        "SELECT u.id, u.employee_code,
                u.fullname,
                u.role,
                a.id AS attendance_id,
                a.check_in_at,
                a.check_out_at,
                a.check_in_method,
                a.check_out_method,
                CASE
                    WHEN a.id IS NOT NULL
                     AND DATE(a.check_in_at) < CURDATE()
                     AND TIMESTAMPDIFF(HOUR, a.check_in_at, NOW()) >= " . ATTENDANCE_STALE_OPEN_HOURS . "
                    THEN 1
                    ELSE 0
                END AS is_stale_open,
                CASE
                    WHEN a.id IS NOT NULL
                    THEN 'working'
                    WHEN EXISTS (
                        SELECT 1
                        FROM employee_attendance h
                        WHERE h.user_id = u.id
                        AND h.check_out_at >= CURDATE()
                        AND h.check_out_at <
                            CURDATE() + INTERVAL 1 DAY
                    )
                    THEN 'completed'
                    ELSE 'not_started'
                END AS attendance_status
         FROM users u
         LEFT JOIN employee_attendance a
            ON a.open_user_id = u.id
         WHERE u.status = 'active'
         ORDER BY CHAR_LENGTH(u.employee_code), u.employee_code"
    );

    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $missedStmt = $pdo->query(
        "SELECT a.id,
                a.user_id,
                u.employee_code,
                u.fullname,
                u.role,
                a.check_in_at,
                a.check_out_at,
                a.check_in_method,
                a.check_out_method,
                CASE
                    WHEN a.check_out_at IS NULL THEN 'stale_open'
                    ELSE 'auto_missed'
                END AS missed_state
         FROM employee_attendance a
         INNER JOIN users u ON u.id = a.user_id
         WHERE u.status = 'active'
           AND (
               a.check_out_method = 'auto_missed'
               OR (
                   a.check_out_at IS NULL
                   AND DATE(a.check_in_at) < CURDATE()
                   AND TIMESTAMPDIFF(HOUR, a.check_in_at, NOW()) >= " . ATTENDANCE_STALE_OPEN_HOURS . "
               )
           )
           AND a.check_in_at >= CURDATE() - INTERVAL 30 DAY
         ORDER BY a.check_in_at DESC, a.id DESC"
    );
    $missedShifts = $missedStmt->fetchAll(PDO::FETCH_ASSOC);

    $summary = [
        'total' => count($employees),
        'working' => 0,
        'completed' => 0,
        'not_started' => 0,
        'stale_open' => 0,
        'missed_shifts' => count($missedShifts),
    ];

    foreach ($employees as &$employee) {
        $employee['is_stale_open'] = ((int) ($employee['is_stale_open'] ?? 0)) === 1;
        $summary[$employee['attendance_status']]++;
        if ($employee['is_stale_open']) {
            $summary['stale_open']++;
        }
    }
    unset($employee);

    return [
        'summary' => $summary,
        'employees' => $employees,
        'missed_shifts' => $missedShifts,
    ];
}

/**
 * Báo cáo chấm công theo khoảng ngày.
 *
 * Giờ công được tính trong khoảng báo cáo,
 * bao gồm ca làm qua đêm.
 */
function attendanceManagerReport(
    PDO $pdo,
    int $actorId,
    string $from,
    string $to,
    int $userId = 0,
    string $role = ''
): array {
    attendanceRequireManager($pdo, $actorId);
    ensureAttendanceQrSchema($pdo);
    ensureAttendanceQrSchema($pdo);

    attendanceValidateDate($from);
    attendanceValidateDate($to);

    $start = new DateTimeImmutable($from);
    $end = new DateTimeImmutable($to);

    if (
        $end < $start ||
        $start->diff($end)->days > 366
    ) {
        throw new AttendanceException(
            'Khoảng ngày báo cáo không hợp lệ.'
        );
    }

    if ($userId < 0) {
        throw new AttendanceException(
            'Nhân viên không hợp lệ.'
        );
    }

    $roles = [
        'admin',
        'shift_manager',
        'staff',
        'kitchen'
    ];

    if ($role !== '' && !in_array($role, $roles, true)) {
        throw new AttendanceException(
            'Vai trò không hợp lệ.'
        );
    }

    $startAt = $from . ' 00:00:00';

    $endAt = $end
        ->modify('+1 day')
        ->format('Y-m-d 00:00:00');

    $sql = "
        SELECT a.id,
               a.user_id, u.employee_code,
               u.fullname,
               u.role,
               a.check_in_at,
               a.check_out_at,
               a.check_in_method,
               a.check_out_method,
               CASE
                   WHEN a.check_out_at IS NULL
                   THEN NULL
                   ELSE GREATEST(
                       0,
                       TIMESTAMPDIFF(
                           SECOND,
                           GREATEST(a.check_in_at, ?),
                           LEAST(a.check_out_at, ?)
                       )
                   )
               END AS worked_seconds
        FROM employee_attendance a
        INNER JOIN users u ON u.id = a.user_id
        WHERE a.check_in_at < ?
        AND (
            a.check_out_at > ?
            OR a.check_out_at IS NULL
        )
    ";

    $params = [
        $startAt,
        $endAt,
        $endAt,
        $startAt
    ];

    if ($userId > 0) {
        $sql .= ' AND a.user_id = ?';
        $params[] = $userId;
    }

    if ($role !== '') {
        $sql .= ' AND u.role = ?';
        $params[] = $role;
    }

    $sql .= ' ORDER BY a.check_in_at DESC, a.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalSeconds = 0;
    $completed = 0;
    $open = 0;

    foreach ($rows as $row) {
        if ($row['check_out_at'] === null) {
            $open++;
        } else {
            $completed++;
            $totalSeconds += (int) $row['worked_seconds'];
        }
    }

    return [
        'rows' => $rows,
        'summary' => [
            'total_shifts' => count($rows),
            'completed_shifts' => $completed,
            'open_shifts' => $open,
            'total_seconds' => $totalSeconds,
            'total_duration' =>
            attendanceFormatDuration($totalSeconds)
        ]
    ];
}

/**
 * Chuẩn hóa thời gian từ giao diện.
 */
function attendanceNormalizeDateTime(
    string $value
): string {
    $value = str_replace('T', ' ', trim($value));

    if (strlen($value) === 16) {
        $value .= ':00';
    }

    $parsed = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $value
    );

    if (
        !$parsed ||
        $parsed->format('Y-m-d H:i:s') !== $value
    ) {
        throw new AttendanceException(
            'Thời gian không hợp lệ.'
        );
    }

    return $value;
}

/**
 * Điều chỉnh giờ công và lưu lịch sử.
 */
function attendanceManagerAdjust(
    PDO $pdo,
    int $actorId,
    int $attendanceId,
    string $newCheckIn,
    string $newCheckOut,
    string $reason
): array {
    attendanceRequireManager($pdo, $actorId);
    ensureAttendanceQrSchema($pdo);

    $reason = trim($reason);

    if (
        mb_strlen($reason, 'UTF-8') < 5 ||
        mb_strlen($reason, 'UTF-8') > 500
    ) {
        throw new AttendanceException(
            'Lý do phải có từ 5 đến 500 ký tự.'
        );
    }

    $newCheckIn = attendanceNormalizeDateTime(
        $newCheckIn
    );

    $newCheckOut = attendanceNormalizeDateTime(
        $newCheckOut
    );

    if ($newCheckOut <= $newCheckIn) {
        throw new AttendanceException(
            'Giờ ra ca phải sau giờ vào ca.'
        );
    }

    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            "SELECT user_id
             FROM employee_attendance
             WHERE id = ?"
        );

        $stmt->execute([$attendanceId]);

        $targetId = (int) $stmt->fetchColumn();

        if ($targetId <= 0) {
            throw new AttendanceException(
                'Không tìm thấy ca làm việc.'
            );
        }

        if ($actorId === $targetId) {
            throw new AttendanceException(
                'Không được tự điều chỉnh giờ công.'
            );
        }

        // Khóa tài khoản theo thứ tự ID.
        $ids = [$actorId, $targetId];
        sort($ids, SORT_NUMERIC);

        $accounts = [];

        $stmt = $pdo->prepare(
            "SELECT id, role, status
             FROM users
             WHERE id = ?
             FOR UPDATE"
        );

        foreach ($ids as $id) {
            $stmt->execute([$id]);

            $account = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            if (!$account) {
                throw new AttendanceException(
                    'Không tìm thấy tài khoản.'
                );
            }

            $accounts[$id] = $account;
        }

        $actor = $accounts[$actorId];
        $target = $accounts[$targetId];

        if (
            $actor['status'] !== 'active' ||
            !in_array(
                $actor['role'],
                ['admin', 'shift_manager'],
                true
            )
        ) {
            throw new AttendanceException(
                'Bạn không có quyền điều chỉnh.'
            );
        }

        if (
            $actor['role'] === 'shift_manager' &&
            !in_array(
                $target['role'],
                ['staff', 'kitchen'],
                true
            )
        ) {
            throw new AttendanceException(
                'Không có quyền điều chỉnh nhân viên này.'
            );
        }

        $stmt = $pdo->prepare(
            "SELECT *
             FROM employee_attendance
             WHERE id = ?
             AND user_id = ?
             FOR UPDATE"
        );

        $stmt->execute([$attendanceId, $targetId]);

        $old = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$old) {
            throw new AttendanceException(
                'Ca làm việc không tồn tại.'
            );
        }

        $serverNow = (string) $pdo
            ->query("SELECT NOW()")
            ->fetchColumn();

        if (
            $newCheckIn > $serverNow ||
            $newCheckOut > $serverNow
        ) {
            throw new AttendanceException(
                'Không được nhập thời gian trong tương lai.'
            );
        }

        // Không cho phép hai ca bị chồng thời gian.
        $stmt = $pdo->prepare(
            "SELECT id
             FROM employee_attendance
             WHERE user_id = ?
             AND id <> ?
             AND check_in_at < ?
             AND (
                 check_out_at IS NULL
                 OR check_out_at > ?
             )
             LIMIT 1
             FOR UPDATE"
        );

        $stmt->execute([
            $targetId,
            $attendanceId,
            $newCheckOut,
            $newCheckIn
        ]);

        if ($stmt->fetchColumn()) {
            throw new AttendanceException(
                'Thời gian bị trùng với ca làm việc khác.'
            );
        }

        if (
            $old['check_in_at'] === $newCheckIn &&
            $old['check_out_at'] === $newCheckOut
        ) {
            throw new AttendanceException(
                'Giờ công chưa có thay đổi.'
            );
        }

        $stmt = $pdo->prepare(
            "INSERT INTO attendance_adjustments (
                attendance_id,
                adjusted_by,
                old_check_in_at,
                old_check_out_at,
                new_check_in_at,
                new_check_out_at,
                reason
             ) VALUES (?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->execute([
            $attendanceId,
            $actorId,
            $old['check_in_at'],
            $old['check_out_at'],
            $newCheckIn,
            $newCheckOut,
            $reason
        ]);

        $stmt = $pdo->prepare(
            "UPDATE employee_attendance
             SET check_in_at = ?,
                 check_out_at = ?,
                 check_out_method = CASE
                     WHEN check_out_at IS NULL OR check_out_method = 'auto_missed' THEN 'manager_adjust'
                     ELSE check_out_method
                 END
             WHERE id = ?"
        );

        $stmt->execute([
            $newCheckIn,
            $newCheckOut,
            $attendanceId
        ]);

        $pdo->commit();

        return [
            'id' => $attendanceId,
            'check_in_at' => $newCheckIn,
            'check_out_at' => $newCheckOut,
            'reason' => $reason
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/**
 * Lịch sử điều chỉnh của một ca.
 */
function attendanceManagerAdjustmentHistory(
    PDO $pdo,
    int $actorId,
    int $attendanceId
): array {
    attendanceRequireManager($pdo, $actorId);
    ensureAttendanceQrSchema($pdo);

    $stmt = $pdo->prepare(
        "SELECT a.*,
                u.fullname AS adjusted_by_name, u.employee_code AS adjusted_by_code
         FROM attendance_adjustments a
         INNER JOIN users u
            ON u.id = a.adjusted_by
         WHERE a.attendance_id = ?
         ORDER BY a.created_at DESC, a.id DESC"
    );

    $stmt->execute([$attendanceId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
