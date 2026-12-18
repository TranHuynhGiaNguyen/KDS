<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/bill-summary.php';
require_once __DIR__ . '/../includes/checkout.php';
require_once __DIR__ . '/../includes/vietqr.php';
require_once __DIR__ . '/../includes/vouchers.php';
require_once __DIR__ . '/../includes/payment-gateway.php';

if (!isLoggedIn() || !canRoleAccessPage(currentRole(), 'payment')) {
    respondJson(403, ['error' => 'Bạn không có quyền truy cập chức năng thanh toán.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondJson(405, ['error' => 'Phương thức không hợp lệ.']);
}

$tableCode = normalizeTableCode($_POST['table'] ?? null);

try {
    $pdo     = getOrdersDb();
    $items   = fetchTableItems($pdo, $tableCode);
    $orderId = fetchOpenOrderId($pdo, $tableCode);
} catch (RuntimeException | PDOException $e) {
    error_log('payment-calculate API: ' . $e->getMessage());
    respondJson(500, ['error' => 'Không tải được hóa đơn, vui lòng thử lại.']);
}

$voucherCode = strtoupper(trim((string) ($_POST['voucher_code'] ?? '')));
$vRes = null;
if ($voucherCode !== '') {
    // Tính tạm tính sơ bộ để kiểm tra voucher và khóa trần tối đa 50% hóa đơn
    $lines    = buildBillLines($items, getBillingConfig()['excluded_statuses']);
    $subtotal = array_sum(array_column($lines, 'amount'));
    $vRes     = validateVoucher($voucherCode, $subtotal, $pdo);
    if (empty($vRes['valid'])) {
        respondJson(422, ['error' => $vRes['message']]);
    }

    $discount = [
        'type'                => $vRes['discount_type'],
        'value'               => (int) $vRes['discount_value'],
        'max_discount_amount' => (int) ($vRes['max_discount_amount'] ?? 0),
        'voucher_code'        => $vRes['code'],
    ];
} else {
    $rawType = (string) ($_POST['discount_type'] ?? DISCOUNT_NONE);
    $discount = [
        'type'         => in_array($rawType, [DISCOUNT_NONE, DISCOUNT_PERCENT, DISCOUNT_AMOUNT], true) ? $rawType : DISCOUNT_NONE,
        'value'        => max(0, (int) ($_POST['discount_value'] ?? 0)),
        'voucher_code' => null,
    ];
}

try {
    $bill = calculateBill($items, $discount);
} catch (InvalidArgumentException $e) {
    respondJson(422, ['error' => $e->getMessage()]);
}

$tipAmount     = max(0, (int) ($_POST['tip_amount'] ?? 0));
$vatRequested  = !empty($_POST['vat_requested']) && $_POST['vat_requested'] !== '0';
$waiterId      = max(0, (int) ($_POST['waiter_id'] ?? 0));
$ratingRaw     = currentRole() === 'staff' ? (int) ($_POST['rating'] ?? 0) : 0;
$ratingVal     = ($ratingRaw >= RATING_MIN && $ratingRaw <= RATING_MAX) ? $ratingRaw : null;
$ratingComment = (currentRole() === 'staff' && $ratingVal !== null) ? trim((string) ($_POST['rating_comment'] ?? '')) : '';
$payableTotal  = (int) $bill['total'] + $tipAmount;

if ($orderId !== null && $payableTotal > 0) {
    upsertPaymentIntent(
        $pdo,
        (int) $orderId,
        $tableCode,
        $payableTotal,
        $discount,
        $tipAmount,
        $vatRequested,
        $waiterId > 0 ? $waiterId : null,
        $ratingVal,
        $ratingComment
    );
}

respondJson(200, [
    'summary'             => renderBillSummary($bill),
    'subtotal'            => formatMoney($bill['subtotal']),
    'subtotal_raw'        => (int) $bill['subtotal'],
    'discount_amount'     => formatMoney($bill['discount_amount']),
    'discount_amount_raw' => (int) $bill['discount_amount'],
    'discount_type'       => $bill['discount_type'],
    'discount_value'      => (int) $bill['discount_value'],
    'voucher_code'        => $bill['voucher_code'],
    'voucher_name'        => $vRes['name'] ?? null,
    'voucher_message'     => $vRes['message'] ?? null,
    'capped_by_50'        => !empty($bill['voucher_capped_by_50']) || !empty($vRes['capped_by_50']),
    'voucher_cap_amount'  => (int) ($bill['voucher_cap_amount'] ?? calculateVoucherBillCap((int) $bill['subtotal'])),
    'vat'                 => formatMoney($bill['vat']),
    'vat_raw'             => (int) $bill['vat'],
    'vat_rate'            => (float) $bill['vat_rate'],
    'tip_amount'          => formatMoney($tipAmount),
    'tip_amount_raw'      => $tipAmount,
    'vat_requested'       => $vatRequested,
    'total'               => formatMoney($bill['total']),
    'total_raw'           => (int) $bill['total'],
    'payable_total'       => formatMoney($payableTotal),
    'payable_total_raw'   => $payableTotal,
    'order_id'            => (int) ($orderId ?? 0),
    'transfer_content'    => $orderId !== null ? formatTransferContent((int) $orderId, $tableCode) : '—',
    'qr_payload'          => buildInvoiceQrPayload($orderId, $tableCode, $payableTotal),
]);