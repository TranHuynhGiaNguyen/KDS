<?php

declare(strict_types=1);

require_once __DIR__ . '/database-safety.php';

$pdo = kdsRequireTestDatabase();

require_once __DIR__ . '/../includes/attendance-qr.php';
require_once __DIR__ . '/../includes/attendance-management.php';

$passed = 0;
$tempIds = [];

function qrCheck(bool $cond, string $label): void
{
    global $passed;
    if (!$cond) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
    $passed++;
    echo "[PASS] $label\n";
}

function qrExpectRejected(callable $fn, string $expectedSubstr, string $label): void
{
    try {
        $fn();
    } catch (AttendanceException $e) {
        if ($expectedSubstr !== '' && mb_strpos($e->getMessage(), $expectedSubstr, 0, 'UTF-8') === false) {
            throw new RuntimeException("[FAIL] $label (unexpected message: {$e->getMessage()})");
        }
        qrCheck(true, $label);
        return;
    }
    throw new RuntimeException("[FAIL] $label (expected AttendanceException)");
}

echo "===== ATTENDANCE QR 30s & 6-DIGIT PIN TEST =====\n";

ensureAttendanceQrSchema($pdo);

try {
    $stmt = $pdo->prepare(
        "INSERT INTO users (username, password, fullname, role, status)
         VALUES (?, ?, ?, ?, 'active')"
    );
    foreach (['admin', 'shift_manager', 'staff', 'kitchen'] as $role) {
        $stmt->execute([
            'att_qr_' . bin2hex(random_bytes(5)),
            password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            'QR Test ' . $role,
            $role,
        ]);
        $tempIds[$role] = (int) $pdo->lastInsertId();
    }

    $staffId = $tempIds['staff'];
    $kitchenId = $tempIds['kitchen'];
    $managerId = $tempIds['shift_manager'];
    $adminId = $tempIds['admin'];

    // 1. Tạo phiên QR 30s + mã 6 số khi bấm "Chấm công vào ca"
    $ch1 = attendanceCreateQrChallenge($pdo, $staffId, 'check_in');
    qrCheck(
        $ch1['challenge_id'] > 0
            && $ch1['intent'] === 'check_in'
            && preg_match('/^KDSAC\.[a-f0-9]{48}$/', $ch1['token']) === 1
            && preg_match('/^\d{6}$/', $ch1['pin_code']) === 1
            && $ch1['window_seconds'] === 30,
        'Tạo phiên QR vào ca đúng định dạng token 48 hex, mã PIN 6 số & chu kỳ 30s'
    );
    qrCheck(
        attendanceQrExtractToken('https://ntkrestaurant.com/qr-attendance.php?token=' . $ch1['token']) === $ch1['token'],
        'Trích xuất token chính xác từ URL qr-attendance.php'
    );

    // 2. Tạo phiên check_out khi chưa vào ca -> phải từ chối
    qrExpectRejected(
        fn() => attendanceCreateQrChallenge($pdo, $staffId, 'check_out'),
        'chưa chấm công vào ca',
        'Không cho tạo QR ra ca khi nhân viên chưa vào ca'
    );

    // 3. Làm mới QR sau 30s -> phiên cũ bị hủy (cancelled) và không thể dùng nữa
    $ch2 = attendanceCreateQrChallenge($pdo, $staffId, 'check_in');
    qrCheck(
        $ch2['challenge_id'] !== $ch1['challenge_id']
            && $ch2['token'] !== $ch1['token'],
        'Làm mới sau 30s sinh challenge & token mới'
    );
    $st1 = attendanceGetUserChallengeStatus($pdo, $staffId, $ch1['challenge_id']);
    qrCheck($st1['status'] === 'cancelled', 'Phiên QR cũ tự động chuyển trạng thái cancelled');
    qrExpectRejected(
        fn() => attendanceConsumeQrToken($pdo, $ch1['token']),
        'hết hạn',
        'Từ chối quét mã QR cũ đã bị thay thế'
    );

    // 4. Đọc thông tin challenge & kiểm tra render màn hình điện thoại qr-attendance.php (GET chỉ đọc)
    $preview = attendanceGetQrChallengeByToken($pdo, $ch2['token']);
    qrCheck(
        is_array($preview)
            && $preview['effective_status'] === 'pending'
            && (int) $preview['user_id'] === $staffId
            && $preview['intent'] === 'check_in',
        'Trang xác nhận điện thoại đọc đúng thông tin nhân viên & hành động check_in'
    );

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_REQUEST['token'] = $ch2['token'];
    ob_start();
    include __DIR__ . '/../qr-attendance.php';
    $qrPhoneHtml = (string) ob_get_clean();
    qrCheck(
        strpos($qrPhoneHtml, 'Xác nhận Vào ca') !== false
            && strpos($qrPhoneHtml, 'id="qr-mob-submit"') !== false
            && strpos($qrPhoneHtml, 'name="csrf_token"') !== false
            && strpos($qrPhoneHtml, $ch2['token']) !== false,
        'Trang điện thoại qr-attendance.php render đúng form xác nhận Vào ca + CSRF + countdown'
    );

    // 5. Điện thoại xác nhận quét QR vào ca
    $resIn = attendanceConsumeQrToken($pdo, $ch2['token']);
    qrCheck(
        $resIn['action_taken'] === 'check_in'
            && $resIn['method'] === 'qr_dynamic'
            && ($resIn['shift']['check_in_method'] ?? '') === 'qr_dynamic',
        'Quét QR trên điện thoại hoàn tất vào ca & lưu method qr_dynamic'
    );

    $st2 = attendanceGetUserChallengeStatus($pdo, $staffId, $ch2['challenge_id']);
    qrCheck($st2['status'] === 'used' && $st2['used_method'] === 'qr_dynamic', 'Trang web poll thấy trạng thái used sau khi quét');

    // 6. Chống dùng lại QR đã quét
    qrExpectRejected(
        fn() => attendanceConsumeQrToken($pdo, $ch2['token']),
        'đã được sử dụng',
        'Chặn quét lại mã QR đã sử dụng'
    );

    // 7. Khi đang làm việc, không cho tạo QR vào ca nữa; phải tạo QR ra ca
    qrExpectRejected(
        fn() => attendanceCreateQrChallenge($pdo, $staffId, 'check_in'),
        'chưa kết thúc',
        'Chặn tạo QR vào ca khi đang có ca mở'
    );

    // Cách ly user_id khi đọc status
    qrExpectRejected(
        fn() => attendanceGetUserChallengeStatus($pdo, $adminId, $ch2['challenge_id']),
        'Không tìm thấy',
        'User khác không đọc được trạng thái phiên QR của nhân viên'
    );

    // 8. Hết hạn sau 35s DB TTL
    $chExpired = attendanceCreateQrChallenge($pdo, $staffId, 'check_out');
    $pdo->prepare("UPDATE attendance_qr_challenges SET expires_at = NOW() - INTERVAL 2 SECOND WHERE id = ?")
        ->execute([$chExpired['challenge_id']]);
    qrExpectRejected(
        fn() => attendanceConsumeQrToken($pdo, $chExpired['token']),
        'hết hạn',
        'Từ chối quét mã QR đã quá thời hạn'
    );

    // 9. Trường hợp không quét được mã -> nhập sai 6 số bị giới hạn 5 lần, nhập đúng ra ca thành công
    $chOut = attendanceCreateQrChallenge($pdo, $staffId, 'check_out');
    $wrongPin = $chOut['pin_code'] === '000000' ? '111111' : '000000';
    for ($i = 1; $i <= 4; $i++) {
        qrExpectRejected(
            fn() => attendanceVerifyPinChallenge($pdo, $staffId, $chOut['challenge_id'], $wrongPin),
            'không chính xác',
            "Từ chối sai mã 6 số lần thứ $i"
        );
    }
    qrExpectRejected(
        fn() => attendanceVerifyPinChallenge($pdo, $staffId, $chOut['challenge_id'], $wrongPin),
        'Tạm khóa',
        'Sai mã 6 số lần thứ 5 kích hoạt khóa 60 giây'
    );
    qrExpectRejected(
        fn() => attendanceVerifyPinChallenge($pdo, $staffId, $chOut['challenge_id'], $chOut['pin_code']),
        'Vui lòng thử lại sau',
        'Đang bị khóa vẫn bị từ chối dù nhập đúng mã 6 số'
    );

    // Mở khóa giả lập hết 60s -> nhập đúng mã 6 số ra ca
    $pdo->prepare("UPDATE attendance_qr_attempts SET blocked_until = NOW() - INTERVAL 5 SECOND WHERE user_id = ?")
        ->execute([$staffId]);
    $resOut = attendanceVerifyPinChallenge($pdo, $staffId, $chOut['challenge_id'], $chOut['pin_code']);
    qrCheck(
        $resOut['action_taken'] === 'check_out'
            && $resOut['method'] === 'qr_pin'
            && ($resOut['shift']['check_out_method'] ?? '') === 'qr_pin',
        'Nhập đúng mã 6 số hoàn tất ra ca & lưu method qr_pin'
    );

    $failAfter = (int) $pdo->query("SELECT failed_count FROM attendance_qr_attempts WHERE user_id = $staffId")->fetchColumn();
    qrCheck($failAfter === 0, 'Xác nhận 6 số thành công reset bộ đếm lỗi về 0');

    // 10. Kiểm tra báo cáo quản lý phản ánh đúng phương thức
    $today = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
    $report = attendanceManagerReport($pdo, $adminId, $today, $today, $staffId);
    qrCheck(
        count($report['rows']) === 1
            && ($report['rows'][0]['check_in_method'] ?? '') === 'qr_dynamic'
            && ($report['rows'][0]['check_out_method'] ?? '') === 'qr_pin',
        'Báo cáo quản lý trả về đúng check_in_method=qr_dynamic & check_out_method=qr_pin'
    );

    // 11. Hàng đợi POS của Admin & Quản lý ca không bị khóa dù Quản lý ca tự chấm công
    $mgrSelfCh = attendanceCreateQrChallenge($pdo, $managerId, 'check_in');
    $mgrQueueWhilePending = attendanceManagerGetQrQueue($pdo, $adminId);
    $mgrQueueIds = array_column($mgrQueueWhilePending, 'challenge_id');
    qrCheck(
        in_array($mgrSelfCh['challenge_id'], $mgrQueueIds, true),
        'Admin POS nhận được yêu cầu QR vào ca của Quản lý ca'
    );

    attendanceConsumeQrToken($pdo, $mgrSelfCh['token']);
    qrCheck(
        attendanceGetOpenShift($pdo, $managerId) !== null,
        'Quản lý ca tự chấm công vào ca qua QR thành công'
    );

    // Sau khi Quản lý ca ĐÃ vào ca, POS của Quản lý ca vẫn nhận QR của Phục vụ và Bếp liên tiếp
    $pdo->prepare("UPDATE employee_attendance SET check_out_at = NOW() - INTERVAL 10 MINUTE, check_in_at = NOW() - INTERVAL 20 MINUTE WHERE user_id = ? AND check_out_at IS NOT NULL")
        ->execute([$staffId]);
    $staffChNext = attendanceCreateQrChallenge($pdo, $staffId, 'check_in');
    $kitchenChNext = attendanceCreateQrChallenge($pdo, $kitchenId, 'check_in');

    $queueForManager = attendanceManagerGetQrQueue($pdo, $managerId);
    $qIds = array_column($queueForManager, 'challenge_id');
    qrCheck(
        in_array($staffChNext['challenge_id'], $qIds, true)
            && in_array($kitchenChNext['challenge_id'], $qIds, true),
        'Sau khi Quản lý ca chấm công, máy POS vẫn hiển thị QR cùng lúc cho nhiều nhân viên khác'
    );

    // Phục vụ quét xong -> biến mất khỏi hàng đợi, còn nguyên Bếp đang chờ
    attendanceConsumeQrToken($pdo, $staffChNext['token']);
    $queueAfterOne = attendanceManagerGetQrQueue($pdo, $managerId);
    $qIdsAfterOne = array_column($queueAfterOne, 'challenge_id');
    qrCheck(
        !in_array($staffChNext['challenge_id'], $qIdsAfterOne, true)
            && in_array($kitchenChNext['challenge_id'], $qIdsAfterOne, true),
        'Người thứ 1 quét xong tự rời hàng đợi, POS tiếp tục giữ QR cho người tiếp theo'
    );

    // Hủy yêu cầu của Bếp -> biến mất ngay khỏi hàng đợi POS
    attendanceCancelQrChallenge($pdo, $kitchenId, $kitchenChNext['challenge_id']);
    $queueAfterCancel = attendanceManagerGetQrQueue($pdo, $managerId);
    $qIdsAfterCancel = array_column($queueAfterCancel, 'challenge_id');
    qrCheck(
        !in_array($kitchenChNext['challenge_id'], $qIdsAfterCancel, true),
        'Hủy yêu cầu trên điện thoại xóa ngay mã QR khỏi hàng đợi POS'
    );

    // Nhân viên thường không có quyền đọc hàng đợi POS
    qrExpectRejected(
        fn() => attendanceManagerGetQrQueue($pdo, $staffId),
        'không có quyền',
        'Chặn Phục vụ truy cập hàng đợi QR máy POS'
    );

    // 12. Kiểm tra render HTML: điện thoại KHÔNG tự hiện QR/PIN; POS Admin/Quản lý ca có hàng đợi & Widget toàn POS
    require_once __DIR__ . '/../includes/auth.php';
    smartdineSessionStart();
    $_SESSION['user_id'] = $adminId;
    $_SESSION['username'] = 'qr_admin_render';
    $_SESSION['fullname'] = 'Admin Render';
    $_SESSION['role'] = 'admin';
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    if (!defined('SMARTDINE_ATTENDANCE_PAGE')) {
        define('SMARTDINE_ATTENDANCE_PAGE', true);
    }
    ob_start();
    include __DIR__ . '/../pages/attendance.php';
    $attHtml = (string) ob_get_clean();

    ob_start();
    include __DIR__ . '/../includes/pos-qr-attendance-widget.php';
    $widgetAdminHtml = (string) ob_get_clean();

    $_SESSION['role'] = 'staff';
    ob_start();
    include __DIR__ . '/../includes/pos-qr-attendance-widget.php';
    $widgetStaffHtml = (string) ob_get_clean();
    $_SESSION['role'] = 'admin';

    qrCheck(
        strpos($attHtml, 'id="attendance-qr-stage"') !== false
            && strpos($attHtml, 'id="attendance-pin-input"') !== false
            && strpos($attHtml, 'id="attendance-qr-retry"') !== false
            && strpos($attHtml, 'id="attendance-qr-svg"') === false
            && strpos($attHtml, 'id="attendance-pin-display"') === false
            && strpos($attHtml, 'id="am-qr-queue-grid"') !== false,
        'Điện thoại chỉ hiển thị màn chờ & ô nhập 6 số; POS Quản lý ca/Admin hiển thị hàng đợi QR'
    );
    qrCheck(
        strpos($widgetAdminHtml, 'id="pos-qr-widget"') !== false && trim($widgetStaffHtml) === '',
        'Widget nổi POS QR chỉ render cho Admin / Quản lý ca (ẩn hoàn toàn với Staff)'
    );
    qrCheck(
        preg_match('/data-csrf\s*=\s*"([a-f0-9]{64})"/i', $attHtml) === 1,
        'Trang chấm công giữ nguyên data-csrf 64 ký tự hex'
    );

    qrCheck(!$pdo->inTransaction(), 'Không để sót transaction DB mở');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    foreach ($tempIds as $uid) {
        $pdo->prepare('DELETE FROM employee_attendance WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM attendance_qr_challenges WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM attendance_qr_attempts WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    }
    echo "[INFO] Temporary QR attendance test records cleaned up.\n";
}

echo "\nTotal passed: $passed/33\n";
echo "[PASS] Attendance QR 30s & 6-digit PIN tests completed.\n";
