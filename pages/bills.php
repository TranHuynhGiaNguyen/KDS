<?php

/**
 * SmartDine - Lịch sử bill: xem lại và in lại phiếu món ăn, hóa đơn đã thanh toán & phát tip trong ngày.
 * - Vai trò bếp: chỉ thấy tab Phiếu món ăn.
 * - Phục vụ: thấy Phiếu món ăn và Hóa đơn đã thanh toán.
 * - Admin / Quản lý ca: thấy thêm tab Phát tip cuối ngày (không tính vào doanh thu).
 */

require_once __DIR__ . '/../includes/bills.php';
require_once __DIR__ . '/../includes/tips.php';
require_once __DIR__ . '/../includes/restaurant.php';
require_once __DIR__ . '/../includes/http.php';
require_once __DIR__ . '/../includes/bill-summary.php';

$canSeeInvoices = canRoleAccessPage(currentRole(), 'payment');
$canManageTips  = in_array(currentRole(), ['admin', 'shift_manager'], true);

$requestedTab = (string) ($_GET['tab'] ?? 'items');
if ($requestedTab === 'tips' && $canManageTips) {
  $tab = 'tips';
} elseif ($requestedTab === 'invoices' && $canSeeInvoices) {
  $tab = 'invoices';
} else {
  $tab = 'items';
}

$tableCode = trim((string) ($_GET['table'] ?? ''));
$tableCode = preg_match('/^[A-Za-z0-9]{1,10}$/', $tableCode) ? strtoupper($tableCode) : '';
$date      = normalizeBillDate($_GET['date'] ?? null);
$tipDate   = normalizeTipDate($_GET['date'] ?? null);

$rows       = [];
$tipSummary = null;
$error      = '';

try {
  $pdo = getOrdersDb();

  if (
    $canManageTips &&
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' &&
    ($_POST['action'] ?? '') === 'payout_tips'
  ) {
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $requestToken = $_POST['csrf_token'] ?? '';
    if (
      !is_string($sessionToken) ||
      !is_string($requestToken) ||
      $sessionToken === '' ||
      $requestToken === '' ||
      !hash_equals($sessionToken, $requestToken)
    ) {
      $error = 'CSRF token không hợp lệ. Vui lòng tải lại trang.';
    } else {
      try {
        $postDate     = normalizeTipDate($_POST['tip_date'] ?? null);
        $postStaffId  = max(0, (int) ($_POST['staff_id'] ?? 0));
        $postMethod   = (string) ($_POST['payout_method'] ?? 'cash_drawer');
        $postNote     = (string) ($_POST['note'] ?? '');
        $payoutResult = payoutStaffTips($pdo, $postStaffId, $postDate, $postMethod, (int) ($_SESSION['user_id'] ?? 0), $postNote);
        $_SESSION['flash_success'] = 'Đã xác nhận phát ' . formatMoney($payoutResult['total_amount'])
          . ' (' . $payoutResult['invoice_count'] . ' bill) bằng '
          . (TIP_PAYOUT_METHODS[$payoutResult['payout_method']] ?? $payoutResult['payout_method']) . '.';
        redirectTo('index.php?page=bills&tab=tips&date=' . urlencode($postDate));
      } catch (InvalidArgumentException | RuntimeException $e) {
        $error = $e->getMessage();
        $tab   = 'tips';
      }
    }
  }

  if ($tab === 'tips') {
    $tipSummary = fetchDailyTipsSummary($pdo, $tipDate);
  } elseif ($tab === 'items') {
    $rows = fetchItemBills($pdo, $tableCode, $date);
  } else {
    $rows = fetchInvoiceList($pdo, $tableCode, $date);
  }
} catch (RuntimeException | PDOException $e) {
  error_log('bills page: ' . $e->getMessage());
  $error = 'Không tải được dữ liệu lịch sử bill, vui lòng thử lại.';
}

$statusLabels = ORDER_ITEM_STATUSES;
$restaurant   = getRestaurantInfo();
?>
<section class="page-heading no-print">
  <span class="eyebrow">LỊCH SỬ BILL<?= $canManageTips ? ' & PHÁT TIP' : '' ?></span>
  <h1><?= $tab === 'tips' ? 'Phát tip cuối ngày' : 'Lịch sử bill' ?></h1>
  <p>
    <?php if ($tab === 'tips'): ?>
      Tiền tip là khoản thu hộ – chi hộ, <b>không tính vào doanh thu bán hàng</b>. Xác nhận phát tip để chốt két chính xác cuối ngày.
    <?php else: ?>
      Xem lại và in lại phiếu món ăn<?= $canSeeInvoices ? ' và hóa đơn đã thanh toán' : '' ?>
    <?php endif; ?>
  </p>
</section>

<?php if ($error !== ''): ?>
  <div class="flash-alert flash-error no-print"><span><?= escapeHtml($error) ?></span></div>
<?php endif; ?>

<div class="bills-tabs no-print">
  <a class="<?= $tab === 'items' ? 'active' : '' ?>" href="index.php?page=bills&tab=items">Phiếu món ăn</a>
  <?php if ($canSeeInvoices): ?>
    <a class="<?= $tab === 'invoices' ? 'active' : '' ?>" href="index.php?page=bills&tab=invoices">Hóa đơn đã thanh toán</a>
  <?php endif; ?>
  <?php if ($canManageTips): ?>
    <a class="<?= $tab === 'tips' ? 'active' : '' ?>" href="index.php?page=bills&tab=tips">Phát tip cuối ngày</a>
  <?php endif; ?>
</div>

<?php if ($tab === 'tips' && $tipSummary !== null): ?>
  <form class="bills-filter no-print" method="get" action="index.php">
    <input type="hidden" name="page" value="bills">
    <input type="hidden" name="tab" value="tips">
    <input type="date" name="date" value="<?= escapeHtml($tipSummary['date']) ?>" aria-label="Ngày phát tip">
    <button class="btn" type="submit">Xem ngày</button>
    <a class="btn btn-outline" href="index.php?page=bills&tab=tips">Hôm nay</a>
    <button class="btn btn-outline" type="button" data-print-tips>In phiếu chốt Tip (76mm)</button>
  </form>

  <section class="tips-kpi-grid no-print">
    <div class="tips-kpi-card">
      <span class="tips-kpi-label">Tổng tip ngày <?= escapeHtml(date('d/m/Y', strtotime($tipSummary['date']))) ?></span>
      <strong class="tips-kpi-value"><?= formatMoney($tipSummary['total_tip']) ?></strong>
      <small>Thu hộ (không tính vào doanh thu)</small>
    </div>
    <div class="tips-kpi-card is-pending">
      <span class="tips-kpi-label">Chờ phát / Đã phát</span>
      <strong class="tips-kpi-value"><?= formatMoney($tipSummary['total_pending_tip']) ?></strong>
      <small>Đã phát: <b><?= formatMoney($tipSummary['total_paid_out_tip']) ?></b> · <?= (int) $tipSummary['pending_invoice_count'] ?> bill chờ</small>
    </div>
    <div class="tips-kpi-card">
      <span class="tips-kpi-label">Tip Tiền mặt / Tip QR</span>
      <strong class="tips-kpi-value"><?= formatMoney($tipSummary['cash_tip_total']) ?></strong>
      <small>Tip QR vào TK quán: <b><?= formatMoney($tipSummary['qr_tip_total']) ?></b></small>
    </div>
    <div class="tips-kpi-card is-drawer">
      <span class="tips-kpi-label">Tiền mặt dự kiến trong két</span>
      <strong class="tips-kpi-value"><?= formatMoney($tipSummary['expected_drawer_cash']) ?></strong>
      <small>DT TM <?= formatMoney($tipSummary['cash_revenue']) ?> + Tip TM <?= formatMoney($tipSummary['cash_tip_total']) ?> − Chi két <?= formatMoney($tipSummary['cash_drawer_tip_payout']) ?></small>
    </div>
  </section>

  <section class="panel bills-panel no-print" style="margin-bottom: 16px;">
    <h2 class="tips-section-title">Danh sách tip theo nhân viên</h2>
    <?php if ($tipSummary['staff_rows'] === []): ?>
      <p class="muted bills-empty">Chưa có hóa đơn nào có tiền tip trong ngày <?= escapeHtml(date('d/m/Y', strtotime($tipSummary['date']))) ?>.</p>
    <?php else: ?>
      <table class="bills-table">
        <thead>
          <tr>
            <th>Nhân viên</th>
            <th>Số bill</th>
            <th>Tip TM</th>
            <th>Tip QR</th>
            <th>Tổng tip</th>
            <th>Đã phát</th>
            <th>Chờ phát</th>
            <th>Xác nhận phát tip</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($tipSummary['staff_rows'] as $sr): ?>
            <tr>
              <td><b><?= escapeHtml($sr['staff_name']) ?></b></td>
              <td><?= (int) $sr['invoice_count'] ?></td>
              <td><?= formatMoney($sr['cash_tip_total']) ?></td>
              <td><?= formatMoney($sr['qr_tip_total']) ?></td>
              <td><b><?= formatMoney($sr['total_tip']) ?></b></td>
              <td><?= formatMoney($sr['paid_out_total']) ?></td>
              <td>
                <?php if ($sr['pending_total'] > 0): ?>
                  <b class="tips-pending-amt"><?= formatMoney($sr['pending_total']) ?></b>
                <?php else: ?>
                  <span class="status status-ready">Đã phát đủ</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($sr['pending_total'] > 0): ?>
                  <form class="tips-payout-form" method="post" action="index.php?page=bills&tab=tips&date=<?= escapeHtml($tipSummary['date']) ?>">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="action" value="payout_tips">
                    <input type="hidden" name="tip_date" value="<?= escapeHtml($tipSummary['date']) ?>">
                    <input type="hidden" name="staff_id" value="<?= (int) $sr['staff_id'] ?>">
                    <select name="payout_method" aria-label="Hình thức chi tip">
                      <?php foreach (TIP_PAYOUT_METHODS as $mKey => $mLabel): ?>
                        <option value="<?= escapeHtml($mKey) ?>"><?= escapeHtml($mLabel) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <input type="text" name="note" maxlength="255" placeholder="Ghi chú..." aria-label="Ghi chú phát tip">
                    <button class="btn btn-small" type="submit" data-confirm-payout="<?= escapeHtml('Xác nhận đã phát ' . formatMoney($sr['pending_total']) . ' tip cho ' . $sr['staff_name'] . '?') ?>">Phát tip</button>
                  </form>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="panel bills-panel no-print">
    <h2 class="tips-section-title">Lịch sử đã phát tip trong ngày</h2>
    <?php if ($tipSummary['payouts'] === []): ?>
      <p class="muted bills-empty">Chưa có phiếu chi tip nào trong ngày này.</p>
    <?php else: ?>
      <table class="bills-table">
        <thead>
          <tr>
            <th>Giờ phát</th>
            <th>Nhân viên nhận</th>
            <th>Số bill</th>
            <th>Hình thức chi</th>
            <th>Người chi</th>
            <th>Số tiền</th>
            <th>Ghi chú</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($tipSummary['payouts'] as $po): ?>
            <tr>
              <td><?= escapeHtml(date('H:i d/m/Y', strtotime($po['paid_at']))) ?></td>
              <td><b><?= escapeHtml($po['staff_name']) ?></b></td>
              <td><?= (int) $po['invoice_count'] ?></td>
              <td><?= escapeHtml(TIP_PAYOUT_METHODS[$po['payout_method']] ?? $po['payout_method']) ?></td>
              <td><?= escapeHtml($po['paid_by_name']) ?></td>
              <td><b><?= formatMoney((int) $po['total_amount']) ?></b></td>
              <td><?= escapeHtml((string) ($po['note'] ?? '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <!-- PHIẾU CHỐT PHÁT TIP KHỔ 76MM ĐỂ IN CUỐI NGÀY -->
  <div class="tip-print-slip">
    <div class="receipt">
      <div class="receipt-head">
        <b><?= escapeHtml($restaurant['name']) ?></b>
        <span><?= escapeHtml($restaurant['address']) ?></span>
        <span>Điện thoại: <?= escapeHtml($restaurant['phone']) ?></span>
      </div>
      <h2 class="receipt-title">PHIẾU CHỐT PHÁT TIP NGÀY</h2>
      <div class="receipt-meta">
        <div><span>Ngày</span><b><?= escapeHtml(date('d/m/Y', strtotime($tipSummary['date']))) ?></b></div>
        <div><span>Giờ in</span><b><?= escapeHtml(date('H:i d/m/Y')) ?></b></div>
        <div><span>Người lập</span><b><?= escapeHtml(currentUser()['fullname'] ?? '') ?></b></div>
      </div>
      <table class="receipt-items">
        <thead>
          <tr>
            <th>Nhân viên</th>
            <th>Bill</th>
            <th>Tổng tip</th>
            <th>Ký nhận</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($tipSummary['staff_rows'] === []): ?>
            <tr><td colspan="4" style="text-align:center;">Không có tip trong ngày</td></tr>
          <?php else: ?>
            <?php foreach ($tipSummary['staff_rows'] as $sr): ?>
              <tr>
                <td><?= escapeHtml($sr['staff_name']) ?></td>
                <td><?= (int) $sr['invoice_count'] ?></td>
                <td><?= escapeHtml(formatMoney($sr['total_tip'])) ?></td>
                <td>______</td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
      <div class="receipt-totals">
        <div class="summary-row"><span>Tip Tiền mặt</span><b><?= formatMoney($tipSummary['cash_tip_total']) ?></b></div>
        <div class="summary-row"><span>Tip Chuyển khoản QR</span><b><?= formatMoney($tipSummary['qr_tip_total']) ?></b></div>
        <div class="summary-row"><span>Đã phát từ két TM</span><b><?= formatMoney($tipSummary['cash_drawer_tip_payout']) ?></b></div>
        <div class="summary-row"><span>Đã chuyển khoản riêng</span><b><?= formatMoney($tipSummary['bank_tip_payout']) ?></b></div>
        <div class="summary-row"><span>Còn chờ phát</span><b><?= formatMoney($tipSummary['total_pending_tip']) ?></b></div>
        <div class="summary-row total"><span>Tổng tip (không tính DT)</span><b><?= formatMoney($tipSummary['total_tip']) ?></b></div>
        <div class="summary-row"><span>DT tiền mặt</span><b><?= formatMoney($tipSummary['cash_revenue']) ?></b></div>
        <div class="summary-row"><span>Tiền mặt dự kiến két</span><b><?= formatMoney($tipSummary['expected_drawer_cash']) ?></b></div>
      </div>
      <p class="receipt-thanks">Khoản thu hộ / chi hộ cho nhân viên.</p>
    </div>
  </div>

<?php else: ?>
  <form class="bills-filter no-print" method="get" action="index.php">
    <input type="hidden" name="page" value="bills">
    <input type="hidden" name="tab" value="<?= escapeHtml($tab) ?>">
    <input type="text" name="table" value="<?= escapeHtml($tableCode) ?>" placeholder="Mã bàn, ví dụ B05" maxlength="10" aria-label="Mã bàn">
    <input type="date" name="date" value="<?= escapeHtml($date) ?>" aria-label="Ngày">
    <button class="btn" type="submit">Lọc</button>
    <a class="btn btn-outline" href="index.php?page=bills&tab=<?= escapeHtml($tab) ?>">Xóa lọc</a>
  </form>

  <section class="panel bills-panel no-print">
    <?php if ($rows === []): ?>
      <p class="muted bills-empty"><?= $tab === 'items' ? 'Chưa có phiếu món ăn nào khớp bộ lọc.' : 'Chưa có hóa đơn nào khớp bộ lọc.' ?></p>
    <?php elseif ($tab === 'items'): ?>
      <table class="bills-table">
        <thead>
          <tr>
            <th>Giờ gọi món</th>
            <th>Bàn</th>
            <th>Món</th>
            <th>SL</th>
            <th>Nhân viên</th>
            <th>Trạng thái</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td><?= escapeHtml($row['sent_at']) ?></td>
              <td><b><?= escapeHtml($row['table']) ?></b></td>
              <td><?= escapeHtml($row['name']) ?><?= $row['note'] !== '' ? '<small class="bills-note">' . escapeHtml($row['note']) . '</small>' : '' ?></td>
              <td><?= $row['qty'] ?></td>
              <td><?= escapeHtml($row['staff']) ?></td>
              <td><span class="status status-<?= escapeHtml($statusLabels[$row['status']]['class']) ?>"><?= escapeHtml($statusLabels[$row['status']]['label']) ?></span></td>
              <td>
                <?php if ($row['status'] !== 'cancelled'): ?>
                  <button class="btn btn-small btn-outline" type="button" data-bill-print="<?= $row['id'] ?>">In lại</button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <table class="bills-table">
        <thead>
          <tr>
            <th>Giờ thanh toán</th>
            <th>Số hóa đơn</th>
            <th>Bàn</th>
            <th>Thu ngân</th>
            <th>Phương thức</th>
            <th>VAT</th>
            <th>Tổng tiền</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td><?= escapeHtml($row['paid_at']) ?></td>
              <td><b><?= escapeHtml($row['code']) ?></b></td>
              <td><?= escapeHtml($row['table']) ?></td>
              <td><?= escapeHtml($row['cashier']) ?></td>
              <td><?= escapeHtml($row['method']) ?></td>
              <td>
                <?php if (!empty($row['vat_requested'])): ?>
                  <?php if (!empty($row['vat_submitted'])): ?>
                    <span class="status status-ready" title="<?= escapeHtml($row['vat_company'] . ' · MST: ' . $row['vat_tax_code']) ?>">Đã khai báo</span>
                  <?php else: ?>
                    <span class="status status-pending">Chờ khai báo</span>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>
              <td>
                <b><?= formatMoney($row['payable_total']) ?></b>
                <?php if (!empty($row['tip_amount'])): ?>
                  <small class="bills-note">Gồm tip: <?= formatMoney($row['tip_amount']) ?></small>
                <?php endif; ?>
              </td>
              <td><a class="btn btn-small btn-outline" href="index.php?page=payment&table=<?= escapeHtml($row['table']) ?>&invoice=<?= $row['id'] ?>">Xem / In lại</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <p class="muted bills-limit">Hiển thị tối đa <?= BILLS_LIST_LIMIT ?> <?= $tab === 'items' ? 'phiếu' : 'hóa đơn' ?> gần nhất.</p>
  </section>
<?php endif; ?>
