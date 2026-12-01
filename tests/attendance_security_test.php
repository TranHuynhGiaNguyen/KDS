<?php

declare(strict_types=1);

require_once __DIR__ . '/database-safety.php';
require_once __DIR__ . '/http-login.php';

$pdo = kdsRequireTestDatabase();
kdsRequireHttpTestDatabase($pdo);

$base = 'http://localhost/KDS';
$personal = '/api/attendance.php';
$management = '/api/attendance-management.php';

$passed = 0;
$accounts = [];

function securityCheck(bool $condition, string $message): void
{
    global $passed;

    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $message);
    }

    $passed++;
    echo "[PASS] $message\n";
}

function securityRequest(
    string $path,
    string $cookie = '',
    ?array $data = null
): array {
    global $base;

    $ch = curl_init($base . $path);

    $headers = ['Accept: application/json'];

    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }

    if ($data !== null) {
        $headers[] =
            'Content-Type: application/x-www-form-urlencoded';

        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            http_build_query($data)
        );
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => $headers
    ]);

    try {
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($body === false) {
            throw new RuntimeException(curl_error($ch));
        }

        return [
            'status' => $status,
            'json' => json_decode($body, true)
        ];
    } finally {
        curl_close($ch);
    }
}

function securityExpect(
    array $response,
    int $status,
    bool $success,
    string $message
): void {
    securityCheck(
        $response['status'] === $status &&
            is_array($response['json']) &&
            ($response['json']['success'] ?? null) === $success,
        $message . ' (HTTP ' . $response['status'] . ')'
    );
}

function securityCsrf(string $cookie): string
{
    global $base;

    $ch = curl_init(
        $base . '/index.php?page=attendance'
    );

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => ['Cookie: ' . $cookie]
    ]);

    try {
        $html = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (
            $status !== 200 ||
            !is_string($html) ||
            !preg_match(
                '/data-csrf\s*=\s*"([a-f0-9]{64})"/i',
                $html,
                $matches
            )
        ) {
            throw new RuntimeException(
                'Cannot obtain attendance CSRF token.'
            );
        }

        return $matches[1];
    } finally {
        curl_close($ch);
    }
}

function securityPost(
    string $path,
    array $account,
    array $data
): array {
    $data['csrf_token'] = $account['csrf'];

    return securityRequest(
        $path,
        $account['cookie'],
        $data
    );
}

echo "\n===== ATTENDANCE SECURITY TEST =====\n";

try {
    // Create isolated temporary accounts.
    $stmt = $pdo->prepare(
        "INSERT INTO users
         (username, password, fullname, role, status)
         VALUES (?, ?, ?, ?, 'active')"
    );

    foreach (
        ['admin', 'shift_manager', 'staff', 'kitchen']
        as $role
    ) {
        $username = 'att_sec_' . bin2hex(random_bytes(6));
        $password = bin2hex(random_bytes(16));

        $stmt->execute([
            $username,
            password_hash($password, PASSWORD_DEFAULT),
            'Attendance Security ' . $role,
            $role
        ]);

        $accounts[$role] = [
            'id' => (int) $pdo->lastInsertId()
        ];

        $cookie = kdsTestHttpLogin(
            $base,
            $username,
            $password
        );

        if ($cookie === '') {
            throw new RuntimeException(
                'Cannot login temporary account: ' . $role
            );
        }

        $accounts[$role]['cookie'] = $cookie;
        $accounts[$role]['csrf'] = securityCsrf($cookie);
    }

    $admin = $accounts['admin'];
    $manager = $accounts['shift_manager'];
    $staff = $accounts['staff'];
    $kitchen = $accounts['kitchen'];

    // 01. Anonymous request.
    securityExpect(
        securityRequest($personal),
        401,
        false,
        'Anonymous attendance access rejected'
    );

    // 02. Staff cannot manage attendance.
    securityExpect(
        securityRequest(
            $management . '?action=overview',
            $staff['cookie']
        ),
        403,
        false,
        'Staff management access rejected'
    );

    // 03. Kitchen cannot manage attendance.
    securityExpect(
        securityRequest(
            $management . '?action=overview',
            $kitchen['cookie']
        ),
        403,
        false,
        'Kitchen management access rejected'
    );

    // 04. Missing and invalid CSRF.
    securityExpect(
        securityRequest(
            $personal,
            $staff['cookie'],
            ['action' => 'check_in']
        ),
        403,
        false,
        'Missing CSRF rejected'
    );

    securityExpect(
        securityRequest(
            $management,
            $admin['cookie'],
            [
                'action' => 'adjust',
                'csrf_token' => 'invalid'
            ]
        ),
        403,
        false,
        'Invalid management CSRF rejected'
    );

    // 05. Reject removed manual check-in & verify QR/PIN duplicate checks.
    securityExpect(
        securityPost(
            $personal,
            $staff,
            ['action' => 'check_in']
        ),
        403,
        false,
        'Manual check-in endpoint disabled (403)'
    );

    securityExpect(
        securityPost(
            $personal,
            $staff,
            ['action' => 'check_out']
        ),
        403,
        false,
        'Manual check-out endpoint disabled (403)'
    );

    $qrChallenge = securityPost(
        $personal,
        $staff,
        ['action' => 'create_qr_challenge', 'intent' => 'check_in']
    );

    if (
        $qrChallenge['status'] !== 200 ||
        ($qrChallenge['json']['success'] ?? false) !== true ||
        empty($qrChallenge['json']['data']['challenge_id'])
    ) {
        throw new RuntimeException(
            'Cannot create QR attendance challenge.'
        );
    }

    securityCheck(
        !isset($qrChallenge['json']['data']['token'])
            && !isset($qrChallenge['json']['data']['pin_code']),
        'Phone API create_qr_challenge does not expose token or PIN'
    );

    securityExpect(
        securityRequest(
            $management . '?action=qr_queue',
            $staff['cookie']
        ),
        403,
        false,
        'Staff cannot inspect POS QR queue'
    );

    $posQueue = securityRequest(
        $management . '?action=qr_queue',
        $manager['cookie']
    );
    $queueItems = $posQueue['json']['data']['items'] ?? [];
    $foundPin = '';
    foreach ($queueItems as $item) {
        if ((int) ($item['challenge_id'] ?? 0) === (int) $qrChallenge['json']['data']['challenge_id']) {
            $foundPin = (string) ($item['pin_code'] ?? '');
            break;
        }
    }

    if ($foundPin === '') {
        throw new RuntimeException(
            'Manager POS QR queue did not receive staff challenge PIN.'
        );
    }

    $pinRes = securityPost(
        $personal,
        $staff,
        [
            'action' => 'verify_pin_challenge',
            'challenge_id' => (string) $qrChallenge['json']['data']['challenge_id'],
            'pin_code' => $foundPin
        ]
    );

    if (
        $pinRes['status'] !== 200 ||
        ($pinRes['json']['success'] ?? false) !== true
    ) {
        throw new RuntimeException(
            'Cannot verify staff PIN challenge.'
        );
    }

    securityExpect(
        securityPost(
            $personal,
            $staff,
            ['action' => 'create_qr_challenge', 'intent' => 'check_in']
        ),
        409,
        false,
        'Duplicate check-in QR challenge rejected'
    );

    // 06. Checkout QR challenge without check-in rejected.
    securityExpect(
        securityPost(
            $personal,
            $kitchen,
            ['action' => 'create_qr_challenge', 'intent' => 'check_out']
        ),
        409,
        false,
        'Checkout without check-in rejected'
    );

    // Prepare historical shifts using database time.
    $pdo->prepare(
        "UPDATE employee_attendance
         SET check_in_at = NOW() - INTERVAL 10 HOUR,
             check_out_at = NOW() - INTERVAL 9 HOUR
         WHERE user_id = ?
         AND check_out_at IS NULL"
    )->execute([$staff['id']]);

    $stmt = $pdo->prepare(
        "INSERT INTO employee_attendance
         (user_id, check_in_at, check_out_at)
         VALUES (
            ?,
            NOW() - INTERVAL 6 HOUR,
            NOW() - INTERVAL 5 HOUR
         )"
    );

    $stmt->execute([$admin['id']]);
    $adminShift = (int) $pdo->lastInsertId();

    $stmt->execute([$staff['id']]);
    $staffShift = (int) $pdo->lastInsertId();

    $times = $pdo->query(
        "SELECT
            NOW() - INTERVAL 4 HOUR AS start_at,
            NOW() - INTERVAL 3 HOUR AS end_at,
            NOW() + INTERVAL 1 HOUR AS future_start,
            NOW() + INTERVAL 2 HOUR AS future_end,
            NOW() - INTERVAL 10 HOUR AS overlap_start,
            NOW() - INTERVAL 9 HOUR AS overlap_end"
    )->fetch(PDO::FETCH_ASSOC);

    $adjust = [
        'action' => 'adjust',
        'attendance_id' => $staffShift,
        'check_in_at' => $times['start_at'],
        'check_out_at' => $times['end_at'],
        'reason' => 'Attendance security test'
    ];

    // 07. Admin cannot adjust own attendance.
    securityExpect(
        securityPost(
            $management,
            $admin,
            array_replace($adjust, [
                'attendance_id' => $adminShift
            ])
        ),
        422,
        false,
        'Admin self-adjustment rejected'
    );

    // 08. Manager cannot adjust Admin.
    securityExpect(
        securityPost(
            $management,
            $manager,
            array_replace($adjust, [
                'attendance_id' => $adminShift
            ])
        ),
        422,
        false,
        'Manager adjusting Admin rejected'
    );

    // 09. Future attendance.
    securityExpect(
        securityPost(
            $management,
            $admin,
            array_replace($adjust, [
                'check_in_at' => $times['future_start'],
                'check_out_at' => $times['future_end']
            ])
        ),
        422,
        false,
        'Future attendance rejected'
    );

    // 10. Overlapping shifts.
    securityExpect(
        securityPost(
            $management,
            $admin,
            array_replace($adjust, [
                'check_in_at' => $times['overlap_start'],
                'check_out_at' => $times['overlap_end']
            ])
        ),
        422,
        false,
        'Overlapping shifts rejected'
    );

    // 11. Missing adjustment reason.
    securityExpect(
        securityPost(
            $management,
            $admin,
            array_replace($adjust, ['reason' => ''])
        ),
        422,
        false,
        'Missing adjustment reason rejected'
    );

    // Create a valid adjustment for audit testing.
    securityExpect(
        securityPost($management, $admin, $adjust),
        200,
        true,
        'Valid adjustment accepted'
    );

    $auditCount = $pdo->prepare(
        "SELECT COUNT(*)
         FROM attendance_adjustments
         WHERE attendance_id = ?"
    );

    $auditCount->execute([$staffShift]);
    $before = (int) $auditCount->fetchColumn();

    securityCheck(
        $before === 1,
        'Valid adjustment creates one audit record'
    );

    // 12. Attempt to delete adjustment history.
    securityExpect(
        securityPost(
            $management,
            $admin,
            [
                'action' => 'delete_history',
                'attendance_id' => $staffShift
            ]
        ),
        400,
        false,
        'Delete history action rejected'
    );

    $auditCount->execute([$staffShift]);

    securityCheck(
        (int) $auditCount->fetchColumn() === $before,
        'Adjustment history remains intact'
    );

    // 13. Attempt to check in for another employee via forged user_id.
    $forgedRes = securityPost(
        $personal,
        $staff,
        [
            'action' => 'create_qr_challenge',
            'intent' => 'check_in',
            'user_id' => $kitchen['id']
        ]
    );

    securityExpect(
        $forgedRes,
        200,
        true,
        'QR challenge uses authenticated account'
    );

    $posQueue2 = securityRequest(
        $management . '?action=qr_queue',
        $admin['cookie']
    );
    $foundPin2 = '';
    foreach (($posQueue2['json']['data']['items'] ?? []) as $item) {
        if ((int) ($item['challenge_id'] ?? 0) === (int) ($forgedRes['json']['data']['challenge_id'] ?? 0)) {
            $foundPin2 = (string) ($item['pin_code'] ?? '');
            break;
        }
    }

    $forgedPinRes = securityPost(
        $personal,
        $staff,
        [
            'action' => 'verify_pin_challenge',
            'challenge_id' => (string) ($forgedRes['json']['data']['challenge_id'] ?? ''),
            'pin_code' => $foundPin2,
            'user_id' => $kitchen['id']
        ]
    );

    securityExpect(
        $forgedPinRes,
        200,
        true,
        'PIN verification uses authenticated account'
    );

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM employee_attendance
         WHERE user_id = ?
         AND check_out_at IS NULL"
    );

    $stmt->execute([$kitchen['id']]);
    $kitchenOpen = (int) $stmt->fetchColumn();

    $stmt->execute([$staff['id']]);
    $staffOpen = (int) $stmt->fetchColumn();

    securityCheck(
        $kitchenOpen === 0 && $staffOpen === 1,
        'Forged employee ID cannot check in for others'
    );

    // 14. Inactive account with existing session.
    $pdo->prepare(
        "UPDATE users SET status = 'inactive'
         WHERE id = ?"
    )->execute([$staff['id']]);

    securityExpect(
        securityRequest($personal, $staff['cookie']),
        403,
        false,
        'Inactive account access rejected'
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Remove only records owned by temporary accounts.
    foreach ($accounts as $account) {
        $id = $account['id'];

        $pdo->prepare(
            "DELETE a FROM attendance_adjustments a
             INNER JOIN employee_attendance e
                 ON e.id = a.attendance_id
             WHERE e.user_id = ?"
        )->execute([$id]);
    }

    foreach ($accounts as $account) {
        $id = $account['id'];

        $pdo->prepare(
            "DELETE FROM employee_attendance
             WHERE user_id = ?"
        )->execute([$id]);

        $pdo->prepare(
            "DELETE FROM users WHERE id = ?"
        )->execute([$id]);
    }

    echo "[INFO] Temporary attendance records and users removed.\n";
}

echo "\nTotal passed: $passed/24\n";

if ($passed !== 24) {
    throw new RuntimeException(
        'Unexpected number of security checks.'
    );
}

echo "[PASS] Attendance security tests completed.\n";
