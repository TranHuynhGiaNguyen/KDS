<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance-qr.php';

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

    // GET: đọc dữ liệu cá nhân hoặc trạng thái phiên QR.
    if ($method === 'GET') {
        $action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';

        if ($action === 'challenge_status') {
            $challengeId = filter_var(
                $_GET['challenge_id'] ?? 0,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($challengeId === false) {
                attendanceResponse(false, 'Mã phiên QR không hợp lệ.', [], 400);
            }

            attendanceResponse(
                true,
                'Lấy trạng thái phiên QR thành công.',
                attendanceGetUserChallengeStatus($pdo, $userId, (int) $challengeId)
            );
        }

        $openShift = attendanceGetOpenShift($pdo, $userId);
        attendanceResponse(
            true,
            'Lấy dữ liệu thành công.',
            [
                'open_shift' => $openShift,
                'open_shift_is_stale' => $openShift ? attendanceIsShiftStale($pdo, $openShift) : false,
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

    if ($action === 'create_qr_challenge') {
        $intent = is_string($_POST['intent'] ?? null) ? trim($_POST['intent']) : '';
        $challenge = attendanceCreateQrChallenge($pdo, $userId, $intent);

        // Không trả token QR / mã 6 số về điện thoại nhân viên;
        // QR và 6 số chỉ hiển thị trên màn hình máy POS (Admin / Quản lý ca).
        attendanceResponse(
            true,
            'Đã gửi yêu cầu chấm công QR lên màn hình POS (hiệu lực 30 giây).',
            [
                'challenge_id'   => $challenge['challenge_id'],
                'intent'         => $challenge['intent'],
                'window_seconds' => $challenge['window_seconds'],
                'expires_in'     => $challenge['expires_in'],
            ]
        );
    }

    if ($action === 'cancel_qr_challenge') {
        $challengeId = filter_var(
            $_POST['challenge_id'] ?? 0,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );
        if ($challengeId === false) {
            attendanceResponse(false, 'Phiên chấm công không hợp lệ.', [], 400);
        }

        attendanceCancelQrChallenge($pdo, $userId, (int) $challengeId);

        attendanceResponse(true, 'Đã hủy yêu cầu chấm công QR.', []);
    }

    if ($action === 'verify_pin_challenge') {
        $challengeId = filter_var(
            $_POST['challenge_id'] ?? 0,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );
        $pinCode = is_string($_POST['pin_code'] ?? null) ? $_POST['pin_code'] : '';

        if ($challengeId === false) {
            attendanceResponse(false, 'Phiên chấm công không hợp lệ.', [], 400);
        }

        $res = attendanceVerifyPinChallenge($pdo, $userId, (int) $challengeId, $pinCode);

        attendanceResponse(
            true,
            $res['action_taken'] === 'check_in'
                ? 'Xác nhận vào ca bằng mã 6 số thành công!'
                : 'Xác nhận ra ca bằng mã 6 số thành công!',
            $res
        );
    }

    if (in_array($action, ['check_in', 'check_out'], true)) {
        attendanceResponse(
            false,
            'Chấm công thủ công đã được loại bỏ. Vui lòng quét mã QR bằng điện thoại hoặc dùng mã 6 chữ số.',
            [],
            403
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
