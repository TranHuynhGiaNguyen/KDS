<?php

/**
 * SmartDine - Hoàn tất thanh toán một bàn.
 *
 * checkoutTable() chạy trong một transaction: đóng đơn (open -> paid), lưu hóa đơn,
 * các dòng món và giao dịch. Số tiền được tính lại ở server, không tin dữ liệu từ trình duyệt.
 */

require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/ratings.php';
require_once __DIR__ . '/tables.php';
require_once __DIR__ . '/vat-invoice.php';
require_once __DIR__ . '/tips.php';

class CheckoutException extends DomainException {}

const PAYMENT_METHODS = [
    'cash' => 'Tiền mặt',
    'qr'   => 'Chuyển khoản QR',
];

const CHECKOUT_BLOCKING_STATUSES = [
    'unsent'  => 'chờ tiếp nhận',
    'pending' => 'chờ tiếp nhận',
    'cooking' => 'đang nấu',
];

function findCheckoutBlockers(array $items): array
{
    $blockers = [];

    foreach ($items as $item) {
        if (isset(CHECKOUT_BLOCKING_STATUSES[$item['status']])) {
            $blockers[] = $item['name'] . ' (' . CHECKOUT_BLOCKING_STATUSES[$item['status']] . ')';
        }
    }

    return $blockers;
}

function checkoutBlockersMessage(array $blockers): string
{
    return 'Lưu ý: Bàn này vẫn còn món đang chờ bếp nấu (' . implode(', ', $blockers) . '). Thu ngân vẫn có thể xác nhận thanh toán nếu cần.';
}

function fetchOpenOrderId(PDO $pdo, string $tableCode): ?int
{
    $stmt = $pdo->prepare("SELECT `id` FROM `orders` WHERE `table_code` = ? AND `status` = 'open' ORDER BY `id` DESC LIMIT 1");
    $stmt->execute([$tableCode]);
    $orderId = $stmt->fetchColumn();

    return $orderId === false ? null : (int) $orderId;
}

function checkoutTable(
    PDO $pdo,
    string $tableCode,
    array $discount,
    string $method,
    int $cashReceived,
    ?int $cashierId,
    ?int $waiterId = null,
    ?int $rating = null,
    string $ratingComment = '',
    array $gatewayMeta = [],
    int $tipAmount = 0,
    bool $vatRequested = false
): int {
    if (!isset(PAYMENT_METHODS[$method])) {
        throw new CheckoutException('Phương thức thanh toán không hợp lệ.');
    }

    if ($method === 'qr' && empty($gatewayMeta['webhook_verified'])) {
        throw new CheckoutException('Thanh toán Chuyển khoản QR chỉ được đóng bàn tự động khi Webhook xác nhận tiền đã về tài khoản.');
    }

    $orderId = fetchOpenOrderId($pdo, $tableCode);
    if ($orderId === null) {
        throw new CheckoutException('Bàn ' . $tableCode . ' không có đơn đang mở, có thể đã được thanh toán.');
    }

    require_once __DIR__ . '/payment-gateway.php';
    require_once __DIR__ . '/table-menu.php';
    require_once __DIR__ . '/qr-tables.php';
    ensureTableAssignmentsSchema($pdo);
    ensurePaymentIntentsSchema($pdo);
    ensureTableMenuLocksSchema($pdo);
    ensureQrTableSessionsSchema($pdo);
    ensureTipsSchema($pdo);
    $tipAmount = max(0, $tipAmount);
    $pdo->beginTransaction();

    try {
        $claim = $pdo->prepare("UPDATE `orders` SET `status` = 'paid' WHERE `id` = ? AND `status` = 'open'");
        $claim->execute([$orderId]);
        if ($claim->rowCount() !== 1) {
            throw new CheckoutException('Bàn này vừa được thanh toán ở thao tác khác.');
        }

        $items = fetchOrderItemsById($pdo, $orderId);

        $rawVoucherCode = !empty($discount['voucher_code']) ? strtoupper(trim((string) $discount['voucher_code'])) : '';
        if ($rawVoucherCode !== '') {
            require_once __DIR__ . '/vouchers.php';
            $preLines    = buildBillLines($items, getBillingConfig()['excluded_statuses'] ?? ['cancelled']);
            $preSubtotal = array_sum(array_column($preLines, 'amount'));
            $vCheck      = validateVoucher($rawVoucherCode, $preSubtotal, $pdo, true);
            if (empty($vCheck['valid'])) {
                throw new CheckoutException($vCheck['message'] ?? 'Mã voucher không hợp lệ.');
            }
            $discount = [
                'type'                => $vCheck['discount_type'],
                'value'               => (int) $vCheck['discount_value'],
                'max_discount_amount' => (int) ($vCheck['max_discount_amount'] ?? 0),
                'voucher_code'        => $vCheck['code'],
            ];
        }

        try {
            $bill = calculateBill($items, $discount);
        } catch (InvalidArgumentException $e) {
            throw new CheckoutException($e->getMessage(), 0, $e);
        }

        if ($bill['total'] <= 0) {
            throw new CheckoutException('Hóa đơn không có món nào để thanh toán.');
        }

        $payableTotal = (int) $bill['total'] + $tipAmount;

        if ($method === 'cash' && $cashReceived < $payableTotal) {
            throw new CheckoutException('Tiền khách đưa chưa đủ. Cần tối thiểu ' . formatMoney($payableTotal) . '.');
        }

        $invoiceId = insertInvoice($pdo, $orderId, $tableCode, $bill, $tipAmount, $waiterId);
        if ($vatRequested) {
            createVatInvoiceRequestInTx($pdo, $invoiceId);
        }
        insertPayment($pdo, $invoiceId, $payableTotal, $method, $cashReceived, $cashierId);
        syncPaymentIntentPaidInTx($pdo, $orderId, $tableCode, $payableTotal, $invoiceId, $gatewayMeta);

        try {
            createRatingLink($pdo, $invoiceId, $waiterId, $rating, $ratingComment);
        } catch (InvalidArgumentException $e) {
            throw new CheckoutException($e->getMessage(), 0, $e);
        }

        if (!empty($bill['voucher_code'])) {
            require_once __DIR__ . '/vouchers.php';
            if (!recordVoucherUsage($pdo, $bill['voucher_code'])) {
                throw new CheckoutException('Mã voucher "' . $bill['voucher_code'] . '" đã hết lượt sử dụng hoặc không còn hiệu lực.');
            }
        }

        closeTableAssignmentInTx($pdo, $tableCode);
        closeTableMenuLockInTx($pdo, $tableCode);
        closeQrTableSessionInTx($pdo, $tableCode, 'paid');

        $pdo->commit();

        return $invoiceId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function fetchOrderItemsById(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare("
        SELECT `id`, `item_name` AS `name`, `unit_price` AS `price`, `qty`, `note`, `status`
        FROM `order_items` WHERE `order_id` = ? ORDER BY `id`
    ");
    $stmt->execute([$orderId]);

    return $stmt->fetchAll();
}

function insertInvoice(PDO $pdo, int $orderId, string $tableCode, array $bill, int $tipAmount = 0, ?int $waiterId = null): int
{
    $voucherCode = !empty($bill['voucher_code']) ? strtoupper(trim($bill['voucher_code'])) : null;
    $waiterVal   = ($waiterId !== null && $waiterId > 0) ? $waiterId : null;
    $tipVal      = max(0, $tipAmount);
    $tipStatus   = $tipVal > 0 ? 'pending' : 'none';
    $stmt = $pdo->prepare("
        INSERT INTO `invoices`
            (`order_id`, `table_code`, `subtotal`, `discount_type`, `discount_value`, `discount_amount`, `voucher_code`,
             `service_fee`, `vat`, `total`, `service_rate`, `vat_rate`, `tip_amount`, `tip_payout_status`, `waiter_id`, `created_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $orderId,
        $tableCode,
        $bill['subtotal'],
        $bill['discount_type'],
        $bill['discount_value'],
        $bill['discount_amount'],
        $voucherCode,
        $bill['service_fee'],
        $bill['vat'],
        $bill['total'],
        $bill['service_rate'],
        $bill['vat_rate'],
        $tipVal,
        $tipStatus,
        $waiterVal,
        currentTimeForDb(),
    ]);
    $invoiceId = (int) $pdo->lastInsertId();

    $lineStmt = $pdo->prepare('INSERT INTO `invoice_items` (`invoice_id`, `item_name`, `unit_price`, `qty`, `amount`) VALUES (?, ?, ?, ?, ?)');
    foreach ($bill['lines'] as $line) {
        $lineStmt->execute([$invoiceId, $line['name'], $line['price'], $line['qty'], $line['amount']]);
    }

    return $invoiceId;
}

function insertPayment(PDO $pdo, int $invoiceId, int $total, string $method, int $cashReceived, ?int $cashierId): void
{
    $isCash     = $method === 'cash';
    $received   = $isCash ? $cashReceived : 0;
    $cashierVal = ($cashierId !== null && $cashierId > 0) ? $cashierId : null;

    $stmt = $pdo->prepare("
        INSERT INTO `payments` (`invoice_id`, `method`, `amount`, `cash_received`, `change_amount`, `cashier_id`, `paid_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$invoiceId, $method, $total, $received, $isCash ? $received - $total : 0, $cashierVal, currentTimeForDb()]);
}

function fetchInvoice(PDO $pdo, int $invoiceId): ?array
{
    ensureInvoiceExtrasSchema($pdo);
    $stmt = $pdo->prepare("
        SELECT v.*, p.`method`, p.`cash_received`, p.`change_amount`, p.`paid_at`, u.`fullname` AS `cashier`,
               COALESCE(w.`fullname`, sw.`fullname`) AS `waiter_name`,
               o.`created_at` AS `time_in`
        FROM `invoices` v
        JOIN `orders` o ON o.`id` = v.`order_id`
        JOIN `payments` p ON p.`invoice_id` = v.`id`
        LEFT JOIN `users` u ON u.`id` = p.`cashier_id`
        LEFT JOIN `users` w ON w.`id` = v.`waiter_id`
        LEFT JOIN `service_ratings` sr ON sr.`invoice_id` = v.`id`
        LEFT JOIN `users` sw ON sw.`id` = sr.`staff_id`
        WHERE v.`id` = ?
    ");
    $stmt->execute([$invoiceId]);
    $row = $stmt->fetch();

    if (!$row) {
        return null;
    }

    $lineStmt = $pdo->prepare('SELECT `item_name` AS `name`, `unit_price` AS `price`, `qty`, `amount` FROM `invoice_items` WHERE `invoice_id` = ? ORDER BY `id`');
    $lineStmt->execute([$invoiceId]);

    $tipAmount    = max(0, (int) ($row['tip_amount'] ?? 0));
    $vatRequested = !empty($row['vat_requested']);
    $vatRequest   = $vatRequested ? fetchVatInvoiceRequestByInvoice($pdo, $invoiceId) : null;
    $waiterName   = !empty($row['waiter_name']) ? (string) $row['waiter_name'] : null;
    $cashierName  = !empty($row['cashier'])
        ? (string) $row['cashier']
        : ($row['method'] === 'qr' ? ($waiterName ?? 'Thanh toán QR tự động') : 'Không rõ');

    return [
        'id'            => (int) $row['id'],
        'code'          => formatInvoiceCode((int) $row['order_id']),
        'table'         => $row['table_code'],
        'paid_at'       => date('d/m/Y H:i', strtotime($row['paid_at'])),
        'paid_at_raw'   => $row['paid_at'],
        'time_in_raw'   => $row['time_in'],
        'cashier'       => $cashierName,
        'waiter_id'     => !empty($row['waiter_id']) ? (int) $row['waiter_id'] : null,
        'waiter_name'   => $waiterName,
        'method'        => $row['method'],
        'cash_received' => (int) $row['cash_received'],
        'change'        => (int) $row['change_amount'],
        'tip_amount'    => $tipAmount,
        'payable_total' => (int) $row['total'] + $tipAmount,
        'vat_requested' => $vatRequested,
        'vat_token'     => !empty($row['vat_token']) ? (string) $row['vat_token'] : null,
        'vat_url'       => $vatRequest['url'] ?? null,
        'vat_request'   => $vatRequest,
        'bill'          => [
            'lines'           => array_map(static fn(array $line): array => [
                'name'   => $line['name'],
                'price'  => (int) $line['price'],
                'qty'    => (int) $line['qty'],
                'amount' => (int) $line['amount'],
            ], $lineStmt->fetchAll()),
            'subtotal'        => (int) $row['subtotal'],
            'discount_type'   => $row['discount_type'],
            'discount_value'  => (int) $row['discount_value'],
            'discount_amount' => (int) $row['discount_amount'],
            'voucher_code'    => !empty($row['voucher_code']) ? (string) $row['voucher_code'] : null,
            'service_fee'     => (int) $row['service_fee'],
            'vat'             => (int) $row['vat'],
            'total'           => (int) $row['total'],
            'vat_rate'        => (float) $row['vat_rate'],
            'service_rate'    => (float) $row['service_rate'],
            'tip_amount'      => $tipAmount,
        ],
    ];
}
