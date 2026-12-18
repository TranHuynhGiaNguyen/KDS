<?php
require_once __DIR__ . '/../includes/bill-summary.php';
require_once __DIR__ . '/../includes/checkout.php';
require_once __DIR__ . '/../includes/receipt.php';
require_once __DIR__ . '/../includes/vietqr.php';
require_once __DIR__ . '/../includes/vouchers.php';
require_once __DIR__ . '/../includes/ratings.php';
require_once __DIR__ . '/../includes/vat-invoice.php';
require_once __DIR__ . '/../includes/payment-gateway.php';

$tableCode  = normalizeTableCode($_GET['table'] ?? null);
$paymentUrl = 'index.php?page=payment&table=' . $tableCode;
$invoiceId  = (int) ($_GET['invoice'] ?? 0);

$isPost       = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$action       = $isPost ? ($_POST['action'] ?? '') : '';
$voucherCode  = $isPost ? strtoupper(trim((string) ($_POST['voucher_code'] ?? ''))) : strtoupper(trim((string) ($_GET['voucher'] ?? '')));
$method       = $isPost && isset(PAYMENT_METHODS[$_POST['pay'] ?? '']) ? $_POST['pay'] : 'cash';
$cashReceived = $isPost ? (int) ($_POST['cash_received'] ?? 0) : 0;
$waiterId     = $isPost ? (int) ($_POST['waiter_id'] ?? 0) : 0;
$canInlineRate = currentRole() === 'staff';
$tipAmount     = $isPost ? max(0, (int) preg_replace('/\D+/', '', (string) ($_POST['tip_amount'] ?? '0'))) : 0;
$vatRequested  = $isPost && !empty($_POST['vat_requested']) && $_POST['vat_requested'] !== '0';
$ratingScore   = ($canInlineRate && $isPost) ? (int) ($_POST['rating'] ?? 0) : 0;
$ratingComment = ($canInlineRate && $isPost) ? trim((string) ($_POST['rating_comment'] ?? '')) : '';

$error         = '';
$warning       = '';
$items         = [];
$invoice       = null;
$invoiceRating = null;
$blockers      = [];
$orderId       = null;
$waiters       = [];
$ratingsMap    = [];
$guestCount    = 0;

if (!function_exists('payInitials')) {
  function payInitials(string $name): string
  {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    if ($parts === []) {
      return 'NV';
    }
    $first = mb_substr($parts[0], 0, 1);
    $last  = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
  }
}

try {
  $pdo = getOrdersDb();
  ensureInvoiceExtrasSchema($pdo);

  if ($action === 'pay') {
    try {
      if ($method === 'qr') {
        throw new CheckoutException('Chuyển khoản QR chỉ tự động hoàn tất và đóng bàn khi Webhook xác nhận tiền đã về tài khoản. Nếu khách trả tiền mặt, vui lòng chọn Tiền mặt.');
      }
      $newInvoiceId = checkoutTable(
        $pdo,
        $tableCode,
        ['type' => DISCOUNT_NONE, 'value' => 0, 'voucher_code' => $voucherCode],
        $method,
        $cashReceived,
        (int) $_SESSION['user_id'],
        $waiterId > 0 ? $waiterId : null,
        ($canInlineRate && $ratingScore >= RATING_MIN && $ratingScore <= RATING_MAX) ? $ratingScore : null,
        $canInlineRate ? $ratingComment : '',
        [],
        $tipAmount,
        $vatRequested
      );
      redirectTo('index.php?page=payment&table=' . urlencode($tableCode) . '&invoice=' . $newInvoiceId);
    } catch (CheckoutException $e) {
      $error = $e->getMessage();
    }
  }

  if ($invoiceId > 0) {
    $invoice = fetchInvoice($pdo, $invoiceId);
    if ($invoice === null || $invoice['table'] !== $tableCode) {
      $invoice = null;
      $error   = 'Không tìm thấy hóa đơn.';
    } else {
      $invoiceRating = fetchInvoiceRating($pdo, $invoiceId);
    }
  }

  if ($invoice === null) {
    $items      = fetchTableItems($pdo, $tableCode);
    $blockers   = findCheckoutBlockers($items);
    $orderId    = fetchOpenOrderId($pdo, $tableCode);
    $waiters    = fetchWaiters($pdo);
    $ratingsMap = fetchWaiterAverageRatingsMap($pdo);
    $assignment = getActiveTableAssignment($tableCode, $pdo);
    $guestCount = (int) ($assignment['guest_count'] ?? 0);

    if ($waiterId <= 0) {
      $suggested = suggestWaiterId($pdo, $tableCode, (int) $_SESSION['user_id'], currentRole());
      if ($suggested === null && !empty($assignment['waiter_id'])) {
        $suggested = (int) $assignment['waiter_id'];
      }
      if ($suggested === null && $waiters !== []) {
        $suggested = (int) $waiters[0]['id'];
      }
      $waiterId = $suggested ?? 0;
    }
  }
} catch (RuntimeException | PDOException $e) {
  error_log('payment page: ' . $e->getMessage());
  $error = 'Không xử lý được thanh toán, vui lòng thử lại.';
}

$isPaid = $invoice !== null;
$bank   = getRestaurantInfo()['bank'];

$appliedVoucher  = null;
$initialDiscount = ['type' => DISCOUNT_NONE, 'value' => 0, 'voucher_code' => null];

if ($isPaid) {
  $bill         = $invoice['bill'];
  $method       = $invoice['method'];
  $cashReceived = $invoice['cash_received'];
  $change       = $invoice['change'];
  $tipAmount    = (int) ($invoice['tip_amount'] ?? 0);
  $vatRequested = !empty($invoice['vat_requested']);
  $payableTotal = (int) ($invoice['payable_total'] ?? ((int) $bill['total'] + $tipAmount));
} else {
  if ($voucherCode !== '') {
    $preLines = buildBillLines($items, getBillingConfig()['excluded_statuses']);
    $preSub   = array_sum(array_column($preLines, 'amount'));
    $vCheck   = validateVoucher($voucherCode, $preSub, $pdo);
    if (!empty($vCheck['valid'])) {
      $appliedVoucher  = $vCheck;
      $voucherCode     = (string) $vCheck['code'];
      $initialDiscount = [
        'type'                => $vCheck['discount_type'],
        'value'               => (int) $vCheck['discount_value'],
        'max_discount_amount' => (int) ($vCheck['max_discount_amount'] ?? 0),
        'voucher_code'        => $voucherCode,
      ];
    } else {
      if ($error === '') {
        $error = $vCheck['message'] ?? 'Mã voucher không hợp lệ.';
      }
      $voucherCode = '';
    }
  }
  try {
    $bill = calculateBill($items, $initialDiscount);
  } catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
    $bill  = calculateBill($items);
  }
  $change       = 0;
  $payableTotal = (int) $bill['total'] + $tipAmount;
}

$qrPayload             = $isPaid ? '' : buildInvoiceQrPayload($orderId, $tableCode, $payableTotal);
$gatewayCfg            = getPaymentGatewayConfig();
$autoConfirmConfigured = ($gatewayCfg['webhook_secret'] ?? '') !== '';
if (!$isPaid && $orderId !== null && $payableTotal > 0) {
  upsertPaymentIntent(
    $pdo,
    $orderId,
    $tableCode,
    $payableTotal,
    $initialDiscount,
    $tipAmount,
    $vatRequested,
    $waiterId > 0 ? $waiterId : null,
    ($canInlineRate && $ratingScore >= RATING_MIN && $ratingScore <= RATING_MAX) ? $ratingScore : null,
    $canInlineRate ? $ratingComment : ''
  );
}

if ($blockers !== [] && !$isPaid) {
  $warning = checkoutBlockersMessage($blockers);
}

$activeWaiter = null;
foreach ($waiters as $w) {
  if ((int) $w['id'] === $waiterId) {
    $activeWaiter = $w;
    break;
  }
}
$activeWaiterRating = ($activeWaiter && isset($ratingsMap[(int) $activeWaiter['id']]))
  ? $ratingsMap[(int) $activeWaiter['id']]
  : null;
$activeVoucherCode = ($appliedVoucher !== null && !empty($appliedVoucher['code']))
  ? (string) $appliedVoucher['code']
  : '';
$vatPercent = round(((float) ($bill['vat_rate'] ?? 0.08)) * 100, 1);
$initialStep = $isPaid ? 3 : ($isPost && $error !== '' ? 2 : 1);
?>
<div class="pk-shell" id="pk-shell" data-initial-step="<?= $initialStep ?>">
  <!-- THANH TIÊU ĐỀ TRÊN: CHỈ GIỮ QUAY LẠI | BÀN <MÃ> - SỐ KHÁCH -->
  <header class="pk-topbar">
    <a class="pk-back-btn no-print"
      href="<?= $isPaid ? 'index.php?page=staff' : ('index.php?page=table-order&table=' . escapeHtml($tableCode)) ?>"
      data-pk-back>
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <polyline points="15 18 9 12 15 6"></polyline>
      </svg>
      <span>Quay lại</span>
    </a>

    <div class="pk-table-pill">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <rect x="3" y="7" width="18" height="11" rx="2"></rect>
        <path d="M7 7V5a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v2"></path>
      </svg>
      <span>Bàn <?= escapeHtml($tableCode) ?><?= (!$isPaid && $guestCount > 0) ? (' - Số khách: ' . (int) $guestCount) : '' ?></span>
    </div>

    <div class="pk-topbar-spacer" aria-hidden="true"></div>
  </header>

  <div id="payment-alerts" class="pk-alerts">
    <?php if ($error !== ''): ?>
      <div class="flash-alert flash-error"><span><?= escapeHtml($error) ?></span></div>
    <?php endif; ?>
    <?php if ($warning !== ''): ?>
      <div class="flash-alert flash-warning"><span><?= escapeHtml($warning) ?></span></div>
    <?php endif; ?>
  </div>

  <?php if (empty($bill['lines'])): ?>
    <section class="pk-empty">
      <h2>Bàn <?= escapeHtml($tableCode) ?> chưa có món nào để thanh toán</h2>
      <a class="btn" href="index.php?page=staff">Về sơ đồ bàn</a>
    </section>

  <?php elseif ($isPaid): ?>
    <!-- BƯỚC 03: HOÀN THÀNH -->
    <main class="pk-body pk-body-done">
      <section class="pk-done-card">
        <div class="pk-done-icon" aria-hidden="true">✓</div>
        <h1>Thanh toán thành công</h1>
        <p class="pk-done-sub">
          Mã hóa đơn <b><?= escapeHtml($invoice['code']) ?></b> · <?= escapeHtml($invoice['paid_at']) ?>
          <br>Thu ngân: <b><?= escapeHtml($invoice['cashier']) ?></b> · Phương thức: <b><?= escapeHtml(PAYMENT_METHODS[$method] ?? $method) ?></b>
        </p>

        <div class="pk-done-summary">
          <div class="pk-sum-row"><span>Tổng tiền hàng</span><b><?= formatMoney((int) $bill['subtotal']) ?></b></div>
          <?php if ((int) $bill['discount_amount'] > 0): ?>
            <div class="pk-sum-row is-discount">
              <span>Giảm giá<?= !empty($bill['voucher_code']) ? ' (' . escapeHtml($bill['voucher_code']) . ')' : '' ?></span>
              <b>−<?= formatMoney((int) $bill['discount_amount']) ?></b>
            </div>
          <?php endif; ?>
          <?php if ((int) $bill['service_fee'] > 0): ?>
            <div class="pk-sum-row"><span>Phí phục vụ (<?= escapeHtml($bill['service_rate'] * 100) ?>%)</span><b><?= formatMoney((int) $bill['service_fee']) ?></b></div>
          <?php endif; ?>
          <div class="pk-sum-row"><span>VAT (<?= escapeHtml($vatPercent) ?>%)</span><b><?= formatMoney((int) $bill['vat']) ?></b></div>
          <?php if ($tipAmount > 0): ?>
            <div class="pk-sum-row"><span>Tiền tip nhân viên</span><b>+<?= formatMoney($tipAmount) ?></b></div>
          <?php endif; ?>
          <div class="pk-sum-row is-grand"><span>Đã thanh toán</span><b class="pk-grand-amount"><?= formatMoney($payableTotal) ?></b></div>
          <?php if ($method === 'cash'): ?>
            <div class="pk-sum-row"><span>Khách đưa</span><b><?= formatMoney($cashReceived) ?></b></div>
            <div class="pk-sum-row"><span>Tiền thừa trả khách</span><b><?= formatMoney($change) ?></b></div>
          <?php endif; ?>
          <?php if ($invoiceRating !== null && $invoiceRating['rating'] !== null): ?>
            <div class="pk-sum-row pk-done-rating">
              <span>Đánh giá phục vụ</span>
              <b><span class="pk-star"><?= escapeHtml(renderStars((int) $invoiceRating['rating'])) ?></span> (<?= escapeHtml(RATING_LABELS[(int) $invoiceRating['rating']] ?? '') ?>)</b>
            </div>
            <?php if ($invoiceRating['comment'] !== ''): ?>
              <div class="pk-done-rating-note">“<?= escapeHtml($invoiceRating['comment']) ?>”</div>
            <?php endif; ?>
          <?php endif; ?>
        </div>

        <?php if ($vatRequested && !empty($invoice['vat_url'])): ?>
          <?php $vatReq = $invoice['vat_request'] ?? null; ?>
          <div class="pk-vat-box">
            <h3>Mã QR khai báo thông tin xuất hóa đơn VAT</h3>
            <?php if ($vatReq && !empty($vatReq['submitted_at'])): ?>
              <p class="pk-vat-status is-done">✓ Khách đã khai báo thông tin xuất hóa đơn VAT</p>
              <dl class="pk-vat-info">
                <div><dt>Đơn vị</dt><dd><?= escapeHtml($vatReq['company_name']) ?></dd></div>
                <div><dt>MST</dt><dd><?= escapeHtml($vatReq['tax_code']) ?></dd></div>
                <div><dt>Địa chỉ</dt><dd><?= escapeHtml($vatReq['address']) ?></dd></div>
                <div><dt>Email</dt><dd><?= escapeHtml($vatReq['email']) ?></dd></div>
              </dl>
            <?php else: ?>
              <p class="pk-vat-help">Khách quét mã QR này (hoặc quét trên hóa đơn giấy) để điền thông tin công ty nhận hóa đơn VAT điện tử.</p>
              <div class="pk-vat-qr" data-vat-qr="<?= escapeHtml($invoice['vat_url']) ?>"></div>
              <a class="pk-vat-link" href="<?= escapeHtml($invoice['vat_url']) ?>" target="_blank" rel="noopener"><?= escapeHtml($invoice['vat_url']) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="pk-done-actions no-print">
          <button class="pk-btn-outline" type="button" data-print-invoice>In hóa đơn</button>
          <a class="pk-btn-primary" href="index.php?page=staff">Về sơ đồ bàn</a>
        </div>
      </section>
    </main>

    <footer class="pk-footer no-print">
      <div class="pk-stepper" aria-label="Tiến trình thanh toán">
        <div class="pk-step is-done"><span class="pk-step-dot">✓</span><span class="pk-step-label">01.Kiểm đồ</span></div>
        <div class="pk-step-line is-done"></div>
        <div class="pk-step is-done"><span class="pk-step-dot">✓</span><span class="pk-step-label">02.Thanh toán</span></div>
        <div class="pk-step-line is-done"></div>
        <div class="pk-step is-done is-active"><span class="pk-step-dot">✓</span><span class="pk-step-label">03.Hoàn thành</span></div>
      </div>
      <div class="pk-footer-cta">
        <button class="pk-btn-next is-solid" type="button" data-print-invoice>In hóa đơn</button>
      </div>
    </footer>

  <?php else: ?>
    <form class="pk-form" method="post" action="<?= escapeHtml($paymentUrl) ?>"
      data-payment-form
      data-subtotal="<?= (int) $bill['subtotal'] ?>"
      data-total="<?= (int) $bill['total'] ?>"
      data-tip="<?= $tipAmount ?>"
      data-payable="<?= $payableTotal ?>"
      data-table="<?= escapeHtml($tableCode) ?>"
      data-calculate-url="api/payment-calculate.php"
      data-order-id="<?= (int) ($orderId ?? 0) ?>"
      data-status-url="api/payment-status.php"
      data-auto-confirm="<?= $autoConfirmConfigured ? '1' : '0' ?>"
      data-applied-voucher="<?= escapeHtml($activeVoucherCode) ?>"
      data-qr-payload="<?= escapeHtml($qrPayload) ?>">

      <input type="hidden" name="tip_amount" id="pk-tip-hidden" value="<?= $tipAmount ?>">
      <input type="hidden" name="waiter_id" id="pk-waiter-hidden" value="<?= $waiterId ?>">
      <input type="hidden" name="pay" id="pk-pay-hidden" value="<?= escapeHtml($method) ?>">

      <!-- BƯỚC 01: KIỂM ĐỒ & NHẬP VOUCHER (KHÔNG CÓ CỘT ƯU ĐÃI NGÂN HÀNG) -->
      <section class="pk-step-panel<?= $initialStep === 1 ? '' : ' is-hidden' ?>" data-pk-panel="1">
        <div class="pk-step1-wrap">
          <div class="pk-items-head">
            <h2>Món đã gọi</h2>
            <span>S/L</span>
          </div>

          <div class="pk-items-list">
            <?php foreach ($bill['lines'] as $line): ?>
              <div class="pk-item-row">
                <span class="pk-item-name"><?= escapeHtml($line['name']) ?></span>
                <span class="pk-item-qty"><?= number_format((float) $line['qty'], 1, '.', '') ?></span>
              </div>
            <?php endforeach; ?>
          </div>

          <div class="pk-voucher-box">
            <label class="pk-voucher-label" for="input-payment-voucher">Nhập mã Voucher (nếu có)</label>
            <div class="pk-voucher-controls">
              <input class="pk-input pk-upper" type="text" name="voucher_code" id="input-payment-voucher"
                placeholder="Nhập mã voucher..." value="<?= escapeHtml($voucherCode) ?>" autocomplete="off">
              <button class="pk-btn-apply" type="button" data-apply-discount>Áp dụng</button>
              <button class="pk-btn-clear" type="button" data-clear-voucher<?= $activeVoucherCode !== '' ? '' : ' hidden' ?>>Gỡ mã</button>
            </div>
            <div class="pk-voucher-feedback<?= $activeVoucherCode !== '' ? ' is-applied' : '' ?>" data-voucher-feedback>
              <span data-voucher-feedback-text>
                <?php if ($activeVoucherCode !== ''): ?>
                  ✓ Đang áp dụng mã <b><?= escapeHtml($activeVoucherCode) ?></b> — Giảm <b>−<?= formatMoney((int) $bill['discount_amount']) ?></b><?= !empty($bill['voucher_capped_by_50']) ? ' (trần tối đa 50%)' : '' ?>.
                <?php else: ?>
                  Tối đa 50% tạm tính hóa đơn (tối đa <b data-voucher-cap-amount><?= formatMoney(calculateVoucherBillCap((int) $bill['subtotal'])) ?></b>).
                <?php endif; ?>
              </span>
            </div>
          </div>
        </div>
      </section>

      <!-- BƯỚC 02: THANH TOÁN (BỐ CỤC 2 CỘT GIỐNG ẢNH) -->
      <section class="pk-step-panel<?= $initialStep === 2 ? '' : ' is-hidden' ?>" data-pk-panel="2">
        <div class="pk-step2-grid">
          <!-- CỘT TRÁI: THÔNG TIN THANH TOÁN -->
          <div class="pk-col-left">
            <h2 class="pk-col-title">Thông tin thanh toán</h2>

            <div class="pk-pink-notice">
              Đây là thông tin đơn hàng, bạn chỉ trả tiền khi nhận được <b>PHIẾU THANH TOÁN</b>
            </div>

            <div class="pk-bill-lines">
              <?php foreach ($bill['lines'] as $line): ?>
                <div class="pk-bill-line">
                  <span><?= number_format((float) $line['qty'], 1, '.', '') ?>x <?= escapeHtml($line['name']) ?></span>
                  <span><?= formatMoney((int) $line['amount']) ?></span>
                </div>
              <?php endforeach; ?>
            </div>

            <div class="pk-bill-totals" id="pk-bill-totals">
              <div class="pk-sum-row is-strong">
                <span>Tổng tiền hàng</span>
                <b data-bill-subtotal><?= formatMoney((int) $bill['subtotal']) ?></b>
              </div>
              <div class="pk-sum-row">
                <span>Tiền hàng được áp dụng khuyến mãi</span>
                <span data-bill-subtotal><?= formatMoney((int) $bill['subtotal']) ?></span>
              </div>
              <div class="pk-sum-row is-discount" data-discount-row<?= (int) $bill['discount_amount'] > 0 ? '' : ' hidden' ?>>
                <span data-discount-label>
                  <?= !empty($bill['voucher_code']) ? ('Voucher ' . escapeHtml($bill['voucher_code'])) : 'Giảm giá' ?>
                </span>
                <span data-discount-amount>−<?= formatMoney((int) $bill['discount_amount']) ?></span>
              </div>
              <div class="pk-sum-row">
                <span data-vat-label>VAT (<?= escapeHtml($vatPercent) ?>%)</span>
                <span data-bill-vat><?= formatMoney((int) $bill['vat']) ?></span>
              </div>
              <div class="pk-sum-row is-tip" data-tip-row<?= $tipAmount > 0 ? '' : ' hidden' ?>>
                <span>Tiền tip nhân viên</span>
                <span data-tip-display>+<?= formatMoney($tipAmount) ?></span>
              </div>
            </div>
          </div>

          <!-- CỘT PHẢI: GHI NHẬN CHO NHÂN VIÊN -->
          <div class="pk-col-right">
            <h2 class="pk-col-title">Ghi nhận cho nhân viên</h2>

            <div class="pk-staff-card">
              <div class="pk-staff-avatar" data-staff-avatar>
                <?= escapeHtml(payInitials($activeWaiter ? (string) $activeWaiter['fullname'] : 'NV')) ?>
              </div>
              <div class="pk-staff-name" data-staff-name>
                <?= escapeHtml($activeWaiter ? (string) $activeWaiter['fullname'] : 'Chưa chọn nhân viên') ?>
              </div>
              <div class="pk-staff-rating" data-staff-rating>
                <?php if ($activeWaiterRating !== null): ?>
                  Điểm đánh giá: <span class="pk-star">★</span> <b><?= number_format((float) $activeWaiterRating['avg'], 1) ?></b>
                <?php else: ?>
                  Chưa có đánh giá
                <?php endif; ?>
              </div>

              <?php if ($waiters !== []): ?>
                <select class="pk-waiter-select" id="pk-waiter-select" aria-label="Đổi nhân viên phục vụ">
                  <option value="0" data-name="Chưa chọn nhân viên" data-initials="NV" data-avg="" data-count="0">Chọn nhân viên phục vụ</option>
                  <?php foreach ($waiters as $w): ?>
                    <?php $rm = $ratingsMap[(int) $w['id']] ?? null; ?>
                    <option value="<?= (int) $w['id'] ?>"
                      data-name="<?= escapeHtml((string) $w['fullname']) ?>"
                      data-initials="<?= escapeHtml(payInitials((string) $w['fullname'])) ?>"
                      data-avg="<?= $rm !== null ? number_format((float) $rm['avg'], 1) : '' ?>"
                      data-count="<?= $rm !== null ? (int) $rm['count'] : 0 ?>"
                      <?= (int) $w['id'] === $waiterId ? 'selected' : '' ?>>
                      <?= escapeHtml((string) $w['fullname']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </div>

            <?php if ($canInlineRate): ?>
              <div class="pk-inline-rating" data-pk-inline-rating>
                <div class="pk-inline-rating-head">Đánh giá phục vụ</div>
                <div class="pk-star-rating" role="radiogroup" aria-label="Đánh giá nhân viên phục vụ">
                  <?php for ($star = RATING_MAX; $star >= RATING_MIN; $star--): ?>
                    <input type="radio" id="pk-star-<?= $star ?>" name="rating" value="<?= $star ?>"
                      data-rating-text="<?= escapeHtml(RATING_LABELS[$star]) ?>"
                      <?= $ratingScore === $star ? 'checked' : '' ?>>
                    <label for="pk-star-<?= $star ?>" title="<?= escapeHtml(RATING_LABELS[$star]) ?>">★</label>
                  <?php endfor; ?>
                </div>
                <p class="pk-rating-hint" data-pk-rating-label>
                  <?= ($ratingScore >= RATING_MIN && $ratingScore <= RATING_MAX) ? escapeHtml(RATING_LABELS[$ratingScore]) : 'Chạm vào ngôi sao để đánh giá (không bắt buộc)' ?>
                </p>
                <textarea class="pk-rating-comment" id="pk-rating-comment" name="rating_comment" rows="2" maxlength="255"
                  placeholder="Nhận xét phục vụ (không bắt buộc)..."><?= escapeHtml($ratingComment) ?></textarea>
              </div>
            <?php endif; ?>

            <div class="pk-tip-presets" role="group" aria-label="Chọn nhanh tiền tip">
              <button type="button" class="pk-tip-btn<?= $tipAmount === 30000 ? ' is-selected' : '' ?>" data-tip-preset="30000">+ 30.000 đ</button>
              <button type="button" class="pk-tip-btn<?= $tipAmount === 100000 ? ' is-selected' : '' ?>" data-tip-preset="100000">+ 100.000 đ</button>
              <button type="button" class="pk-tip-btn<?= $tipAmount === 50000 ? ' is-selected' : '' ?>" data-tip-preset="50000">+ 50.000 đ</button>
            </div>

            <div class="pk-tip-custom">
              <input type="number" id="pk-tip-input" min="0" step="1000" inputmode="numeric"
                value="<?= $tipAmount > 0 ? $tipAmount : '' ?>"
                placeholder="Hoặc nhập số tiền tip ...">
              <span>đ</span>
            </div>
          </div>
        </div>
      </section>

      <!-- THANH TỔNG TIỀN + STEPPER + NÚT DƯỚI CÙNG -->
      <footer class="pk-footer">
        <div class="pk-footer-left">
          <div class="pk-footer-summary<?= $initialStep === 2 ? '' : ' is-hidden' ?>" data-pk-step2-only>
            <div class="pk-grand-block">
              <span class="pk-grand-label">Tổng tiền cần thanh toán</span>
              <strong class="pk-grand-amount" data-payable-total><?= formatMoney($payableTotal) ?></strong>
            </div>

            <label class="pk-vat-check">
              <input type="checkbox" name="vat_requested" id="pk-vat-checkbox" value="1" <?= $vatRequested ? 'checked' : '' ?>>
              <span>Xuất hóa đơn VAT</span>
            </label>
          </div>

          <div class="pk-stepper" aria-label="Tiến trình thanh toán">
            <button type="button" class="pk-step<?= $initialStep === 1 ? ' is-active' : ' is-done' ?>" data-pk-goto="1">
              <span class="pk-step-dot"><?= $initialStep === 1 ? '' : '✓' ?></span>
              <span class="pk-step-label">01.Kiểm đồ</span>
            </button>
            <div class="pk-step-line<?= $initialStep >= 2 ? ' is-done' : '' ?>" data-pk-line="1"></div>
            <button type="button" class="pk-step<?= $initialStep === 2 ? ' is-active' : '' ?>" data-pk-goto="2">
              <span class="pk-step-dot"></span>
              <span class="pk-step-label">02.Thanh toán</span>
            </button>
            <div class="pk-step-line" data-pk-line="2"></div>
            <div class="pk-step" data-pk-step="3">
              <span class="pk-step-dot"></span>
              <span class="pk-step-label">03.Hoàn thành</span>
            </div>
          </div>
        </div>

        <div class="pk-footer-cta">
          <button type="button" class="pk-btn-next" data-pk-next-btn<?= $initialStep === 1 ? '' : ' hidden' ?>>Tiếp tục</button>
          <button type="button" class="pk-btn-next" data-pk-open-pay<?= $initialStep === 2 ? '' : ' hidden' ?>>Thanh toán ngay</button>
        </div>
      </footer>

      <!-- MODAL CHỌN PHƯƠNG THỨC THANH TOÁN (TIỀN MẶT / CHUYỂN KHOẢN QR WEBHOOK) -->
      <div class="pk-modal-backdrop" id="pk-pay-modal" hidden>
        <div class="pk-modal" role="dialog" aria-modal="true" aria-labelledby="pk-modal-title">
          <div class="pk-modal-head">
            <div>
              <h3 id="pk-modal-title">Chọn phương thức thanh toán</h3>
              <p>Cần thanh toán: <strong class="pk-grand-amount" data-payable-total><?= formatMoney($payableTotal) ?></strong></p>
            </div>
            <button type="button" class="pk-modal-close" data-pk-close-modal aria-label="Đóng">×</button>
          </div>

          <div class="pk-pay-tabs" role="tablist">
            <button type="button" class="pk-pay-tab<?= $method === 'cash' ? ' is-active' : '' ?>" data-pay-tab="cash" role="tab">Tiền mặt</button>
            <button type="button" class="pk-pay-tab<?= $method === 'qr' ? ' is-active' : '' ?>" data-pay-tab="qr" role="tab">Chuyển khoản QR</button>
          </div>

          <div class="pk-pay-pane<?= $method === 'cash' ? '' : ' is-hidden' ?>" data-pay-pane="cash">
            <label class="pk-modal-label" for="pk-cash-input">Tiền khách đưa (đ)</label>
            <input class="pk-input pk-cash-input" type="number" name="cash_received" id="pk-cash-input"
              min="0" step="1000" inputmode="numeric"
              value="<?= $cashReceived > 0 ? escapeHtml($cashReceived) : '' ?>"
              placeholder="Nhập số tiền khách đưa...">
            <div class="pk-quick-cash" data-quick-cash></div>
            <div class="cash-change" data-cash-change hidden>
              <span data-cash-change-label>Tiền thừa trả khách</span>
              <b data-cash-change-value></b>
            </div>
            <button class="pk-btn-confirm" type="submit" name="action" value="pay" data-pay-submit-cash>
              Xác nhận thanh toán tiền mặt (<span data-payable-total><?= formatMoney($payableTotal) ?></span>)
            </button>
          </div>

          <div class="pk-pay-pane<?= $method === 'qr' ? '' : ' is-hidden' ?>" data-pay-pane="qr">
            <div class="qr-image" data-qr-box<?= $qrPayload === '' ? ' hidden' : '' ?>></div>
            <p class="qr-status<?= $autoConfirmConfigured ? '' : ' is-error' ?>" data-qr-status>
              <?= $autoConfirmConfigured
                ? '🔄 Đang chờ tiền về tài khoản — tự động hoàn tất ngay khi Webhook xác nhận.'
                : '⚠️ Chưa cấu hình Webhook (config/payment.local.php). Thanh toán QR đang khóa đóng bàn bằng tay; vui lòng thu Tiền mặt.' ?>
            </p>
            <dl class="qr-info">
              <div><dt>Ngân hàng</dt><dd><?= escapeHtml($bank['name']) ?></dd></div>
              <div><dt>Số tài khoản</dt><dd><?= escapeHtml($bank['account_no']) ?></dd></div>
              <div><dt>Chủ tài khoản</dt><dd><?= escapeHtml($bank['account_name']) ?></dd></div>
              <div><dt>Số tiền</dt><dd data-payable-total><?= formatMoney($payableTotal) ?></dd></div>
              <div><dt>Nội dung</dt><dd data-qr-content><?= $orderId !== null ? escapeHtml(formatTransferContent($orderId, $tableCode)) : '—' ?></dd></div>
            </dl>
          </div>
        </div>
      </div>
    </form>
  <?php endif; ?>
</div>

<?php if ($isPaid): ?>
  <div class="invoice-receipt"><?= renderReceipt(buildInvoiceReceipt($invoice)) ?></div>
<?php endif; ?>
