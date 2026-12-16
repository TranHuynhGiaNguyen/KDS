<?php

/**
 * SmartDine - Tiện ích Tiền Tip nhân viên & Khai báo xuất hóa đơn VAT.
 *
 * Luồng xuất hóa đơn VAT:
 *   1. Khi thanh toán ở POS, thu ngân tích chọn "Xuất hóa đơn VAT".
 *   2. Hệ thống cấp một token riêng cho hóa đơn và in 1 mã QR duy nhất lên hóa đơn giấy.
 *   3. Khách quét QR mở trang vat-invoice.php?t=<token> để khai báo Tên đơn vị, MST, Địa chỉ, Email.
 *   4. Thông tin được lưu vào bảng `vat_invoice_requests` và xem lại được trong Lịch sử bill.
 */

require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/ratings.php';

function ensureInvoiceExtrasSchema(PDO $pdo): void
{
    static $readyKeys = [];
    $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: '');
    $key    = spl_object_id($pdo) . ':' . $dbName;
    if (!empty($readyKeys[$key])) {
        return;
    }

    $addColumnIfMissing = static function (PDO $pdo, string $table, string $column, string $definition): void {
        $tableCheck = $pdo->query("SHOW TABLES LIKE '" . str_replace("'", "''", $table) . "'");
        if (!$tableCheck || !$tableCheck->fetchColumn()) {
            return;
        }
        $colCheck = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '" . str_replace("'", "''", $column) . "'");
        if (!$colCheck || !$colCheck->fetchColumn()) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    };

    $addColumnIfMissing($pdo, 'invoices', 'tip_amount', 'INT NOT NULL DEFAULT 0');
    $addColumnIfMissing($pdo, 'invoices', 'vat_requested', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addColumnIfMissing($pdo, 'invoices', 'vat_token', 'CHAR(32) DEFAULT NULL');
    $addColumnIfMissing($pdo, 'invoices', 'waiter_id', 'INT DEFAULT NULL');

    $addColumnIfMissing($pdo, 'payment_intents', 'tip_amount', 'INT NOT NULL DEFAULT 0');
    $addColumnIfMissing($pdo, 'payment_intents', 'vat_requested', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addColumnIfMissing($pdo, 'payment_intents', 'waiter_id', 'INT DEFAULT NULL');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `vat_invoice_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `invoice_id` INT NOT NULL,
            `token` CHAR(32) NOT NULL,
            `company_name` VARCHAR(255) DEFAULT NULL,
            `tax_code` VARCHAR(40) DEFAULT NULL,
            `address` VARCHAR(500) DEFAULT NULL,
            `email` VARCHAR(255) DEFAULT NULL,
            `submitted_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_vat_invoice_id` (`invoice_id`),
            UNIQUE KEY `uniq_vat_token` (`token`),
            CONSTRAINT `fk_vat_req_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $readyKeys[$key] = true;
}

function isValidVatToken(string $token): bool
{
    return preg_match('/^[a-f0-9]{32}$/', $token) === 1;
}

function buildVatInvoiceUrl(string $token): string
{
    return appBaseUrl() . '/vat-invoice.php?t=' . $token;
}

function createVatInvoiceRequestInTx(PDO $pdo, int $invoiceId): string
{
    $token = bin2hex(random_bytes(16));
    $now   = currentTimeForDb();

    $upd = $pdo->prepare('UPDATE `invoices` SET `vat_requested` = 1, `vat_token` = ? WHERE `id` = ?');
    $upd->execute([$token, $invoiceId]);

    $ins = $pdo->prepare('
        INSERT INTO `vat_invoice_requests` (`invoice_id`, `token`, `created_at`)
        VALUES (?, ?, ?)
    ');
    $ins->execute([$invoiceId, $token, $now]);

    return $token;
}

function fetchVatInvoiceRequestByInvoice(PDO $pdo, int $invoiceId): ?array
{
    ensureInvoiceExtrasSchema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM `vat_invoice_requests` WHERE `invoice_id` = ? LIMIT 1');
    $stmt->execute([$invoiceId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    return [
        'invoice_id'   => (int) $row['invoice_id'],
        'token'        => (string) $row['token'],
        'url'          => buildVatInvoiceUrl((string) $row['token']),
        'company_name' => (string) ($row['company_name'] ?? ''),
        'tax_code'     => (string) ($row['tax_code'] ?? ''),
        'address'      => (string) ($row['address'] ?? ''),
        'email'        => (string) ($row['email'] ?? ''),
        'submitted_at' => $row['submitted_at'] ?: null,
    ];
}

function findVatInvoiceRequestByToken(PDO $pdo, string $token): ?array
{
    if (!isValidVatToken($token)) {
        return null;
    }

    ensureInvoiceExtrasSchema($pdo);
    $stmt = $pdo->prepare('
        SELECT r.*, v.`order_id`, v.`table_code`, v.`subtotal`, v.`discount_amount`, v.`vat`, v.`vat_rate`, v.`total`, v.`tip_amount`, v.`created_at` AS `invoice_time`
        FROM `vat_invoice_requests` r
        JOIN `invoices` v ON v.`id` = r.`invoice_id`
        WHERE r.`token` = ?
        LIMIT 1
    ');
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    return [
        'id'              => (int) $row['id'],
        'invoice_id'      => (int) $row['invoice_id'],
        'token'           => (string) $row['token'],
        'invoice_code'    => formatInvoiceCode((int) $row['order_id']),
        'table_code'      => (string) $row['table_code'],
        'invoice_time'    => (string) $row['invoice_time'],
        'subtotal'        => (int) $row['subtotal'],
        'discount_amount' => (int) $row['discount_amount'],
        'vat'             => (int) $row['vat'],
        'vat_rate'        => (float) $row['vat_rate'],
        'total'           => (int) $row['total'],
        'tip_amount'      => (int) ($row['tip_amount'] ?? 0),
        'company_name'    => (string) ($row['company_name'] ?? ''),
        'tax_code'        => (string) ($row['tax_code'] ?? ''),
        'address'         => (string) ($row['address'] ?? ''),
        'email'           => (string) ($row['email'] ?? ''),
        'submitted_at'    => $row['submitted_at'] ?: null,
    ];
}

function parseVatInvoiceSubmission(array $input): array
{
    $companyName = trim((string) ($input['company_name'] ?? ''));
    $taxCode     = preg_replace('/\s+/', '', trim((string) ($input['tax_code'] ?? '')));
    $address     = trim((string) ($input['address'] ?? ''));
    $email       = trim((string) ($input['email'] ?? ''));

    if ($companyName === '') {
        throw new InvalidArgumentException('Vui lòng nhập Tên công ty / Đơn vị mua hàng.');
    }
    if (mb_strlen($companyName) > 255) {
        throw new InvalidArgumentException('Tên công ty / Đơn vị tối đa 255 ký tự.');
    }
    if ($taxCode === '' || !preg_match('/^[0-9]{10}(?:-[0-9]{3})?$/', $taxCode)) {
        throw new InvalidArgumentException('Mã số thuế không hợp lệ (gồm 10 chữ số, hoặc 10 số kèm -xxx chi nhánh).');
    }
    if ($address === '') {
        throw new InvalidArgumentException('Vui lòng nhập Địa chỉ xuất hóa đơn.');
    }
    if (mb_strlen($address) > 500) {
        throw new InvalidArgumentException('Địa chỉ tối đa 500 ký tự.');
    }
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
        throw new InvalidArgumentException('Vui lòng nhập địa chỉ Email hợp lệ để nhận hóa đơn điện tử.');
    }

    return [
        'company_name' => $companyName,
        'tax_code'     => $taxCode,
        'address'      => $address,
        'email'        => $email,
    ];
}

function submitVatInvoiceRequest(PDO $pdo, string $token, array $input): array
{
    $record = findVatInvoiceRequestByToken($pdo, $token);
    if ($record === null) {
        throw new InvalidArgumentException('Liên kết khai báo hóa đơn VAT không hợp lệ hoặc không tồn tại.');
    }

    $data = parseVatInvoiceSubmission($input);
    $now  = currentTimeForDb();

    $stmt = $pdo->prepare('
        UPDATE `vat_invoice_requests`
        SET `company_name` = ?, `tax_code` = ?, `address` = ?, `email` = ?, `submitted_at` = ?
        WHERE `token` = ?
    ');
    $stmt->execute([
        $data['company_name'],
        $data['tax_code'],
        $data['address'],
        $data['email'],
        $now,
        $token,
    ]);

    return findVatInvoiceRequestByToken($pdo, $token) ?? $record;
}

/**
 * Lấy điểm đánh giá trung bình thực tế theo từng nhân viên từ bảng service_ratings.
 * Trả về map: [staff_id => ['avg' => float, 'count' => int]]
 */
function fetchWaiterAverageRatingsMap(PDO $pdo): array
{
    try {
        $rows = $pdo->query('
            SELECT `staff_id`, ROUND(AVG(`rating`), 1) AS `avg_rating`, COUNT(*) AS `rating_count`
            FROM `service_ratings`
            WHERE `staff_id` IS NOT NULL AND `rating` IS NOT NULL
            GROUP BY `staff_id`
        ')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $map = [];
    foreach ($rows as $r) {
        $map[(int) $r['staff_id']] = [
            'avg'   => (float) $r['avg_rating'],
            'count' => (int) $r['rating_count'],
        ];
    }

    return $map;
}
