<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance-schedule.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function scheduleApiResponse(bool $success, string $message, array $data = [], int $status = 200): void
{
    http_response_code($status);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isLoggedIn()) {
    scheduleApiResponse(false, 'Vui lòng đăng nhập.', [], 401);
}

$actorId = (int) ($_SESSION['user_id'] ?? 0);
if ($actorId <= 0) {
    scheduleApiResponse(false, 'Phiên đăng nhập không hợp lệ.', [], 401);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    scheduleApiResponse(false, 'Phương thức không hợp lệ.', [], 405);
}

try {
    $pdo = attendanceDb();

    if ($method === 'GET') {
        $action = is_string($_GET['action'] ?? null) ? trim($_GET['action']) : 'schedule';
        if ($action !== 'schedule') {
            scheduleApiResponse(false, 'Hành động không hợp lệ.', [], 400);
        }

        $mode = is_string($_GET['mode'] ?? null) ? trim($_GET['mode']) : 'day';
        $date = is_string($_GET['date'] ?? null) ? trim($_GET['date']) : '';
        $data = scheduleGetViewData($pdo, $actorId, $mode, $date);

        scheduleApiResponse(true, 'Tải lịch làm việc thành công.', $data);
    }

    // POST: Kiểm tra CSRF và chỉ cho phép Quản trị viên / Quản lý ca chỉnh sửa
    $rawBody = (string) file_get_contents('php://input');
    $payload = $_POST;
    if ($payload === [] && $rawBody !== '' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }

    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $requestToken = $payload['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (
        !is_string($sessionToken) ||
        !is_string($requestToken) ||
        $sessionToken === '' ||
        $requestToken === '' ||
        !hash_equals($sessionToken, $requestToken)
    ) {
        scheduleApiResponse(false, 'CSRF token không hợp lệ.', [], 403);
    }

    try {
        scheduleRequireManager($pdo, $actorId);
    } catch (AttendanceException $e) {
        scheduleApiResponse(false, $e->getMessage(), [], 403);
    }

    $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';

    if ($action === 'create_shift') {
        $workDates = $payload['work_dates'] ?? null;
        if (is_array($workDates) && $workDates !== []) {
            $res = scheduleCreateBatchShifts($pdo, $actorId, $workDates, $payload);
            scheduleApiResponse(true, 'Đã phân ' . $res['count'] . ' ca làm việc.', $res);
        }

        $shift = scheduleCreateShift($pdo, $actorId, $payload);
        scheduleApiResponse(true, 'Đã thêm ca làm việc thành công.', ['shift' => $shift]);
    }

    if ($action === 'update_shift') {
        $shiftId = (int) ($payload['id'] ?? $payload['shift_id'] ?? 0);
        $shift   = scheduleUpdateShift($pdo, $actorId, $shiftId, $payload);
        scheduleApiResponse(true, 'Đã cập nhật ca làm việc.', ['shift' => $shift]);
    }

    if ($action === 'delete_shift') {
        $shiftId = (int) ($payload['id'] ?? $payload['shift_id'] ?? 0);
        $res     = scheduleDeleteShift($pdo, $actorId, $shiftId);
        scheduleApiResponse(true, 'Đã xóa ca làm việc.', $res);
    }

    if ($action === 'copy_previous') {
        $mode = is_string($payload['mode'] ?? null) ? trim($payload['mode']) : 'day';
        $date = is_string($payload['date'] ?? null) ? trim($payload['date']) : scheduleTodayDate();
        $res  = scheduleCopyPrevious($pdo, $actorId, $mode, $date);
        scheduleApiResponse(
            true,
            'Đã sao chép ' . $res['copied'] . ' ca làm' . ($res['skipped'] > 0 ? ' (bỏ qua ' . $res['skipped'] . ' ca trùng giờ).' : '.'),
            $res
        );
    }

    if ($action === 'save_targets') {
        $targets = $payload['targets'] ?? [];
        if (!is_array($targets)) {
            scheduleApiResponse(false, 'Dữ liệu định mức không hợp lệ.', [], 422);
        }
        $saved = scheduleSaveTargets($pdo, $actorId, $targets);
        scheduleApiResponse(true, 'Đã lưu định mức nhân sự theo giờ.', ['targets' => $saved]);
    }

    scheduleApiResponse(false, 'Hành động không hợp lệ.', [], 400);
} catch (AttendanceException $e) {
    scheduleApiResponse(false, $e->getMessage(), [], 422);
} catch (Throwable $e) {
    error_log('Attendance schedule API error: ' . $e->getMessage());
    scheduleApiResponse(false, 'Không thể xử lý lịch làm việc. Vui lòng thử lại.', [], 500);
}
