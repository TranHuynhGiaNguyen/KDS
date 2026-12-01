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

?>
<?php if (in_array(currentRole(), ['admin', 'shift_manager'], true)): ?>
    <nav class="am-tabs" aria-label="Chức năng chấm công">
        <button type="button"
            id="am-tab-personal"
            class="am-btn am-active"
            aria-pressed="true">
            Chấm công cá nhân
        </button>

        <button type="button"
            id="am-tab-management"
            class="am-btn"
            aria-pressed="false">
            Quản lý chấm công
        </button>
    </nav>
<?php endif; ?>
<section class="attendance-page"
    id="attendance-page"
    data-api="api/attendance.php"
    data-csrf="<?= htmlspecialchars(
                    $_SESSION['csrf_token'] ?? '',
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">

    <header class="attendance-heading">
        <div>
            <h1>Chấm công</h1>
            <p>Quản lý thời gian làm việc cá nhân</p>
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

                <p>Mã NV: <?= htmlspecialchars($attendanceIdentity['employee_code'] ?? '—', ENT_QUOTES, 'UTF-8') ?> · Chấm công cá nhân</p>
            </div>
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

        <div class="attendance-actions">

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

        <div id="attendance-message"
            role="status"
            aria-live="polite"></div>

        <p class="attendance-note">
            Thời gian chấm công được ghi nhận
            theo giờ máy chủ.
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
                        <th>Trạng thái</th>
                    </tr>
                </thead>

                <tbody id="attendance-history">
                    <tr>
                        <td colspan="5">
                            Đang tải dữ liệu...
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

    </div>

</section>
<?php
if (in_array(currentRole(), ['admin', 'shift_manager'], true)) {
    require __DIR__ . '/attendance-management.php';
}
?>