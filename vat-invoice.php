<?php

/**
 * SmartDine - Trang công khai để khách quét QR khai báo thông tin xuất hóa đơn VAT.
 * Đường dẫn: vat-invoice.php?t=<token> (không cần đăng nhập).
 */

require_once __DIR__ . '/includes/vat-invoice.php';

$token      = (string) ($_GET['t'] ?? '');
$restaurant = getRestaurantInfo();
$error      = '';
$record     = null;
$saved      = isset($_GET['done']) && $_GET['done'] === '1';
$isEditing  = isset($_GET['edit']) && $_GET['edit'] === '1';

$postedCompany = (string) ($_POST['company_name'] ?? '');
$postedTaxCode = (string) ($_POST['tax_code'] ?? '');
$postedAddress = (string) ($_POST['address'] ?? '');
$postedEmail   = (string) ($_POST['email'] ?? '');

try {
    $pdo    = getOrdersDb();
    $record = findVatInvoiceRequestByToken($pdo, $token);

    if ($record !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            submitVatInvoiceRequest($pdo, $token, $_POST);
            redirectTo('vat-invoice.php?t=' . urlencode($token) . '&done=1');
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
    }

    if ($record !== null && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $postedCompany = $record['company_name'];
        $postedTaxCode = $record['tax_code'];
        $postedAddress = $record['address'];
        $postedEmail   = $record['email'];
    }
} catch (RuntimeException | PDOException $e) {
    error_log('vat-invoice page: ' . $e->getMessage());
    $error = 'Hệ thống đang bận, vui lòng thử lại sau ít phút.';
}

$hasSubmitted = $record !== null && !empty($record['submitted_at']);
$showSuccess  = $hasSubmitted && !$isEditing;
?>
<!doctype html>
<html lang="vi">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Khai báo hóa đơn VAT — <?= escapeHtml($restaurant['name']) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/rating.css">
    <style>
        .vat-summary-box {
            margin: 14px 0 18px;
            padding: 12px 14px;
            border-radius: 10px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            font-size: 13px;
            text-align: left;
        }
        .vat-summary-box div {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 3px 0;
        }
        .vat-summary-box dt { color: #64748b; margin: 0; }
        .vat-summary-box dd { margin: 0; font-weight: 700; text-align: right; word-break: break-word; }
        .vat-edit-link {
            display: inline-block;
            margin-top: 14px;
            font-size: 13px;
            font-weight: 600;
            color: #2563eb;
            text-decoration: none;
        }
    </style>
</head>

<body class="rating-body">
    <main class="rating-card">
        <p class="rating-brand"><?= escapeHtml($restaurant['name']) ?></p>

        <?php if ($record === null): ?>
            <h1>Liên kết không hợp lệ</h1>
            <p class="rating-muted"><?= $error !== '' ? escapeHtml($error) : 'Liên kết khai báo hóa đơn VAT không tồn tại hoặc hóa đơn không yêu cầu xuất VAT. Quý khách vui lòng quét lại mã QR trên hóa đơn.' ?></p>

        <?php elseif ($showSuccess): ?>
            <div class="rating-done">
                <div class="rating-done-icon">✓</div>
                <h1>Đã ghi nhận thông tin VAT!</h1>
                <p class="rating-muted">
                    <?= $saved ? 'Cảm ơn quý khách! ' : '' ?>Hóa đơn <b><?= escapeHtml($record['invoice_code']) ?></b> · Bàn <b><?= escapeHtml($record['table_code']) ?></b><br>
                    Chúng tôi sẽ phát hành và gửi hóa đơn điện tử qua email của quý khách.
                </p>
                <dl class="vat-summary-box">
                    <div><dt>Tên đơn vị</dt><dd><?= escapeHtml($record['company_name']) ?></dd></div>
                    <div><dt>Mã số thuế</dt><dd><?= escapeHtml($record['tax_code']) ?></dd></div>
                    <div><dt>Địa chỉ</dt><dd><?= escapeHtml($record['address']) ?></dd></div>
                    <div><dt>Email nhận HĐ</dt><dd><?= escapeHtml($record['email']) ?></dd></div>
                    <div><dt>Tổng tiền có VAT</dt><dd><?= formatMoney((int) $record['total']) ?></dd></div>
                </dl>
                <a class="vat-edit-link" href="vat-invoice.php?t=<?= escapeHtml($token) ?>&edit=1">Chỉnh sửa thông tin</a>
            </div>

        <?php else: ?>
            <h1>Khai báo thông tin xuất hóa đơn VAT</h1>
            <p class="rating-muted">
                Hóa đơn <b><?= escapeHtml($record['invoice_code']) ?></b> · Bàn <b><?= escapeHtml($record['table_code']) ?></b><br>
                Tổng tiền hóa đơn (gồm VAT <?= escapeHtml(round($record['vat_rate'] * 100, 1)) ?>%): <b><?= formatMoney((int) $record['total']) ?></b>
            </p>

            <?php if ($error !== ''): ?>
                <div class="rating-error"><?= escapeHtml($error) ?></div>
            <?php endif; ?>

            <form method="post" action="vat-invoice.php?t=<?= escapeHtml($token) ?>">
                <label class="rating-field-label" for="vat-company">Tên công ty / Đơn vị mua hàng *</label>
                <input class="rating-input" id="vat-company" type="text" name="company_name" maxlength="255"
                    required value="<?= escapeHtml($postedCompany) ?>" placeholder="VD: Công ty TNHH ABC">

                <label class="rating-field-label" for="vat-tax">Mã số thuế *</label>
                <input class="rating-input" id="vat-tax" type="text" name="tax_code" maxlength="20"
                    required value="<?= escapeHtml($postedTaxCode) ?>" placeholder="VD: 0312345678 hoặc 0312345678-001">

                <label class="rating-field-label" for="vat-address">Địa chỉ xuất hóa đơn *</label>
                <textarea class="rating-input" id="vat-address" name="address" rows="2" maxlength="500"
                    required placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/TP"><?= escapeHtml($postedAddress) ?></textarea>

                <label class="rating-field-label" for="vat-email">Email nhận hóa đơn điện tử *</label>
                <input class="rating-input" id="vat-email" type="email" name="email" maxlength="255"
                    required value="<?= escapeHtml($postedEmail) ?>" placeholder="ketoan@congty.vn">

                <button class="rating-submit" type="submit">Xác nhận gửi thông tin VAT</button>
            </form>
        <?php endif; ?>
    </main>
</body>

</html>
