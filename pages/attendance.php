<?php

if (!defined('SMARTDINE_ATTENDANCE_PAGE')) {
    http_response_code(403);
    exit('Truy cập không hợp lệ.');
}

if (!isLoggedIn()) {
    http_response_code(403);
    exit('Vui lòng đăng nhập.');
}

$attendanceIdentityStmt = getDbConnection()->prepare(
    'SELECT employee_code, fullname FROM users WHERE id = ?'
);
$attendanceIdentityStmt->execute([
    (int) ($_SESSION['user_id'] ?? 0)
]);
$attendanceIdentity = $attendanceIdentityStmt->fetch(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/attendance-schedule.php';
require_once __DIR__ . '/../includes/tips.php';
$todayScheduledShifts = [];
try {
    $todayScheduledShifts = scheduleGetUserShiftsForDate(
        getDbConnection(),
        (int) ($_SESSION['user_id'] ?? 0)
    );
} catch (Throwable $e) {
    $todayScheduledShifts = [];
}

$myTodayTips = ['invoice_count' => 0, 'cash_tip' => 0, 'qr_tip' => 0, 'pending_total' => 0, 'paid_out_total' => 0, 'total_tip' => 0];
try {
    $myTodayTips = fetchMyDailyTips(getOrdersDb(), (int) ($_SESSION['user_id'] ?? 0));
} catch (Throwable $e) {
    $myTodayTips = ['invoice_count' => 0, 'cash_tip' => 0, 'qr_tip' => 0, 'pending_total' => 0, 'paid_out_total' => 0, 'total_tip' => 0];
}

?>
<nav class="am-tabs" aria-label="Chức năng chấm công">
    <button type="button"
        id="am-tab-personal"
        class="am-btn am-active"
        aria-pressed="true">
        Chấm công cá nhân
    </button>

    <button type="button"
        id="am-tab-schedule"
        class="am-btn"
        aria-pressed="false">
        Lịch làm việc
    </button>

    <?php if (in_array(currentRole(), ['admin', 'shift_manager'], true)): ?>
        <button type="button"
            id="am-tab-management"
            class="am-btn"
            aria-pressed="false">
            Quản lý chấm công
        </button>
    <?php endif; ?>
</nav>
<section class="attendance-page"
    id="attendance-page"
    data-api="api/attendance.php"
    data-role="<?= htmlspecialchars(currentRole(), ENT_QUOTES, 'UTF-8') ?>"
    data-csrf="<?= htmlspecialchars(
                    $_SESSION['csrf_token'] ?? '',
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">

    <header class="attendance-heading">
        <div>
            <h1>Chấm công</h1>
            <p>Bấm nút chấm công trên điện thoại để hiển thị mã QR 30 giây lên màn hình POS của Quản lý ca / Admin</p>
        </div>

        <div id="attendance-date"></div>
    </header>

    <div class="attendance-card">

        <div class="attendance-employee">
            <div class="attendance-avatar">NV</div>

            <div>
                <h3><?= htmlspecialchars(
                        $attendanceIdentity['fullname'] ?? ($_SESSION['fullname'] ?? 'Nhân viên'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?></h3>

                <p>Mã NV: <?= htmlspecialchars($attendanceIdentity['employee_code'] ?? '—', ENT_QUOTES, 'UTF-8') ?> · Chấm công QR cá nhân</p>
            </div>
        </div>

        <div class="attendance-today-schedule">
            <div class="attendance-today-schedule-info">
                <strong>Lịch làm hôm nay:</strong>
                <?php if ($todayScheduledShifts === []): ?>
                    <span>Chưa có ca phân công hôm nay</span>
                <?php else: ?>
                    <?php foreach ($todayScheduledShifts as $ts): ?>
                        <span class="attendance-today-shift-pill">
                            <?= htmlspecialchars($ts['time_range'] . ($ts['position_label'] !== '' ? ' · ' . $ts['position_label'] : ''), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <button type="button" id="attendance-open-schedule" class="attendance-open-schedule-btn">
                Xem lịch làm việc (Ngày / Tuần) →
            </button>
        </div>

        <div class="attendance-today-schedule" style="margin-top: 8px; background: #f0f9ff; border-color: #bae6fd;">
            <div class="attendance-today-schedule-info">
                <strong>Tip hôm nay của bạn:</strong>
                <?php if ((int) $myTodayTips['total_tip'] <= 0): ?>
                    <span>0đ (chưa phát sinh tip hôm nay)</span>
                <?php else: ?>
                    <span class="attendance-today-shift-pill" style="background:#e0f2fe;color:#0369a1;border-color:#7dd3fc;">
                        <?= formatMoney((int) $myTodayTips['total_tip']) ?> (<?= (int) $myTodayTips['invoice_count'] ?> bàn)
                    </span>
                    <?php if ((int) $myTodayTips['pending_total'] > 0): ?>
                        <span style="color:#b45309;font-weight:600;">
                            Chờ nhận: <?= formatMoney((int) $myTodayTips['pending_total']) ?>
                        </span>
                    <?php else: ?>
                        <span style="color:#047857;font-weight:600;">✓ Đã nhận đủ</span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if (in_array(currentRole(), ['admin', 'shift_manager'], true)): ?>
                <a href="index.php?page=bills&tab=tips" class="attendance-open-schedule-btn" style="text-decoration:none;">
                    Quản lý phát tip →
                </a>
            <?php endif; ?>
        </div>

        <div class="attendance-clock-panel">

            <span id="attendance-status"
                class="attendance-status">
                Đang tải...
            </span>

            <p>Thời gian làm việc</p>

            <div id="attendance-timer">
                00:00:00
            </div>

            <p id="attendance-start">
                Chưa có ca làm việc
            </p>

        </div>

        <div class="attendance-actions" id="attendance-action-buttons">

            <button type="button"
                id="attendance-check-in"
                class="attendance-btn attendance-in"
                disabled>
                Chấm công vào ca
            </button>

            <button type="button"
                id="attendance-check-out"
                class="attendance-btn attendance-out"
                disabled>
                Chấm công ra ca
            </button>

        </div>

        <div id="attendance-qr-stage" class="attendance-qr-stage" hidden>
            <div class="attendance-qr-stage-head">
                <div class="attendance-qr-title">
                    <svg class="att-icon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7"></rect>
                        <rect x="14" y="3" width="7" height="7"></rect>
                        <rect x="3" y="14" width="7" height="7"></rect>
                        <path d="M14 14h3v3h-3z"></path>
                        <path d="M17 17h4v4h-4z"></path>
                        <path d="M14 20h3"></path>
                    </svg>
                    <div>
                        <strong id="attendance-qr-stage-title">Đang hiển thị mã QR trên máy POS</strong>
                        <small id="attendance-qr-stage-desc">Vui lòng dùng điện thoại quét mã QR đang hiện trên màn hình POS (Quản lý ca / Admin) trong vòng 30 giây.</small>
                    </div>
                </div>
                <button type="button" id="attendance-qr-cancel" class="attendance-refresh">Hủy</button>
            </div>

            <div class="attendance-wait-panel">
                <div class="attendance-wait-timer-row">
                    <span id="attendance-qr-countdown">Mã trên máy POS còn hiệu lực: 30s</span>
                    <button type="button" id="attendance-qr-retry" class="attendance-btn attendance-retry-btn" hidden>
                        Gửi lại mã QR mới (30s)
                    </button>
                </div>
                <div class="attendance-qr-progress attendance-wait-progress" aria-hidden="true">
                    <div id="attendance-qr-progress-fill" class="attendance-qr-progress-fill"></div>
                </div>

                <div class="attendance-pin-fallback">
                    <p class="attendance-pin-help">
                        Trường hợp không quét được QR bằng camera, hãy nhập <strong>6 chữ số</strong> đang hiển thị dưới mã QR trên màn hình POS:
                    </p>
                    <form id="attendance-pin-form" class="attendance-pin-form" autocomplete="off">
                        <input type="text"
                            id="attendance-pin-input"
                            inputmode="numeric"
                            pattern="\d{6}"
                            maxlength="6"
                            autocomplete="one-time-code"
                            placeholder="Nhập 6 chữ số trên POS...">
                        <button type="submit"
                            id="attendance-pin-submit"
                            class="attendance-btn attendance-pin-btn">
                            Xác nhận 6 số
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div id="attendance-message"
            role="status"
            aria-live="polite"></div>

        <p class="attendance-note">
            Thời gian chấm công được ghi nhận theo giờ máy chủ. Bắt buộc xác nhận bằng quét mã QR hoặc mã 6 chữ số.
        </p>

    </div>

    <div class="attendance-card">

        <div class="attendance-history-heading">
            <h2>Lịch sử chấm công</h2>

            <button type="button"
                id="attendance-refresh"
                class="attendance-refresh">
                Làm mới
            </button>
        </div>

        <div class="attendance-table-wrap">
            <table class="attendance-table">
                <thead>
                    <tr>
                        <th>Ngày</th>
                        <th>Vào ca</th>
                        <th>Ra ca</th>
                        <th>Giờ công</th>
                        <th>Phương thức</th>
                        <th>Trạng thái</th>
                    </tr>
                </thead>

                <tbody id="attendance-history">
                    <tr>
                        <td colspan="6">
                            Đang tải dữ liệu...
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

    </div>

</section>
<?php
require __DIR__ . '/attendance-schedule.php';
if (in_array(currentRole(), ['admin', 'shift_manager'], true)) {
    require __DIR__ . '/attendance-management.php';
}
?>
