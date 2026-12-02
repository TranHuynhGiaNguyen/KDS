<?php
if (
    !defined('SMARTDINE_ATTENDANCE_PAGE') ||
    !isLoggedIn() ||
    !in_array(currentRole(), ['admin', 'shift_manager'], true)
) {
    return;
}
?>

<section id="attendance-management"
    class="am-page"
    data-api="api/attendance-management.php"
    data-role="<?= htmlspecialchars(currentRole(), ENT_QUOTES, 'UTF-8') ?>"
    data-user-id="<?= (int) ($_SESSION['user_id'] ?? 0) ?>"
    data-csrf="<?= htmlspecialchars(
                    $_SESSION['csrf_token'] ?? '',
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">

    <header class="am-heading">
        <div>
            <h1>Quản lý chấm công</h1>
            <p>Theo dõi thời gian làm việc của nhân viên</p>
        </div>

        <button type="button" id="am-refresh" class="am-btn">
            Làm mới
        </button>
    </header>

    <div class="am-stats">
        <div class="am-stat am-brand">
            <span>Tổng nhân viên</span>
            <strong id="am-total">—</strong>
        </div>

        <div class="am-stat am-green">
            <span>Đang làm việc</span>
            <strong id="am-working">—</strong>
        </div>

        <div class="am-stat am-gray">
            <span>Đã ra ca hôm nay</span>
            <strong id="am-completed">—</strong>
        </div>

        <div class="am-stat am-orange">
            <span>Chưa vào ca hôm nay</span>
            <strong id="am-not-started">—</strong>
        </div>
    </div>

    <div id="am-message" role="status" aria-live="polite"></div>

    <div class="am-card am-missed-card" id="am-missed-card" hidden>
        <div class="pos-qr-queue-head">
            <div>
                <h2>Ca quên chấm công Ra ca cần điều chỉnh</h2>
                <p style="margin: 4px 0 0; color: #9a3412; font-size: 13px;">Các ca từ ngày trước chưa có giờ ra ca thực tế (hệ thống tự mở khóa để nhân viên vào ca mới).</p>
            </div>
            <span id="am-missed-count" class="am-status am-status-stale">0 ca</span>
        </div>
        <div class="am-table-wrap">
            <table class="am-table">
                <thead>
                    <tr>
                        <th>Nhân viên</th>
                        <th>Vai trò</th>
                        <th>Vào ca</th>
                        <th>Tình trạng</th>
                        <th>Thao tác</th>
                    </tr>
                </thead>
                <tbody id="am-missed-tbody"></tbody>
            </table>
        </div>
    </div>

    <div class="am-card" id="am-qr-queue-card">
        <div class="pos-qr-queue-head">
            <div>
                <h2>Nhận Chấm công QR tại quầy POS</h2>
            </div>
            <span id="am-qr-queue-badge" class="pos-qr-live-badge">Sẵn sàng nhận yêu cầu (30s)</span>
        </div>

        <div id="am-qr-queue-empty" class="pos-qr-queue-empty">
            Chưa có nhân viên nào bấm chấm công. Khi nhân viên bấm Vào ca / Ra ca trên điện thoại, mã QR (30s) và mã 6 số sẽ tự động hiển thị tại đây.
        </div>

        <div id="am-qr-queue-grid" class="pos-qr-grid" hidden></div>
    </div>

    <div class="am-card">
        <h2>Trạng thái nhân viên hiện tại</h2>

        <div class="am-table-wrap">
            <table class="am-table">
                <thead>
                    <tr>
                        <th>Mã NV</th>
                        <th>Nhân viên</th>
                        <th>Vai trò</th>
                        <th>Vào ca</th>
                        <th>Trạng thái</th>
                    </tr>
                </thead>
                <tbody id="am-employees"></tbody>
            </table>
        </div>
    </div>

    <div class="am-card">
        <h2>Báo cáo giờ công</h2>

        <form id="am-filter" class="am-filters">
            <label>
                Từ ngày
                <input type="date" id="am-from" required>
            </label>

            <label>
                Đến ngày
                <input type="date" id="am-to" required>
            </label>

            <label>
                Vai trò
                <select id="am-role">
                    <option value="">Tất cả vai trò</option>
                    <option value="admin">Quản trị viên</option>
                    <option value="shift_manager">Quản lý ca</option>
                    <option value="staff">Phục vụ</option>
                    <option value="kitchen">Bếp KDS</option>
                </select>
            </label>

            <label>
                Nhân viên
                <select id="am-user">
                    <option value="0">Tất cả nhân viên</option>
                </select>
            </label>

            <button type="submit" class="am-btn am-primary">
                Xem báo cáo
            </button>
            <button type="button"
                id="am-export"
                class="am-btn am-export">
                Xuất Excel
            </button>
        </form>

        <div class="am-report-summary">
            <div>
                <span>Tổng số ca</span>
                <strong id="am-shifts">—</strong>
            </div>

            <div>
                <span>Ca hoàn thành</span>
                <strong id="am-closed">—</strong>
            </div>

            <div>
                <span>Ca chưa kết thúc</span>
                <strong id="am-open">—</strong>
            </div>

            <div>
                <span>Tổng giờ công</span>
                <strong id="am-duration">—</strong>
            </div>
        </div>

        <div class="am-table-wrap">
            <table class="am-table">
                <thead>
                    <tr>
                        <th>Nhân viên</th>
                        <th>Vai trò</th>
                        <th>Vào ca</th>
                        <th>Ra ca</th>
                        <th>Giờ công</th>
                        <th>Thao tác</th>
                    </tr>
                </thead>
                <tbody id="am-report"></tbody>
            </table>
        </div>
    </div>

    <dialog id="am-adjust-dialog" class="am-dialog">
        <form id="am-adjust-form">
            <h2>Điều chỉnh giờ công</h2>

            <p id="am-adjust-name"></p>

            <input type="hidden" id="am-adjust-id">

            <label>
                Giờ vào ca
                <input type="datetime-local"
                    id="am-adjust-in" step="1" required>
            </label>

            <label>
                Giờ ra ca
                <input type="datetime-local"
                    id="am-adjust-out" step="1">
            </label>

            <label>
                Lý do điều chỉnh
                <textarea id="am-adjust-reason"
                    maxlength="500"
                    rows="3"
                    required></textarea>
            </label>

            <p id="am-adjust-error" role="alert"></p>

            <div class="am-dialog-actions">
                <button type="button"
                    id="am-adjust-cancel"
                    class="am-btn">Hủy</button>

                <button type="submit"
                    id="am-adjust-save"
                    class="am-btn am-primary">
                    Lưu điều chỉnh
                </button>
            </div>
        </form>
    </dialog>

    <dialog id="am-history-dialog" class="am-dialog am-history-dialog">
        <h2>Lịch sử điều chỉnh</h2>

        <div id="am-history-content"></div>

        <button type="button"
            id="am-history-close"
            class="am-btn">Đóng</button>
    </dialog>
</section>