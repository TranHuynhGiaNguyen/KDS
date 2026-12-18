<?php

/**
 * SmartDine - Trang Báo cáo Đánh giá nhân viên phục vụ (Admin & Quản lý ca).
 */

require_once __DIR__ . '/../includes/ratings.php';

if (!isLoggedIn() || !canRoleAccessPage(currentRole(), 'ratings')) {
    http_response_code(403);
    exit('Bạn không có quyền truy cập trang đánh giá nhân viên.');
}

$todayStr       = date('Y-m-d');
$range7Start    = date('Y-m-d', strtotime('-6 days'));
$range30Start   = date('Y-m-d', strtotime('-29 days'));
$thisMonthStart = date('Y-m-01');

$startDate         = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['start_date'] ?? '')) ? (string) $_GET['start_date'] : $range7Start;
$endDate           = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['end_date'] ?? '')) ? (string) $_GET['end_date'] : $todayStr;
$ratingStaffFilter = max(0, (int) ($_GET['staff_id'] ?? 0));
$ratingStarFilter  = max(0, min(5, (int) ($_GET['star'] ?? 0)));

if ($startDate > $endDate) {
    $tmp       = $startDate;
    $startDate = $endDate;
    $endDate   = $tmp;
}

$error         = '';
$ratingsReport = [
    'start_date'    => $startDate,
    'end_date'      => $endDate,
    'staff_options' => [],
    'summary'       => [
        'total_ratings'   => 0,
        'avg_rating'      => 0.0,
        'five_star_count' => 0,
        'five_star_rate'  => 0.0,
        'low_star_count'  => 0,
        'comment_count'   => 0,
        'star_counts'     => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0],
    ],
    'staff_rows'    => [],
    'rows'          => [],
];

try {
    $pdo           = getOrdersDb();
    $ratingsReport = fetchServiceRatingsReport($pdo, $startDate, $endDate, $ratingStaffFilter, $ratingStarFilter);
} catch (RuntimeException | PDOException $e) {
    error_log('ratings page: ' . $e->getMessage());
    $error = 'Không tải được dữ liệu đánh giá nhân viên, vui lòng thử lại.';
}

$rSum = $ratingsReport['summary'];
?>
<div class="dash-header">
  <div>
    <span class="eyebrow">STAFF SERVICE RATING &amp; CUSTOMER FEEDBACK</span>
    <h1>Đánh giá nhân viên phục vụ</h1>
    <p>Theo dõi điểm sao trung bình, phân bổ đánh giá 1–5 sao và nhận xét thực tế của khách hàng theo từng nhân viên.</p>
  </div>
</div>

<?php if ($error !== ''): ?>
  <div class="flash-alert flash-error"><span><?= escapeHtml($error) ?></span></div>
<?php endif; ?>

<section class="revenue-filter-toolbar no-print">
  <form class="revenue-filter-form" method="get" action="index.php">
    <input type="hidden" name="page" value="ratings">
    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
      <input type="date" name="start_date" value="<?= escapeHtml($startDate) ?>" aria-label="Từ ngày">
      <span style="color: #64748b; font-size: 13px;">đến</span>
      <input type="date" name="end_date" value="<?= escapeHtml($endDate) ?>" aria-label="Đến ngày">
      <select name="staff_id" aria-label="Lọc theo nhân viên" style="padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font: inherit; font-size: 13px;">
        <option value="0">Tất cả nhân viên</option>
        <?php foreach ($ratingsReport['staff_options'] as $opt): ?>
          <option value="<?= (int) $opt['id'] ?>" <?= $ratingStaffFilter === (int) $opt['id'] ? 'selected' : '' ?>>
            <?= escapeHtml((string) $opt['fullname']) ?><?= !empty($opt['employee_code']) ? (' (' . escapeHtml((string) $opt['employee_code']) . ')') : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <select name="star" aria-label="Lọc theo số sao" style="padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font: inherit; font-size: 13px;">
        <option value="0">Tất cả số sao</option>
        <?php for ($st = 5; $st >= 1; $st--): ?>
          <option value="<?= $st ?>" <?= $ratingStarFilter === $st ? 'selected' : '' ?>><?= $st ?> sao (<?= escapeHtml(RATING_LABELS[$st] ?? '') ?>)</option>
        <?php endfor; ?>
      </select>
    </div>

    <div class="quick-filter-chips">
      <a class="quick-chip <?= ($startDate === $todayStr && $endDate === $todayStr) ? 'active' : '' ?>" href="index.php?page=ratings&start_date=<?= $todayStr ?>&end_date=<?= $todayStr ?>">Hôm nay</a>
      <a class="quick-chip <?= ($startDate === $range7Start && $endDate === $todayStr) ? 'active' : '' ?>" href="index.php?page=ratings&start_date=<?= $range7Start ?>&end_date=<?= $todayStr ?>">7 ngày qua</a>
      <a class="quick-chip <?= ($startDate === $range30Start && $endDate === $todayStr) ? 'active' : '' ?>" href="index.php?page=ratings&start_date=<?= $range30Start ?>&end_date=<?= $todayStr ?>">30 ngày qua</a>
      <a class="quick-chip <?= ($startDate === $thisMonthStart && $endDate === $todayStr) ? 'active' : '' ?>" href="index.php?page=ratings&start_date=<?= $thisMonthStart ?>&end_date=<?= $todayStr ?>">Tháng này</a>
    </div>

    <button type="submit" class="btn btn-small btn-primary">Lọc dữ liệu</button>
    <button type="button" class="btn btn-small btn-outline" onclick="window.print()">In báo cáo</button>
  </form>
</section>

<div class="revenue-stats-grid">
  <div class="revenue-stat-card" style="border-top: 4px solid #eab308;">
    <div class="revenue-stat-head">
      <span>Điểm đánh giá trung bình</span>
      <span class="stat-trend-badge neutral"><?= date('d/m', strtotime($startDate)) ?> – <?= date('d/m', strtotime($endDate)) ?></span>
    </div>
    <div class="revenue-stat-value" style="color: #ca8a04;">
      <?= $rSum['total_ratings'] > 0 ? number_format((float) $rSum['avg_rating'], 2) : '—' ?>
      <span style="font-size: 16px; font-weight: 600; color: #64748b;">/ 5.0 ★</span>
    </div>
    <div class="revenue-stat-sub">Tính trên <b><?= number_format($rSum['total_ratings']) ?></b> lượt đánh giá</div>
  </div>

  <div class="revenue-stat-card" style="border-top: 4px solid #0284c7;">
    <div class="revenue-stat-head">
      <span>Tổng lượt đánh giá</span>
      <span class="stat-trend-badge neutral">Feedback</span>
    </div>
    <div class="revenue-stat-value" style="color: #0284c7;"><?= number_format($rSum['total_ratings']) ?> <span style="font-size: 16px; font-weight: 600; color: #64748b;">lượt</span></div>
    <div class="revenue-stat-sub">Có nhận xét chi tiết: <b><?= number_format($rSum['comment_count']) ?></b> lượt</div>
  </div>

  <div class="revenue-stat-card" style="border-top: 4px solid #16a34a;">
    <div class="revenue-stat-head">
      <span>Đánh giá 5 sao</span>
      <span class="stat-trend-badge positive"><?= number_format((float) $rSum['five_star_rate'], 1) ?>%</span>
    </div>
    <div class="revenue-stat-value" style="color: #16a34a;"><?= number_format($rSum['five_star_count']) ?> <span style="font-size: 16px; font-weight: 600; color: #64748b;">lượt</span></div>
    <div class="revenue-stat-sub">4★: <b><?= (int) $rSum['star_counts'][4] ?></b> · 3★: <b><?= (int) $rSum['star_counts'][3] ?></b></div>
  </div>

  <div class="revenue-stat-card" style="border-top: 4px solid #dc2626;">
    <div class="revenue-stat-head">
      <span>Cần chú ý (1–2 sao)</span>
      <span class="stat-trend-badge <?= $rSum['low_star_count'] > 0 ? 'negative' : 'positive' ?>"><?= $rSum['low_star_count'] > 0 ? 'Cần xem' : 'Tốt' ?></span>
    </div>
    <div class="revenue-stat-value" style="color: <?= $rSum['low_star_count'] > 0 ? '#dc2626' : '#16a34a' ?>;"><?= number_format($rSum['low_star_count']) ?> <span style="font-size: 16px; font-weight: 600; color: #64748b;">lượt</span></div>
    <div class="revenue-stat-sub">2★: <b><?= (int) $rSum['star_counts'][2] ?></b> · 1★: <b><?= (int) $rSum['star_counts'][1] ?></b></div>
  </div>
</div>

<section class="revenue-panel" style="margin-bottom: 20px;">
  <div class="revenue-panel-head">
    <h2>Xếp hạng &amp; phân bổ sao theo nhân viên</h2>
    <span class="muted"><?= count($ratingsReport['staff_rows']) ?> nhân viên có đánh giá</span>
  </div>
  <div style="overflow-x: auto;">
    <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
      <thead>
        <tr style="border-bottom: 2px solid #e2e8f0; color: #64748b; text-transform: uppercase; font-size: 12px;">
          <th style="padding: 10px 12px; text-align: left;">Nhân viên</th>
          <th style="padding: 10px 12px; text-align: left;">Mã NV</th>
          <th style="padding: 10px 12px; text-align: center;">Lượt</th>
          <th style="padding: 10px 12px; text-align: center;">Điểm TB</th>
          <th style="padding: 10px 8px; text-align: center;">5★</th>
          <th style="padding: 10px 8px; text-align: center;">4★</th>
          <th style="padding: 10px 8px; text-align: center;">3★</th>
          <th style="padding: 10px 8px; text-align: center;">2★</th>
          <th style="padding: 10px 8px; text-align: center;">1★</th>
          <th style="padding: 10px 12px; text-align: center;">Hài lòng (≥4★)</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($ratingsReport['staff_rows'] === []): ?>
          <tr>
            <td colspan="10" style="padding: 24px; text-align: center; color: #64748b;">Chưa có đánh giá nào trong khoảng thời gian đã chọn.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($ratingsReport['staff_rows'] as $sr): ?>
            <tr style="border-bottom: 1px solid #f1f5f9;">
              <td style="padding: 10px 12px; font-weight: 700;"><?= escapeHtml($sr['staff_name']) ?></td>
              <td style="padding: 10px 12px; color: #64748b;"><?= escapeHtml($sr['employee_code']) ?></td>
              <td style="padding: 10px 12px; text-align: center;"><?= (int) $sr['rating_count'] ?></td>
              <td style="padding: 10px 12px; text-align: center; font-weight: 700; color: #ca8a04;">★ <?= number_format((float) $sr['avg_rating'], 2) ?></td>
              <td style="padding: 10px 8px; text-align: center;"><?= (int) $sr['s5'] ?></td>
              <td style="padding: 10px 8px; text-align: center;"><?= (int) $sr['s4'] ?></td>
              <td style="padding: 10px 8px; text-align: center;"><?= (int) $sr['s3'] ?></td>
              <td style="padding: 10px 8px; text-align: center;"><?= (int) $sr['s2'] ?></td>
              <td style="padding: 10px 8px; text-align: center; color: <?= $sr['s1'] > 0 ? '#dc2626' : '#64748b' ?>;"><?= (int) $sr['s1'] ?></td>
              <td style="padding: 10px 12px; text-align: center; font-weight: 600; color: <?= $sr['happy_rate'] >= 80 ? '#16a34a' : ($sr['happy_rate'] >= 50 ? '#ca8a04' : '#dc2626') ?>;"><?= number_format((float) $sr['happy_rate'], 1) ?>%</td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="revenue-panel">
  <div class="revenue-panel-head">
    <h2>Chi tiết lượt đánh giá &amp; nhận xét của khách</h2>
    <span class="muted">Hiển thị tối đa 200 lượt gần nhất</span>
  </div>
  <div style="overflow-x: auto;">
    <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
      <thead>
        <tr style="border-bottom: 2px solid #e2e8f0; color: #64748b; text-transform: uppercase; font-size: 12px;">
          <th style="padding: 10px 12px; text-align: left;">Thời gian</th>
          <th style="padding: 10px 12px; text-align: left;">Hóa đơn</th>
          <th style="padding: 10px 12px; text-align: left;">Bàn</th>
          <th style="padding: 10px 12px; text-align: left;">Nhân viên</th>
          <th style="padding: 10px 12px; text-align: center;">Số sao</th>
          <th style="padding: 10px 12px; text-align: left;">Nhận xét</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($ratingsReport['rows'] === []): ?>
          <tr>
            <td colspan="6" style="padding: 24px; text-align: center; color: #64748b;">Không có lượt đánh giá nào khớp bộ lọc.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($ratingsReport['rows'] as $row): ?>
            <tr style="border-bottom: 1px solid #f1f5f9;">
              <td style="padding: 10px 12px; white-space: nowrap; color: #475569;"><?= escapeHtml(date('H:i d/m/Y', strtotime($row['rated_at']))) ?></td>
              <td style="padding: 10px 12px; white-space: nowrap;">
                <a href="index.php?page=payment&table=<?= urlencode($row['table_code']) ?>&invoice=<?= (int) $row['invoice_id'] ?>" style="font-weight: 700; color: #2563eb; text-decoration: none;">
                  <?= escapeHtml($row['invoice_code']) ?>
                </a>
              </td>
              <td style="padding: 10px 12px; font-weight: 600;"><?= escapeHtml($row['table_code']) ?></td>
              <td style="padding: 10px 12px;"><?= escapeHtml($row['staff_name']) ?></td>
              <td style="padding: 10px 12px; text-align: center; white-space: nowrap;">
                <span style="color: #eab308; letter-spacing: 1px;"><?= escapeHtml(renderStars((int) $row['rating'])) ?></span>
                <small style="display: block; color: #64748b;"><?= escapeHtml(RATING_LABELS[(int) $row['rating']] ?? '') ?></small>
              </td>
              <td style="padding: 10px 12px; color: #334155;"><?= $row['comment'] !== '' ? escapeHtml($row['comment']) : '<span style="color:#94a3b8;">—</span>' ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
