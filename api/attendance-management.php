<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance-management.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function attendanceManagementResponse(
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

function attendanceManagementInput(
    array $source,
    string $key,
    string $default = ''
): string {
    $value = $source[$key] ?? $default;

    if (!is_string($value)) {
        throw new AttendanceException(
            'Dữ liệu đầu vào không hợp lệ.'
        );
    }

    return $value;
}

function attendanceManagementId(
    array $source,
    string $key,
    int $default = 0
): int {
    $value = attendanceManagementInput(
        $source,
        $key,
        (string) $default
    );

    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0]]
    );

    if ($id === false) {
        throw new AttendanceException(
            'Mã định danh không hợp lệ.'
        );
    }

    return $id;
}

if (!isLoggedIn()) {
    attendanceManagementResponse(
        false,
        'Vui lòng đăng nhập.',
        [],
        401
    );
}

$actorId = (int) ($_SESSION['user_id'] ?? 0);

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');

    attendanceManagementResponse(
        false,
        'Phương thức không hợp lệ.',
        [],
        405
    );
}

try {
    $pdo = attendanceDb();

    try {
        attendanceRequireManager($pdo, $actorId);
    } catch (AttendanceException $e) {
        attendanceManagementResponse(
            false,
            $e->getMessage(),
            [],
            403
        );
    }

    if ($method === 'GET') {
        $action = attendanceManagementInput(
            $_GET,
            'action',
            'overview'
        );

        if ($action === 'overview') {
            attendanceManagementResponse(
                true,
                'Lấy dữ liệu thành công.',
                attendanceManagerOverview($pdo, $actorId)
            );
        }

        if ($action === 'report') {
            $today = (string) $pdo
                ->query("SELECT CURDATE()")
                ->fetchColumn();

            $data = attendanceManagerReport(
                $pdo,
                $actorId,
                attendanceManagementInput(
                    $_GET,
                    'from',
                    $today
                ),
                attendanceManagementInput(
                    $_GET,
                    'to',
                    $today
                ),
                attendanceManagementId(
                    $_GET,
                    'user_id'
                ),
                attendanceManagementInput(
                    $_GET,
                    'role'
                )
            );

            attendanceManagementResponse(
                true,
                'Lấy báo cáo thành công.',
                $data
            );
        }

        if ($action === 'adjustment_history') {
            $data = attendanceManagerAdjustmentHistory(
                $pdo,
                $actorId,
                attendanceManagementId(
                    $_GET,
                    'attendance_id'
                )
            );

            attendanceManagementResponse(
                true,
                'Lấy lịch sử thành công.',
                ['rows' => $data]
            );
        }

        if ($action === 'qr_queue') {
            attendanceManagementResponse(
                true,
                'Lấy danh sách QR chấm công POS thành công.',
                ['items' => attendanceManagerGetQrQueue($pdo, $actorId)]
            );
        }
    }

    if ($method === 'POST') {
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        $requestToken = $_POST['csrf_token'] ?? '';

        if (
            !is_string($sessionToken) ||
            !is_string($requestToken) ||
            $sessionToken === '' ||
            $requestToken === '' ||
            !hash_equals($sessionToken, $requestToken)
        ) {
            attendanceManagementResponse(
                false,
                'CSRF token không hợp lệ.',
                [],
                403
            );
        }

        $action = attendanceManagementInput(
            $_POST,
            'action'
        );

        if ($action === 'adjust') {
            $data = attendanceManagerAdjust(
                $pdo,
                $actorId,
                attendanceManagementId(
                    $_POST,
                    'attendance_id'
                ),
                attendanceManagementInput(
                    $_POST,
                    'check_in_at'
                ),
                attendanceManagementInput(
                    $_POST,
                    'check_out_at'
                ),
                attendanceManagementInput(
                    $_POST,
                    'reason'
                )
            );

            attendanceManagementResponse(
                true,
                'Điều chỉnh giờ công thành công.',
                $data
            );
        }
    }

    attendanceManagementResponse(
        false,
        'Thao tác không hợp lệ.',
        [],
        400
    );
} catch (AttendanceException $e) {
    attendanceManagementResponse(
        false,
        $e->getMessage(),
        [],
        422
    );
} catch (Throwable $e) {
    error_log(
        'Attendance management: ' . $e->getMessage()
    );

    attendanceManagementResponse(
        false,
        'Không thể xử lý yêu cầu.',
        [],
        500
    );
}
