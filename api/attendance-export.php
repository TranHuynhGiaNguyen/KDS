<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';

use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function attendanceExportError(
    string $message,
    int $status
): void {
    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    echo json_encode([
        'success' => false,
        'message' => $message
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

if (!isLoggedIn()) {
    attendanceExportError(
        'Vui lòng đăng nhập.',
        401
    );
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');

    attendanceExportError(
        'Phương thức không hợp lệ.',
        405
    );
}

$actorId = (int) ($_SESSION['user_id'] ?? 0);

$tempFile = null;

try {
    $pdo = attendanceDb();

    // Kiểm tra quyền trực tiếp từ database.
    $stmt = $pdo->prepare(
        "SELECT role, status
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
        attendanceExportError(
            'Bạn không có quyền xuất báo cáo.',
            403
        );
    }

    require_once __DIR__ .
        '/../includes/attendance-export.php';

    $from = $_GET['from'] ?? '';
    $to = $_GET['to'] ?? '';
    $role = $_GET['role'] ?? '';
    $rawUserId = $_GET['user_id'] ?? '0';

    if (
        !is_string($from) ||
        !is_string($to) ||
        !is_string($role) ||
        !is_string($rawUserId) ||
        !ctype_digit($rawUserId)
    ) {
        attendanceExportError(
            'Bộ lọc không hợp lệ.',
            400
        );
    }

    $book = attendanceBuildSpreadsheet(
        $pdo,
        $actorId,
        $from,
        $to,
        (int) $rawUserId,
        $role
    );

    $filename =
        "Bao_cao_cham_cong_{$from}_{$to}.xlsx";

    // Tạo file hoàn chỉnh trước khi gửi trình duyệt.
    $tempFile = tempnam(
        sys_get_temp_dir(),
        'kds_attendance_'
    );

    if ($tempFile === false) {
        throw new RuntimeException(
            'Không thể tạo file tạm.'
        );
    }

    $writer = new Xlsx($book);
    $writer->save($tempFile);

    $book->disconnectWorksheets();

    header(
        'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    );

    header(
        'Content-Disposition: attachment; filename="' .
            $filename . '"'
    );

    header('Cache-Control: no-store');
    header('Content-Length: ' . filesize($tempFile));
    header('X-Content-Type-Options: nosniff');

    readfile($tempFile);
} catch (AttendanceException $e) {
    attendanceExportError(
        $e->getMessage(),
        400
    );
} catch (Throwable $e) {
    error_log(
        'Attendance export: ' . $e->getMessage()
    );

    attendanceExportError(
        'Không thể xuất báo cáo Excel.',
        500
    );
} finally {
    if (is_string($tempFile) && is_file($tempFile)) {
        unlink($tempFile);
    }
}
