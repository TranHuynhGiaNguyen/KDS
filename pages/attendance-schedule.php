<?php
if (!defined('SMARTDINE_ATTENDANCE_PAGE') || !isLoggedIn()) {
    return;
}

$schedRole      = (string) (currentRole() ?? 'staff');
$schedUserId    = (int) ($_SESSION['user_id'] ?? 0);
$schedCanManage = in_array($schedRole, ['admin', 'shift_manager'], true);
$schedToday     = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
?>

<section id="attendance-schedule"
    class="sched-page"
    data-api="api/attendance-schedule.php"
    data-role="<?= htmlspecialchars($schedRole, ENT_QUOTES, 'UTF-8') ?>"
    data-user-id="<?= $schedUserId ?>"
    data-can-manage="<?= $schedCanManage ? '1' : '0' ?>"
    data-today="<?= htmlspecialchars($schedToday, ENT_QUOTES, 'UTF-8') ?>"
    data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
    hidden>

    <header class="sched-heading">
        <div>
            <h1>Lịch làm việc nhân viên</h1>
            <p>
                <?= $schedCanManage
                    ? 'Sắp xếp ca làm theo ngày/tuần, theo dõi thừa thiếu nhân sự BOH/FOH theo giờ — mọi vai trò đều xem được lịch chung.'
                    : 'Xem toàn bộ lịch làm việc theo ngày và tuần của nhà hàng (chỉ Quản trị viên / Quản lý ca mới chỉnh sửa ca).' ?>
            </p>
        </div>

        <div class="sched-heading-controls">
            <div class="sched-mode-group" role="group" aria-label="Chế độ xem lịch">
                <button type="button" id="sched-mode-day" class="sched-btn sched-mode-active" aria-pressed="true">Theo ngày</button>
                <button type="button" id="sched-mode-week" class="sched-btn" aria-pressed="false">Theo tuần</button>
            </div>

            <div class="sched-date-nav">
                <button type="button" id="sched-prev" class="sched-btn" title="Trước">‹ Trước</button>
                <button type="button" id="sched-today-btn" class="sched-btn">Hôm nay</button>
                <input type="date" id="sched-date-picker" class="sched-date-input" value="<?= htmlspecialchars($schedToday, ENT_QUOTES, 'UTF-8') ?>" aria-label="Chọn ngày">
                <button type="button" id="sched-next" class="sched-btn" title="Sau">Sau ›</button>
            </div>
        </div>
    </header>

    <div class="sched-toolbar">
        <div class="sched-filters">
            <div class="sched-area-pills" role="group" aria-label="Lọc khu vực">
                <button type="button" class="sched-pill is-active" data-area-filter="">Tất cả bộ phận</button>
                <button type="button" class="sched-pill" data-area-filter="QL">Quản lý (QL)</button>
                <button type="button" class="sched-pill" data-area-filter="BOH">Bếp (BOH)</button>
                <button type="button" class="sched-pill" data-area-filter="FOH">Phục vụ (FOH)</button>
            </div>

            <label class="sched-only-me-toggle">
                <input type="checkbox" id="sched-only-me">
                <span>Chỉ ca của tôi</span>
            </label>
        </div>

        <div class="sched-actions">
            <button type="button" id="sched-refresh" class="sched-btn">Làm mới</button>
            <?php if ($schedCanManage): ?>
                <button type="button" id="sched-btn-targets" class="sched-btn">Định mức giờ</button>
                <button type="button" id="sched-btn-copy" class="sched-btn">Sao chép ngày trước</button>
                <button type="button" id="sched-btn-add" class="sched-btn sched-primary">+ Phân ca mới</button>
            <?php endif; ?>
        </div>
    </div>

    <div class="sched-stats">
        <div class="sched-stat sched-stat-brand">
            <span>Tổng ca trong kỳ</span>
            <strong id="sched-stat-shifts">0</strong>
        </div>
        <div class="sched-stat sched-stat-blue">
            <span>Tổng giờ phân công</span>
            <strong id="sched-stat-hours">0h</strong>
        </div>
        <div class="sched-stat sched-stat-green">
            <span>Lịch cá nhân của bạn</span>
            <strong id="sched-stat-my">0 ca · 0h</strong>
        </div>
        <div class="sched-stat sched-stat-gray">
            <span>Nhân sự có lịch</span>
            <strong id="sched-stat-staff">0</strong>
        </div>
    </div>

    <div id="sched-message" class="sched-message" role="status" aria-live="polite"></div>

    <!-- CHẾ ĐỘ THEO NGÀY -->
    <div id="sched-day-view">
        <div class="sched-card sched-coverage-card">
            <div class="sched-card-head">
                <div>
                    <h2>Thừa/thiếu theo giờ · gom FOH &amp; BOH <small>(− thiếu, + dư, ✓ đủ)</small></h2>
                </div>
                <span class="sched-range-label" id="sched-day-period-label">—</span>
            </div>
            <div class="sched-coverage-scroll">
                <div id="sched-coverage-grid" class="sched-coverage-grid"></div>
            </div>
        </div>

        <div class="sched-card sched-timeline-card">
            <div class="sched-card-head">
                <div>
                    <h2 id="sched-timeline-title">Lịch ngày</h2>
                    <p class="sched-card-sub">
                        <?= $schedCanManage
                            ? 'Kéo cạnh trái/phải hoặc kéo thân thanh ca để dời giờ · Bấm thanh ca để sửa/xóa · Bấm ô trống để thêm ca nhanh.'
                            : 'Bấm vào thanh ca làm để xem thông tin chi tiết ca và ghi chú.' ?>
                    </p>
                </div>
                <div class="sched-legend">
                    <span class="sched-legend-item"><i class="sched-dot is-ql"></i>QL</span>
                    <span class="sched-legend-item"><i class="sched-dot is-boh"></i>BOH</span>
                    <span class="sched-legend-item"><i class="sched-dot is-foh"></i>FOH</span>
                    <span class="sched-legend-item"><span class="sched-type-badge is-ft">FT</span> Toàn thời gian</span>
                    <span class="sched-legend-item"><span class="sched-type-badge is-pt">PT</span> Bán thời gian</span>
                </div>
            </div>

            <div class="sched-timeline-scroll">
                <div id="sched-timeline" class="sched-timeline"></div>
            </div>
        </div>
    </div>

    <!-- CHẾ ĐỘ THEO TUẦN -->
    <div id="sched-week-view" hidden>
        <div class="sched-card">
            <div class="sched-card-head">
                <div>
                    <h2 id="sched-week-title">Lịch tuần</h2>
                    <p class="sched-card-sub">Bấm vào tiêu đề từng ngày để mở timeline chi tiết theo giờ của ngày đó.</p>
                </div>
            </div>

            <div class="sched-week-scroll">
                <table class="sched-week-table">
                    <thead id="sched-week-head"></thead>
                    <tbody id="sched-week-body"></tbody>
                </table>
            </div>
        </div>
    </div>

    <?php if ($schedCanManage): ?>
        <!-- MODAL THÊM / SỬA CA LÀM -->
        <dialog id="sched-modal-shift" class="sched-dialog">
            <form id="sched-shift-form" class="sched-modal-form" method="dialog">
                <div class="sched-dialog-head">
                    <h2 id="sched-modal-title">Phân ca làm việc mới</h2>
                    <button type="button" class="sched-dialog-close" id="sched-modal-close" aria-label="Đóng">✕</button>
                </div>

                <input type="hidden" id="sched-form-id" value="">

                <div class="sched-form-grid">
                    <label>
                        Nhân viên <span class="sched-req">*</span>
                        <select id="sched-form-user" required></select>
                    </label>

                    <label>
                        Ngày làm việc <span class="sched-req">*</span>
                        <input type="date" id="sched-form-date" required>
                    </label>
                </div>

                <div id="sched-batch-days-wrap" class="sched-batch-days-wrap">
                    <span class="sched-field-title">Hoặc áp dụng hàng loạt cho các ngày trong tuần này:</span>
                    <div id="sched-batch-days" class="sched-batch-days"></div>
                </div>

                <div class="sched-presets">
                    <span>Chọn nhanh ca mẫu:</span>
                    <button type="button" class="sched-preset-btn" data-preset="08:30-15:00" data-name="Ca sáng">Ca sáng (08:30–15:00)</button>
                    <button type="button" class="sched-preset-btn" data-preset="10:00-14:00" data-name="Ca trưa">Ca trưa (10:00–14:00)</button>
                    <button type="button" class="sched-preset-btn" data-preset="14:30-22:30" data-name="Ca chiều">Ca chiều (14:30–22:30)</button>
                    <button type="button" class="sched-preset-btn" data-preset="17:00-23:00" data-name="Ca tối">Ca tối (17:00–23:00)</button>
                    <button type="button" class="sched-preset-btn" data-preset="09:00-17:00" data-name="Ca hành chính">Hành chính (09:00–17:00)</button>
                </div>

                <div class="sched-form-grid">
                    <label>
                        Giờ bắt đầu <span class="sched-req">*</span>
                        <select id="sched-form-start" required></select>
                    </label>

                    <label>
                        Giờ kết thúc <span class="sched-req">*</span>
                        <select id="sched-form-end" required></select>
                    </label>
                </div>

                <div class="sched-form-grid sched-form-grid-3">
                    <label>
                        Bộ phận
                        <select id="sched-form-area">
                            <option value="QL">Quản lý (QL)</option>
                            <option value="BOH">Bếp (BOH)</option>
                            <option value="FOH">Phục vụ (FOH)</option>
                        </select>
                    </label>

                    <label>
                        Vị trí phụ trách
                        <input type="text" id="sched-form-position" list="sched-position-suggestions" maxlength="80" placeholder="VD: Bếp Nóng, Phục vụ...">
                        <datalist id="sched-position-suggestions">
                            <option value="Quản lý ca">
                            <option value="Quản trị viên">
                            <option value="Bếp Nóng">
                            <option value="Bếp Salad">
                            <option value="Bếp Thịt">
                            <option value="Tạp vụ">
                            <option value="Phục vụ">
                            <option value="Thu ngân">
                            <option value="Pha chế">
                        </datalist>
                    </label>

                    <label>
                        Loại ca
                        <select id="sched-form-type">
                            <option value="FT">FT (Full-time)</option>
                            <option value="PT">PT (Part-time)</option>
                        </select>
                    </label>
                </div>

                <div class="sched-form-grid">
                    <label>
                        Tên ca
                        <input type="text" id="sched-form-name" maxlength="60" placeholder="Tự đặt theo giờ nếu để trống">
                    </label>

                    <label>
                        Ghi chú
                        <input type="text" id="sched-form-note" maxlength="255" placeholder="VD: Hỗ trợ khu VIP, trực giao ca...">
                    </label>
                </div>

                <p id="sched-modal-error" class="sched-modal-error" role="alert"></p>

                <div class="sched-dialog-actions">
                    <button type="button" id="sched-modal-delete" class="sched-btn sched-danger" hidden>Xóa ca</button>
                    <div class="sched-dialog-actions-right">
                        <button type="button" id="sched-modal-cancel" class="sched-btn">Hủy</button>
                        <button type="submit" id="sched-modal-save" class="sched-btn sched-primary">Lưu lịch ca</button>
                    </div>
                </div>
            </form>
        </dialog>

        <!-- MODAL CẤU HÌNH ĐỊNH MỨC NHÂN SỰ THEO GIỜ -->
        <dialog id="sched-modal-targets" class="sched-dialog sched-dialog-wide">
            <form id="sched-targets-form" class="sched-modal-form" method="dialog">
                <div class="sched-dialog-head">
                    <h2>Định mức nhân sự BOH &amp; FOH theo khung giờ</h2>
                    <button type="button" class="sched-dialog-close" id="sched-targets-close" aria-label="Đóng">✕</button>
                </div>
                <p class="sched-card-sub" style="margin-bottom: 12px;">
                    Thiết lập số nhân sự chuẩn mỗi giờ từ 08h đến 23h để hệ thống tính chính xác chỉ số Thừa/Thiếu theo giờ.
                </p>
                <div class="sched-targets-scroll">
                    <table class="sched-targets-table" id="sched-targets-table"></table>
                </div>
                <p id="sched-targets-error" class="sched-modal-error" role="alert"></p>
                <div class="sched-dialog-actions">
                    <div></div>
                    <div class="sched-dialog-actions-right">
                        <button type="button" id="sched-targets-cancel" class="sched-btn">Đóng</button>
                        <button type="submit" id="sched-targets-save" class="sched-btn sched-primary">Lưu định mức</button>
                    </div>
                </div>
            </form>
        </dialog>
    <?php else: ?>
        <!-- POPOVER / MODAL XEM CHI TIẾT CA (CHẾ ĐỘ CHỈ XEM CHO STAFF / KITCHEN) -->
        <dialog id="sched-modal-detail" class="sched-dialog">
            <div class="sched-modal-form">
                <div class="sched-dialog-head">
                    <h2>Chi tiết ca làm việc</h2>
                    <button type="button" class="sched-dialog-close" id="sched-detail-close" aria-label="Đóng">✕</button>
                </div>
                <dl id="sched-detail-list" class="sched-detail-list"></dl>
                <div class="sched-dialog-actions">
                    <div></div>
                    <button type="button" id="sched-detail-ok" class="sched-btn sched-primary">Đóng</button>
                </div>
            </div>
        </dialog>
    <?php endif; ?>
</section>
