<?php

/**
 * SmartDine - Quản lý quỹ Tiền Tip thu hộ / chi hộ & Phát tip cuối ngày.
 *
 * Nguyên tắc kế toán:
 *   - Tiền tip KHÔNG tính vào doanh thu bán hàng (invoices.total).
 *   - Mỗi hóa đơn có tip > 0 mặc định ở trạng thái chờ phát ('pending').
 *   - Quản lý ca / Admin xác nhận phát tip cho từng nhân viên theo ngày (chi từ két hoặc chuyển khoản).
 *   - Công thức chốt két cuối ngày:
 *       Tiền mặt dự kiến trong két = Doanh thu tiền mặt + Tip tiền mặt − Tip đã phát ra từ két tiền mặt
 */

require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/vat-invoice.php';

const TIP_PAYOUT_METHODS = [
    'cash_drawer'   => 'Tiền mặt (từ két)',
    'bank_transfer' => 'Chuyển khoản riêng',
];

function ensureTipsSchema(PDO $pdo): void
{
    static $readyKeys = [];
    ensureInvoiceExtrasSchema($pdo);

    $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: '');
    $key    = spl_object_id($pdo) . ':' . $dbName;
    if (!empty($readyKeys[$key])) {
        return;
    }

    $addColumnIfMissing = static function (PDO $pdo, string $table, string $column, string $definition): void {
        $colCheck = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '" . str_replace("'", "''", $column) . "'");
        if (!$colCheck || !$colCheck->fetchColumn()) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    };

    $addColumnIfMissing($pdo, 'invoices', 'tip_payout_status', "ENUM('none', 'pending', 'paid_out') NOT NULL DEFAULT 'none'");
    $addColumnIfMissing($pdo, 'invoices', 'tip_payout_id', 'INT DEFAULT NULL');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `tip_payouts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `staff_id` INT DEFAULT NULL,
            `payout_date` DATE NOT NULL,
            `invoice_count` INT NOT NULL DEFAULT 0,
            `cash_tip_total` INT NOT NULL DEFAULT 0,
            `qr_tip_total` INT NOT NULL DEFAULT 0,
            `total_amount` INT NOT NULL DEFAULT 0,
            `payout_method` ENUM('cash_drawer', 'bank_transfer') NOT NULL DEFAULT 'cash_drawer',
            `paid_by` INT DEFAULT NULL,
            `note` VARCHAR(255) DEFAULT NULL,
            `paid_at` DATETIME NOT NULL,
            INDEX `idx_tip_payout_date` (`payout_date`),
            INDEX `idx_tip_payout_staff` (`staff_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $readyKeys[$key] = true;
}

function normalizeTipDate(?string $date): string
{
    if ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return $date;
    }
    return (new DateTimeImmutable('now', new DateTimeZone(VN_BILLING_TIMEZONE)))->format('Y-m-d');
}

function tipDayBounds(string $date): array
{
    $start = $date . ' 00:00:00';
    $end   = (new DateTimeImmutable($date, new DateTimeZone(VN_BILLING_TIMEZONE)))
        ->modify('+1 day')
        ->format('Y-m-d 00:00:00');
    return [$start, $end];
}

/**
 * Tổng hợp tiền tip và đối soát két tiền mặt trong một ngày.
 */
function fetchDailyTipsSummary(PDO $pdo, string $date): array
{
    ensureTipsSchema($pdo);
    $date = normalizeTipDate($date);
    [$start, $end] = tipDayBounds($date);

    // 1. Doanh thu thuần theo phương thức (KHÔNG gồm tip)
    $revStmt = $pdo->prepare('
        SELECT
            COALESCE(SUM(CASE WHEN p.`method` = "cash" THEN v.`total` ELSE 0 END), 0) AS `cash_revenue`,
            COALESCE(SUM(CASE WHEN p.`method` = "qr" THEN v.`total` ELSE 0 END), 0) AS `qr_revenue`
        FROM `invoices` v
        JOIN `payments` p ON p.`invoice_id` = v.`id`
        WHERE p.`paid_at` >= ? AND p.`paid_at` < ?
    ');
    $revStmt->execute([$start, $end]);
    $revRow      = $revStmt->fetch(PDO::FETCH_ASSOC) ?: ['cash_revenue' => 0, 'qr_revenue' => 0];
    $cashRevenue = (int) $revRow['cash_revenue'];
    $qrRevenue   = (int) $revRow['qr_revenue'];

    // 2. Các hóa đơn có tiền tip trong ngày
    $tipStmt = $pdo->prepare('
        SELECT
            v.`id` AS `invoice_id`,
            v.`order_id`,
            v.`table_code`,
            v.`tip_amount`,
            v.`tip_payout_status`,
            v.`tip_payout_id`,
            p.`method`,
            p.`paid_at`,
            COALESCE(v.`waiter_id`, sr.`staff_id`, 0) AS `resolved_staff_id`,
            COALESCE(w.`fullname`, sw.`fullname`, "Chưa gán nhân viên") AS `staff_name`
        FROM `invoices` v
        JOIN `payments` p ON p.`invoice_id` = v.`id`
        LEFT JOIN `users` w ON w.`id` = v.`waiter_id`
        LEFT JOIN `service_ratings` sr ON sr.`invoice_id` = v.`id`
        LEFT JOIN `users` sw ON sw.`id` = sr.`staff_id`
        WHERE p.`paid_at` >= ? AND p.`paid_at` < ?
          AND v.`tip_amount` > 0
        ORDER BY `staff_name` ASC, p.`paid_at` ASC
    ');
    $tipStmt->execute([$start, $end]);
    $tipRows = $tipStmt->fetchAll(PDO::FETCH_ASSOC);

    $staffMap        = [];
    $totalTip        = 0;
    $cashTipTotal    = 0;
    $qrTipTotal      = 0;
    $totalPending    = 0;
    $totalPaidOut    = 0;
    $pendingInvoices = 0;

    foreach ($tipRows as $r) {
        $sid    = (int) $r['resolved_staff_id'];
        $name   = (string) $r['staff_name'];
        $tip    = (int) $r['tip_amount'];
        $isCash = ($r['method'] === 'cash');
        $isPaid = ($r['tip_payout_id'] !== null && (int) $r['tip_payout_id'] > 0)
            || $r['tip_payout_status'] === 'paid_out';

        if (!isset($staffMap[$sid])) {
            $staffMap[$sid] = [
                'staff_id'         => $sid,
                'staff_name'       => $name,
                'invoice_count'    => 0,
                'pending_count'    => 0,
                'cash_tip_total'   => 0,
                'qr_tip_total'     => 0,
                'cash_tip_pending' => 0,
                'qr_tip_pending'   => 0,
                'pending_total'    => 0,
                'paid_out_total'   => 0,
                'total_tip'        => 0,
            ];
        }

        $staffMap[$sid]['invoice_count']++;
        $staffMap[$sid]['total_tip'] += $tip;
        if ($isCash) {
            $staffMap[$sid]['cash_tip_total'] += $tip;
            $cashTipTotal += $tip;
        } else {
            $staffMap[$sid]['qr_tip_total'] += $tip;
            $qrTipTotal += $tip;
        }

        if ($isPaid) {
            $staffMap[$sid]['paid_out_total'] += $tip;
            $totalPaidOut += $tip;
        } else {
            $staffMap[$sid]['pending_count']++;
            $staffMap[$sid]['pending_total'] += $tip;
            if ($isCash) {
                $staffMap[$sid]['cash_tip_pending'] += $tip;
            } else {
                $staffMap[$sid]['qr_tip_pending'] += $tip;
            }
            $totalPending += $tip;
            $pendingInvoices++;
        }
        $totalTip += $tip;
    }

    // 3. Lịch sử chi trả tip trong ngày (để tính tiền rút từ két)
    $payoutStmt = $pdo->prepare('
        SELECT tp.*,
               COALESCE(u.`fullname`, "Chưa gán nhân viên") AS `staff_name`,
               COALESCE(pb.`fullname`, "Không rõ") AS `paid_by_name`
        FROM `tip_payouts` tp
        LEFT JOIN `users` u ON u.`id` = tp.`staff_id`
        LEFT JOIN `users` pb ON pb.`id` = tp.`paid_by`
        WHERE tp.`payout_date` = ?
        ORDER BY tp.`paid_at` DESC, tp.`id` DESC
    ');
    $payoutStmt->execute([$date]);
    $payouts = $payoutStmt->fetchAll(PDO::FETCH_ASSOC);

    $cashDrawerTipPayout = 0;
    $bankTipPayout       = 0;
    foreach ($payouts as $po) {
        $amt = (int) $po['total_amount'];
        if ($po['payout_method'] === 'cash_drawer') {
            $cashDrawerTipPayout += $amt;
        } else {
            $bankTipPayout += $amt;
        }
    }

    // Tiền mặt dự kiến trong két = Doanh thu tiền mặt + Tip tiền mặt đã thu vào két − Tip đã phát ra từ két (gồm cả tip QR nếu bù từ két)
    $expectedDrawerCash = $cashRevenue + $cashTipTotal - $cashDrawerTipPayout;

    return [
        'date'                    => $date,
        'cash_revenue'            => $cashRevenue,
        'qr_revenue'              => $qrRevenue,
        'total_tip'               => $totalTip,
        'cash_tip_total'          => $cashTipTotal,
        'qr_tip_total'            => $qrTipTotal,
        'total_pending_tip'       => $totalPending,
        'total_paid_out_tip'      => $totalPaidOut,
        'pending_invoice_count'   => $pendingInvoices,
        'cash_drawer_tip_payout'  => $cashDrawerTipPayout,
        'bank_tip_payout'         => $bankTipPayout,
        'expected_drawer_cash'    => $expectedDrawerCash,
        'staff_rows'              => array_values($staffMap),
        'payouts'                 => $payouts,
    ];
}

/**
 * Xác nhận phát toàn bộ tiền tip đang chờ của 1 nhân viên trong 1 ngày (chống phát trùng bằng transaction + FOR UPDATE).
 */
function payoutStaffTips(
    PDO $pdo,
    int $staffId,
    string $date,
    string $payoutMethod,
    int $paidByUserId,
    string $note = ''
): array {
    if (!isset(TIP_PAYOUT_METHODS[$payoutMethod])) {
        throw new InvalidArgumentException('Hình thức chi tip không hợp lệ.');
    }

    ensureTipsSchema($pdo);
    $date = normalizeTipDate($date);
    [$start, $end] = tipDayBounds($date);
    $cleanNote = mb_substr(trim($note), 0, 255);

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare('
            SELECT v.`id`, v.`tip_amount`, p.`method`
            FROM `invoices` v
            JOIN `payments` p ON p.`invoice_id` = v.`id`
            LEFT JOIN `service_ratings` sr ON sr.`invoice_id` = v.`id`
            WHERE p.`paid_at` >= ? AND p.`paid_at` < ?
              AND v.`tip_amount` > 0
              AND v.`tip_payout_id` IS NULL
              AND v.`tip_payout_status` <> "paid_out"
              AND COALESCE(v.`waiter_id`, sr.`staff_id`, 0) = ?
            FOR UPDATE
        ');
        $lockStmt->execute([$start, $end, $staffId]);
        $pendingRows = $lockStmt->fetchAll(PDO::FETCH_ASSOC);

        if ($pendingRows === []) {
            throw new InvalidArgumentException('Không còn khoản tip nào chờ phát cho nhân viên này trong ngày đã chọn.');
        }

        $cashTipTotal = 0;
        $qrTipTotal   = 0;
        $invoiceIds   = [];

        foreach ($pendingRows as $r) {
            $amt = (int) $r['tip_amount'];
            $invoiceIds[] = (int) $r['id'];
            if ($r['method'] === 'cash') {
                $cashTipTotal += $amt;
            } else {
                $qrTipTotal += $amt;
            }
        }
        $totalAmount = $cashTipTotal + $qrTipTotal;
        $now         = currentTimeForDb();

        $insStmt = $pdo->prepare('
            INSERT INTO `tip_payouts` (
                `staff_id`, `payout_date`, `invoice_count`,
                `cash_tip_total`, `qr_tip_total`, `total_amount`,
                `payout_method`, `paid_by`, `note`, `paid_at`
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $insStmt->execute([
            $staffId > 0 ? $staffId : null,
            $date,
            count($invoiceIds),
            $cashTipTotal,
            $qrTipTotal,
            $totalAmount,
            $payoutMethod,
            $paidByUserId > 0 ? $paidByUserId : null,
            $cleanNote !== '' ? $cleanNote : null,
            $now,
        ]);
        $payoutId = (int) $pdo->lastInsertId();

        $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
        $updParams    = array_merge([$payoutId], $invoiceIds);
        $updStmt      = $pdo->prepare("
            UPDATE `invoices`
            SET `tip_payout_status` = 'paid_out',
                `tip_payout_id` = ?
            WHERE `id` IN ({$placeholders})
              AND `tip_payout_id` IS NULL
        ");
        $updStmt->execute($updParams);

        if ($updStmt->rowCount() !== count($invoiceIds)) {
            throw new RuntimeException('Một số khoản tip vừa được phát ở thao tác khác. Vui lòng tải lại.');
        }

        $pdo->commit();

        return [
            'payout_id'      => $payoutId,
            'invoice_count'  => count($invoiceIds),
            'cash_tip_total' => $cashTipTotal,
            'qr_tip_total'   => $qrTipTotal,
            'total_amount'   => $totalAmount,
            'payout_method'  => $payoutMethod,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Thống kê tiền tip trong ngày của một nhân viên (hiển thị ở trang Chấm công cá nhân).
 */
function fetchMyDailyTips(PDO $pdo, int $userId, ?string $date = null): array
{
    if ($userId <= 0) {
        return ['invoice_count' => 0, 'cash_tip' => 0, 'qr_tip' => 0, 'pending_total' => 0, 'paid_out_total' => 0, 'total_tip' => 0];
    }

    ensureTipsSchema($pdo);
    $date = normalizeTipDate($date);
    [$start, $end] = tipDayBounds($date);

    $stmt = $pdo->prepare('
        SELECT
            v.`tip_amount`,
            v.`tip_payout_status`,
            v.`tip_payout_id`,
            p.`method`
        FROM `invoices` v
        JOIN `payments` p ON p.`invoice_id` = v.`id`
        LEFT JOIN `service_ratings` sr ON sr.`invoice_id` = v.`id`
        WHERE p.`paid_at` >= ? AND p.`paid_at` < ?
          AND v.`tip_amount` > 0
          AND COALESCE(v.`waiter_id`, sr.`staff_id`, 0) = ?
    ');
    $stmt->execute([$start, $end, $userId]);

    $result = [
        'date'           => $date,
        'invoice_count'  => 0,
        'cash_tip'       => 0,
        'qr_tip'         => 0,
        'pending_total'  => 0,
        'paid_out_total' => 0,
        'total_tip'      => 0,
    ];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $amt    = (int) $r['tip_amount'];
        $isPaid = ($r['tip_payout_id'] !== null && (int) $r['tip_payout_id'] > 0)
            || $r['tip_payout_status'] === 'paid_out';

        $result['invoice_count']++;
        $result['total_tip'] += $amt;
        if ($r['method'] === 'cash') {
            $result['cash_tip'] += $amt;
        } else {
            $result['qr_tip'] += $amt;
        }
        if ($isPaid) {
            $result['paid_out_total'] += $amt;
        } else {
            $result['pending_total'] += $amt;
        }
    }

    return $result;
}
