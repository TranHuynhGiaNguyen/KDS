<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function attendanceResponse(
    bool $success,
    string $message,
    array $data = [],
    int $status = 200
): void {
    http_response_code($status);

    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

if (!isLoggedIn()) {
    attendanceResponse(
        false,
        'Vui lòng đăng nhập.',
        [],
        401
    );
}

$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    attendanceResponse(
        false,
        'Phiên đăng nhập không hợp lệ.',
        [],
        401
    );
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');

    attendanceResponse(
        false,
        'Phương thức không hợp lệ.',
        [],
        405
    );
}

try {
    $pdo = attendanceDb();

    // Kiểm tra quyền và trạng thái tài khoản
    // trực tiếp từ database.
    $stmt = $pdo->prepare(
        "SELECT id, role, status
         FROM users
         WHERE id = ?
         LIMIT 1"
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
        attendanceResponse(
            false,
            'Bạn không có quyền chấm công.',
            [],
            403
        );
    }

    // GET: chỉ đọc dữ liệu cá nhân.
    if ($method === 'GET') {
        attendanceResponse(
            true,
            'Lấy dữ liệu thành công.',
            [
                'open_shift' => attendanceGetOpenShift(
                    $pdo,
                    $userId
                ),
                'history' => attendanceGetHistory(
                    $pdo,
                    $userId
                )
            ]
        );
    }

    // POST: bắt buộc kiểm tra CSRF.
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $requestToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($sessionToken) ||
        !is_string($requestToken) ||
        $sessionToken === '' ||
        $requestToken === '' ||
        !hash_equals($sessionToken, $requestToken)
    ) {
        attendanceResponse(
            false,
            'CSRF token không hợp lệ.',
            [],
            403
        );
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'check_in') {
        $shift = attendanceCheckIn($pdo, $userId);

        attendanceResponse(
            true,
            'Chấm công vào ca thành công!',
            ['shift' => $shift]
        );
    }

    if ($action === 'check_out') {
        $shift = attendanceCheckOut($pdo, $userId);

        attendanceResponse(
            true,
            'Chấm công ra ca thành công!',
            ['shift' => $shift]
        );
    }

    attendanceResponse(
        false,
        'Thao tác không hợp lệ.',
        [],
        400
    );
} catch (AttendanceException $e) {
    attendanceResponse(
        false,
        $e->getMessage(),
        [],
        409
    );
} catch (Throwable $e) {
    error_log(
        'Attendance API: ' . $e->getMessage()
    );

    attendanceResponse(
        false,
        'Không thể xử lý chấm công. Vui lòng thử lại.',
        [],
        500
    );
}
