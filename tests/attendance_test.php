<?php

declare(strict_types=1);

require_once __DIR__ . '/database-safety.php';

$pdo = kdsRequireTestDatabase();

require_once __DIR__ . '/../includes/attendance.php';

$passed = 0;
$userId = null;

function attendanceTest(
    bool $condition,
    string $message
): void {
    global $passed;

    if (!$condition) {
        throw new RuntimeException(
            '[FAIL] ' . $message
        );
    }

    $passed++;

    echo '[PASS] ' . $message . PHP_EOL;
}

function attendanceExpectRejected(
    callable $callback,
    string $message
): void {
    try {
        $callback();
    } catch (AttendanceException $e) {
        attendanceTest(true, $message);
        return;
    }

    attendanceTest(false, $message);
}

echo "===== ATTENDANCE TEST =====\n";

try {
    $stmt = $pdo->prepare(
        "INSERT INTO users (
            username,
            password,
            fullname,
            role,
            status
         ) VALUES (?, ?, ?, 'staff', 'active')"
    );

    $stmt->execute([
        'att_test_' . bin2hex(random_bytes(6)),
        password_hash(
            bin2hex(random_bytes(16)),
            PASSWORD_DEFAULT
        ),
        'Attendance Test User'
    ]);

    $userId = (int) $pdo->lastInsertId();

    attendanceTest(
        attendanceGetOpenShift($pdo, $userId) === null,
        'New employee has no open shift'
    );

    attendanceExpectRejected(
        fn() => attendanceCheckOut($pdo, $userId),
        'Cannot check out before check in'
    );

    $shift = attendanceCheckIn($pdo, $userId);

    attendanceTest(
        !empty($shift['id']) &&
            $shift['check_out_at'] === null,
        'Check in successfully'
    );

    attendanceExpectRejected(
        fn() => attendanceCheckIn($pdo, $userId),
        'Duplicate check in rejected'
    );

    $current = attendanceGetOpenShift(
        $pdo,
        $userId
    );

    attendanceTest(
        $current !== null &&
            $current['id'] === $shift['id'],
        'Open shift persisted in database'
    );

    // Giả lập ca đã làm việc 8 giờ.
    $stmt = $pdo->prepare(
        "UPDATE employee_attendance
         SET check_in_at = NOW() - INTERVAL 8 HOUR
         WHERE id = ?
         AND user_id = ?"
    );

    $stmt->execute([
        $shift['id'],
        $userId
    ]);

    $closed = attendanceCheckOut(
        $pdo,
        $userId
    );

    attendanceTest(
        $closed['check_out_at'] !== null,
        'Check out successfully'
    );

    attendanceTest(
        (int) $closed['worked_seconds'] >= 28800 &&
            (int) $closed['worked_seconds'] <= 28810,
        'Working duration calculated correctly'
    );

    attendanceTest(
        attendanceGetOpenShift($pdo, $userId) === null,
        'Closed shift no longer active'
    );

    attendanceExpectRejected(
        fn() => attendanceCheckOut($pdo, $userId),
        'Duplicate check out rejected'
    );

    $second = attendanceCheckIn(
        $pdo,
        $userId
    );

    attendanceTest(
        $second['id'] !== $shift['id'],
        'Employee can start another shift'
    );

    attendanceCheckOut($pdo, $userId);

    $history = attendanceGetHistory(
        $pdo,
        $userId
    );

    attendanceTest(
        count($history) === 2,
        'Personal attendance history correct'
    );

    attendanceTest(
        attendanceFormatDuration(30600) === '08:30:00',
        'Duration formatting correct'
    );

    $stmt = $pdo->prepare(
        "UPDATE users
         SET status = 'inactive'
         WHERE id = ?"
    );

    $stmt->execute([$userId]);

    attendanceExpectRejected(
        fn() => attendanceCheckIn($pdo, $userId),
        'Inactive employee cannot check in'
    );

    attendanceTest(
        !$pdo->inTransaction(),
        'No unfinished database transaction'
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($userId !== null) {
        $stmt = $pdo->prepare(
            "DELETE FROM employee_attendance
             WHERE user_id = ?"
        );

        $stmt->execute([$userId]);

        $stmt = $pdo->prepare(
            "DELETE FROM users WHERE id = ?"
        );

        $stmt->execute([$userId]);
    }

    echo "[INFO] Temporary test records removed.\n";
}

echo "\nTotal passed: $passed/14\n";
echo "[PASS] Attendance backend tests completed.\n";
