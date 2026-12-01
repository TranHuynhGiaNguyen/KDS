<?php
declare(strict_types=1);

require_once __DIR__ . '/database-safety.php';

$pdo = kdsRequireTestDatabase();

require_once __DIR__ . '/../includes/attendance-export.php';

$ids = [];
$passed = 0;

function businessCheck(bool $ok, string $message): void
{
    global $passed;

    if (!$ok) {
        throw new RuntimeException('[FAIL] ' . $message);
    }

    $passed++;
    echo "[PASS] $message\n";
}

try {
    $stmt = $pdo->prepare(
        "INSERT INTO users
         (username, password, fullname, role, status)
         VALUES (?, ?, ?, ?, 'active')"
    );

    foreach (['admin', 'staff'] as $role) {
        $stmt->execute([
            'att_biz_' . bin2hex(random_bytes(6)),
            password_hash(
                bin2hex(random_bytes(16)),
                PASSWORD_DEFAULT
            ),
            'Attendance Business ' . $role,
            $role
        ]);

        $ids[$role] = (int) $pdo->lastInsertId();
    }

    $admin = $ids['admin'];
    $staff = $ids['staff'];

    $stmt = $pdo->prepare(
        "INSERT INTO employee_attendance
         (user_id, check_in_at, check_out_at)
         VALUES (?, ?, ?)"
    );

    // Overnight shift: 4 hours.
    $stmt->execute([
        $staff,
        '2020-11-01 22:00:00',
        '2020-11-02 02:00:00'
    ]);

    $report = attendanceManagerReport(
        $pdo, $admin,
        '2020-11-01', '2020-11-02', $staff
    );

    businessCheck(
        $report['summary']['total_seconds'] === 14400,
        'Overnight shift equals 4 hours'
    );

    // First day: 2 hours.
    $report = attendanceManagerReport(
        $pdo, $admin,
        '2020-11-01', '2020-11-01', $staff
    );

    businessCheck(
        $report['summary']['total_seconds'] === 7200,
        'First day receives 2 overnight hours'
    );

    // Second day: 2 hours.
    $report = attendanceManagerReport(
        $pdo, $admin,
        '2020-11-02', '2020-11-02', $staff
    );

    businessCheck(
        $report['summary']['total_seconds'] === 7200,
        'Second day receives 2 overnight hours'
    );

    // Two additional shifts: 3 + 5 hours.
    $stmt->execute([
        $staff,
        '2020-11-02 08:00:00',
        '2020-11-02 11:00:00'
    ]);

    $stmt->execute([
        $staff,
        '2020-11-02 13:00:00',
        '2020-11-02 18:00:00'
    ]);

    $report = attendanceManagerReport(
        $pdo, $admin,
        '2020-11-02', '2020-11-02', $staff
    );

    businessCheck(
        $report['summary']['total_seconds'] === 36000 &&
        $report['summary']['total_shifts'] === 3,
        'Multiple shifts total 10 hours on second day'
    );

    // Forgotten checkout.
    $stmt->execute([
        $staff,
        '2020-11-03 08:00:00',
        null
    ]);

    $openId = (int) $pdo->lastInsertId();

    $open = attendanceGetOpenShift($pdo, $staff);

    businessCheck(
        $open !== null &&
        (int) $open['id'] === $openId,
        'Forgotten checkout remains open'
    );

    $report = attendanceManagerReport(
        $pdo, $admin,
        '2020-11-01', '2020-11-03', $staff
    );

    businessCheck(
        $report['summary']['total_seconds'] === 43200 &&
        $report['summary']['open_shifts'] === 1,
        'Open shift excluded from completed hours'
    );

    // Manager resolves forgotten checkout.
    attendanceManagerAdjust(
        $pdo, $admin, $openId,
        '2020-11-03 08:00:00',
        '2020-11-03 16:00:00',
        'Forgotten checkout correction test'
    );

    businessCheck(
        attendanceGetOpenShift($pdo, $staff) === null,
        'Forgotten checkout resolved'
    );

    $history = attendanceManagerAdjustmentHistory(
        $pdo, $admin, $openId
    );

    businessCheck(
        count($history) === 1 &&
        $history[0]['old_check_out_at'] === null &&
        $history[0]['new_check_out_at'] ===
            '2020-11-03 16:00:00',
        'Forgotten checkout audit preserved'
    );

    $report = attendanceManagerReport(
        $pdo, $admin,
        '2020-11-01', '2020-11-03', $staff
    );

    businessCheck(
        $report['summary']['total_seconds'] === 72000 &&
        $report['summary']['completed_shifts'] === 4 &&
        $report['summary']['open_shifts'] === 0,
        'Final report equals 20 hours across 4 shifts'
    );

    // Excel reconciliation.
    $book = attendanceBuildSpreadsheet(
        $pdo, $admin,
        '2020-11-01', '2020-11-03', $staff
    );

    $sheet = $book->getSheet(0);

    businessCheck(
        $book->getSheetCount() === 3 &&
        (int) $sheet->getCell('D5')->getValue() === 3 &&
        (int) $sheet->getCell('E5')->getValue() === 4 &&
        abs(
            (float) $sheet->getCell('H5')->getValue()
            * 86400 - 72000
        ) < 0.001 &&
        abs(
            (float) $sheet->getCell('H6')->getValue()
            * 86400 - 72000
        ) < 0.001,
        'Excel summary matches report: 3 days, 4 shifts, 20 hours'
    );

    $book->disconnectWorksheets();

} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    foreach ($ids as $id) {
        $pdo->prepare(
            "DELETE a FROM attendance_adjustments a
             INNER JOIN employee_attendance e
             ON e.id = a.attendance_id
             WHERE e.user_id = ?"
        )->execute([$id]);
    }

    foreach ($ids as $id) {
        $pdo->prepare(
            "DELETE FROM employee_attendance
             WHERE user_id = ?"
        )->execute([$id]);

        $pdo->prepare(
            "DELETE FROM users WHERE id = ?"
        )->execute([$id]);
    }

    echo "[INFO] Temporary test records removed.\n";
}

echo "\nTotal passed: $passed/10\n";

if ($passed !== 10) {
    throw new RuntimeException('Unexpected test count.');
}

echo "[PASS] Attendance business tests completed.\n";