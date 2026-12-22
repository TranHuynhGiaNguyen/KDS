<?php
/*
|--------------------------------------------------------------------------
| SMARTDINE - LỊCH SỬ ĐẶT BÀN CỦA KHÁCH
|--------------------------------------------------------------------------
| - Không yêu cầu đăng nhập.
| - Tra cứu tất cả đặt bàn bằng số điện thoại.
| - Hiển thị lịch sử mới nhất trước.
| - Cho phép hủy từng lượt đặt bàn hợp lệ.
|--------------------------------------------------------------------------
*/

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/restaurant.php';
require_once __DIR__ . '/../includes/reservation-guard.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$pdo = getDbConnection();

if (!$pdo instanceof PDO) {
    die('Không thể kết nối cơ sở dữ liệu. Vui lòng kiểm tra MySQL/XAMPP.');
}

$restaurant = getRestaurantInfo();

/*
|--------------------------------------------------------------------------
| HÀM HỖ TRỢ
|--------------------------------------------------------------------------
*/

if (!function_exists('h')) {
    function h($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function formatBookingCode($id)
{
    return 'SD' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
}

function getBookingStatusLabel($status)
{
    $labels = [
        'pending' => 'Chờ xác nhận',
        'confirmed' => 'Đã xác nhận',
        'seated' => 'Đã vào bàn',
        'cancelled' => 'Đã hủy',
        'rejected' => 'Từ chối'
    ];

    return $labels[$status] ?? 'Không xác định';
}

function getBookingStatusClass($status)
{
    $classes = [
        'pending' => 'pending',
        'confirmed' => 'confirmed',
        'seated' => 'seated',
        'cancelled' => 'cancelled',
        'rejected' => 'rejected'
    ];

    return $classes[$status] ?? 'unknown';
}

/*
|--------------------------------------------------------------------------
| TOKEN BẢO VỆ FORM
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['booking_history_token'])) {
    $_SESSION['booking_history_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['booking_history_token'];

/*
|--------------------------------------------------------------------------
| DỮ LIỆU
|--------------------------------------------------------------------------
*/

$errors = [];
$success = '';

$phone = trim($_POST['phone'] ?? $_GET['phone'] ?? '');
$searched = false;
$bookings = [];

/*
|--------------------------------------------------------------------------
| KIỂM TRA SỐ ĐIỆN THOẠI
|--------------------------------------------------------------------------
*/

function isValidBookingPhone($phone)
{
    return isValidReservationPhone(normalizeReservationPhone((string) $phone));
}

/*
|--------------------------------------------------------------------------
| XỬ LÝ HỦY MỘT LƯỢT ĐẶT BÀN
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'cancel'
) {
    $token = $_POST['csrf_token'] ?? '';

    $phone = trim($_POST['phone'] ?? '');
    $bookingId = filter_var(
        $_POST['booking_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    if (
        !is_string($token)
        || !hash_equals($csrfToken, $token)
    ) {
        $errors[] = 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.';
    }

    if (!isValidBookingPhone($phone)) {
        $errors[] = 'Số điện thoại không hợp lệ.';
    }

    if (!$bookingId || $bookingId <= 0) {
        $errors[] = 'Mã đặt bàn không hợp lệ.';
    }

    if (empty($errors)) {
        try {
            /*
             * Chỉ hủy lượt đặt thuộc số điện thoại này.
             * Chỉ cho phép hủy khi trạng thái pending/confirmed
             * và thời gian đặt vẫn còn ở tương lai.
             */
            $normalizedPhone = normalizeReservationPhone($phone);
            $phoneCandidates = reservationPhoneCandidates($normalizedPhone, $phone);
            $phonePlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
            $update = $pdo->prepare("
                UPDATE public_reservations
                SET status = 'cancelled'
                WHERE id = ?
                  AND phone IN ($phonePlaceholders)
                  AND status IN ('pending', 'confirmed')
                  AND TIMESTAMP(reservation_date, reservation_time) > NOW()
            ");

            $update->execute(array_merge([$bookingId], $phoneCandidates));

            if ($update->rowCount() === 1) {
                $success = 'Đã hủy đặt bàn thành công.';
            } else {
                $errors[] = 'Không thể hủy lượt đặt bàn này. Có thể lượt đặt đã được xử lý, đã hủy hoặc đã đến thời gian sử dụng.';
            }

        } catch (PDOException $e) {
            $errors[] = 'Có lỗi xảy ra khi hủy đặt bàn. Vui lòng thử lại.';
        }
    }

    $searched = true;
}

/*
|--------------------------------------------------------------------------
| XỬ LÝ TRA CỨU LỊCH SỬ
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'search'
) {
    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token)
        || !hash_equals($csrfToken, $token)
    ) {
        $errors[] = 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.';
    }

    if (!isValidBookingPhone($phone)) {
        $errors[] = 'Vui lòng nhập số điện thoại hợp lệ.';
    }

    $searched = true;
}

/*
|--------------------------------------------------------------------------
| LẤY TOÀN BỘ LỊCH SỬ THEO SỐ ĐIỆN THOẠI
|--------------------------------------------------------------------------
*/

if ($searched && empty($errors)) {

    try {
        $normalizedPhone = normalizeReservationPhone($phone);
        $phoneCandidates = reservationPhoneCandidates($normalizedPhone, $phone);
        $phonePlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
        $stmt = $pdo->prepare("
            SELECT
                r.*,
                a.name AS area_name,
                t.code AS table_code,
                t.name AS table_name
            FROM public_reservations r
            LEFT JOIN restaurant_areas a
                ON a.id = r.area_id
            LEFT JOIN dining_tables t
                ON t.id = r.table_id
            WHERE r.phone IN ($phonePlaceholders)
            ORDER BY
                r.created_at DESC,
                r.id DESC
        ");

        $stmt->execute($phoneCandidates);

        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {
        $errors[] = 'Không thể tải lịch sử đặt bàn. Vui lòng thử lại.';
    }
}

/*
|--------------------------------------------------------------------------
| THỐNG KÊ LỊCH SỬ
|--------------------------------------------------------------------------
*/

$totalBookings = count($bookings);
$pendingCount = 0;
$confirmedCount = 0;
$cancelledCount = 0;

foreach ($bookings as $item) {
    if ($item['status'] === 'pending') {
        $pendingCount++;
    } elseif ($item['status'] === 'confirmed') {
        $confirmedCount++;
    } elseif ($item['status'] === 'cancelled') {
        $cancelledCount++;
    }
}

?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Lịch sử đặt bàn |
        <?= h($restaurant['name'] ?? 'NTKRestaurant') ?>
    </title>

    <link rel="icon" type="image/png" href="<?= h('../' . assetUrl('assets/images/ntk-favicon.png')) ?>">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400&display=swap">
    <link rel="stylesheet" href="<?= h('../' . assetUrl('assets/css/home.css')) ?>">
    <link rel="stylesheet" href="<?= h('../' . assetUrl('assets/css/mobile-nav.css')) ?>">

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: 'Be Vietnam Pro', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            color: #29251f;
            background:
                radial-gradient(circle at 8% 8%, rgba(244,123,8,.13), transparent 27%),
                radial-gradient(circle at 92% 22%, rgba(255,183,102,.18), transparent 26%),
                linear-gradient(135deg, #fff7ed 0%, #f7eee3 48%, #fff9f2 100%);
            min-height: 100vh;
            -webkit-font-smoothing: antialiased;
        }

        a { text-decoration: none; }

        .standalone-header {
            width: 100%;
            min-height: 76px;
            height: auto;
            padding: 12px 5%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 25px;
            color: #fff;
            background: linear-gradient(180deg, rgba(19, 23, 38, .98) 0%, rgba(19, 23, 38, .92) 100%);
            border-bottom: 1px solid rgba(255, 255, 255, .12);
            box-shadow: 0 6px 24px rgba(19, 23, 38, .18);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            position: relative;
            top: auto;
            left: auto;
            right: auto;
            z-index: 10;
        }

        .standalone-brand {
            display: inline-flex;
            align-items: center;
            justify-content: flex-start;
            padding: 2px 0;
            flex-shrink: 0;
            text-shadow: none;
        }

        .standalone-brand .standalone-logo-img {
            height: 52px;
            width: auto;
            max-width: 145px;
            display: block;
            object-fit: contain;
        }

        .standalone-header nav {
            display: flex;
            align-items: center;
            gap: 20px;
        }

        .standalone-header nav a {
            color: rgba(255, 255, 255, .92);
            font-weight: 700;
            font-size: 14px;
            padding: 4px 0;
            text-shadow: none;
            transition: color .2s ease;
        }

        .standalone-header nav a::after {
            display: none;
        }

        .standalone-header nav a:hover,
        .standalone-header nav a.active { color: #ff9838; }

        .standalone-reserve {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: auto;
            background: linear-gradient(135deg, #ff9638, #ed6b05);
            color: #fff;
            padding: 12px 20px;
            border-radius: 10px;
            font-weight: 800;
            font-size: 14px;
            box-shadow: 0 7px 17px rgba(244,123,8,.20);
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .standalone-reserve:hover {
            color: #fff;
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(244,123,8,.27);
        }

        .history-container {
            width: min(1080px, calc(100% - 32px));
            margin: 48px auto 70px;
        }

        .history-intro {
            text-align: center;
            margin-bottom: 30px;
            padding: 8px 16px;
        }

        .history-intro span {
            display: inline-block;
            color: #dc6a0b;
            font-weight: 900;
            letter-spacing: 2px;
            font-size: 12px;
            padding: 7px 13px;
            border: 1px solid #f4d3b1;
            border-radius: 30px;
            background: rgba(255,245,233,.8);
        }

        .history-intro h1 {
            color: #30271f;
            font-size: clamp(29px, 5vw, 42px);
            margin: 13px 0 10px;
            letter-spacing: -.6px;
        }

        .history-intro p {
            color: #786b5f;
            line-height: 1.8;
            max-width: 650px;
            margin: 0 auto;
        }

        .history-card {
            background: rgba(255,252,247,.88);
            padding: 32px;
            border: 1px solid #f0dfcc;
            border-radius: 23px;
            box-shadow: 0 22px 60px rgba(83,54,27,.10), 0 4px 14px rgba(83,54,27,.04);
            backdrop-filter: blur(8px);
        }

        .search-heading {
            margin: 0 0 8px;
            color: #33291f;
            font-size: 21px;
            font-weight: 900;
        }

        .search-description {
            color: #786b5f;
            font-size: 14px;
            line-height: 1.75;
            margin: 0 0 19px;
        }

        .search-form {
            display: flex;
            align-items: end;
            gap: 15px;
            padding: 19px;
            border: 1px solid #f1ddc7;
            border-radius: 16px;
            background: linear-gradient(135deg, #fff4e7, #fffaf4);
            box-shadow: inset 0 1px 0 rgba(255,255,255,.8);
        }

        .field {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .field label {
            color: #554638;
            font-size: 14px;
            font-weight: 800;
        }

        .field input {
            width: 100%;
            min-height: 48px;
            padding: 14px 15px;
            border: 1px solid #e8d8c7;
            border-radius: 11px;
            font: inherit;
            color: #33291f;
            background: #fffdf9;
            transition: border-color .2s ease, box-shadow .2s ease;
        }

        .field input::placeholder { color: #aa9b8c; }

        .field input:focus {
            outline: none;
            border-color: #f47b08;
            box-shadow: 0 0 0 4px rgba(244,123,8,.13);
        }

        .search-button {
            min-height: 48px;
            border: 0;
            border-radius: 11px;
            background: linear-gradient(135deg, #ff9638, #e96800);
            color: #fff;
            padding: 14px 25px;
            font-size: 14px;
            font-weight: 900;
            cursor: pointer;
            white-space: nowrap;
            box-shadow: 0 7px 17px rgba(229,105,0,.23);
            transition: transform .2s ease, box-shadow .2s ease, filter .2s ease;
        }

        .search-button:hover {
            filter: brightness(.96);
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(229,105,0,.30);
        }

        .alert {
            padding: 15px 18px;
            border-radius: 13px;
            margin-bottom: 19px;
            font-size: 14px;
            line-height: 1.7;
        }

        .alert.error {
            background: #fff0eb;
            color: #a33d20;
            border: 1px solid #f2c9b9;
        }

        .alert.success {
            background: #fff3e4;
            color: #94500c;
            border: 1px solid #f0d0a8;
        }

        .history-stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-top: 27px;
        }

        .stat-card {
            padding: 18px;
            border: 1px solid #f0dfcc;
            border-radius: 15px;
            background: linear-gradient(145deg, #fffaf3, #fff1e1);
            box-shadow: 0 7px 18px rgba(83,54,27,.045);
        }

        .stat-card small {
            display: block;
            color: #806f5f;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 9px;
        }

        .stat-card strong {
            color: #a95205;
            font-size: 27px;
            font-weight: 900;
        }

        .history-list-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin: 32px 0 18px;
        }

        .history-list-heading h2 {
            margin: 0;
            color: #33291f;
            font-size: 21px;
        }

        .history-list-heading span {
            color: #8a7868;
            font-size: 13px;
        }

        .booking-item {
            border: 1px solid #ebddce;
            border-radius: 17px;
            margin-bottom: 18px;
            overflow: hidden;
            background: #fffdf9;
            box-shadow: 0 9px 25px rgba(83,54,27,.06);
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .booking-item:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 30px rgba(83,54,27,.10);
        }

        .booking-header {
            padding: 19px 22px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            background: linear-gradient(120deg, #fff0df, #fff8ef);
            border-bottom: 1px solid #f0dfcc;
        }

        .booking-code {
            color: #df6908;
            font-size: 19px;
            font-weight: 900;
            letter-spacing: 1px;
        }

        .booking-created {
            display: block;
            color: #8b7c6e;
            font-size: 12px;
            margin-top: 6px;
        }

        .status {
            display: inline-block;
            padding: 8px 13px;
            border-radius: 30px;
            font-size: 12px;
            font-weight: 900;
        }

        .status.pending { color: #96520b; background: #ffebc9; }
        .status.confirmed { color: #236b43; background: #e1f3e5; }
        .status.seated { color: #2454a6; background: #e2edff; }
        .status.cancelled { color: #a33d35; background: #ffe8e4; }
        .status.rejected { color: #665d55; background: #eee9e3; }

        .booking-body {
            padding: 21px;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            background: #fffdf9;
        }

        .detail-item {
            display: flex;
            flex-direction: column;
            gap: 7px;
            min-width: 0;
            padding: 13px 14px;
            border: 1px solid #f0e7dd;
            border-radius: 11px;
            background: #fffaf4;
        }

        .detail-item small {
            color: #8a7868;
            font-size: 12px;
            font-weight: 700;
        }

        .detail-item strong {
            color: #342a21;
            font-size: 14px;
            line-height: 1.55;
            overflow-wrap: anywhere;
        }

        .booking-note {
            margin: 0 21px 20px;
            padding: 14px 16px;
            border: 1px solid #f0dfcc;
            border-radius: 11px;
            background: #fff5e9;
            color: #6f5b48;
            font-size: 13px;
            line-height: 1.75;
        }

        .booking-actions {
            padding: 16px 21px;
            border-top: 1px solid #f0e3d6;
            background: #fff8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
        }

        .booking-actions p {
            margin: 0;
            color: #817365;
            font-size: 12px;
            line-height: 1.6;
        }

        .cancel-button {
            border: 0;
            border-radius: 9px;
            background: #bd4338;
            color: #fff;
            padding: 11px 17px;
            font-weight: 800;
            cursor: pointer;
            box-shadow: 0 5px 13px rgba(189,67,56,.16);
            transition: background .2s ease, transform .2s ease;
        }

        .cancel-button:hover {
            background: #a9342b;
            transform: translateY(-1px);
        }

        .cancel-button:disabled { opacity: .6; cursor: not-allowed; }

        .empty-history {
            padding: 38px 22px;
            text-align: center;
            border: 1px dashed #e5c9aa;
            border-radius: 16px;
            background: #fff8ef;
            margin-top: 28px;
        }

        .empty-history strong {
            display: block;
            color: #493526;
            font-size: 18px;
            margin-bottom: 9px;
        }

        .empty-history p {
            color: #806f5f;
            font-size: 14px;
            line-height: 1.7;
        }

        .empty-history a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-top: 10px;
            background: linear-gradient(135deg, #ff9638, #e96800);
            color: #fff;
            padding: 12px 21px;
            border-radius: 9px;
            font-weight: 900;
            box-shadow: 0 7px 17px rgba(229,105,0,.20);
        }

        .history-help {
            margin-top: 26px;
            text-align: center;
            color: #817365;
            font-size: 13px;
        }

        .history-help a {
            color: #df6908;
            font-weight: 900;
        }

        .reservation-footer {
            text-align: center;
            background: #30271f;
            color: #fff5e9;
            padding: 30px 15px;
            line-height: 1.8;
            border-top: 3px solid #f47b08;
        }

        @media (max-width: 980px) {
            .standalone-header {
                padding: 12px 16px;
                gap: 12px;
            }
            .standalone-header nav {
                display: none;
            }
        }

        @media (max-width: 750px) {
            .standalone-header {
                padding: 12px 14px;
                gap: 10px;
            }
            .standalone-reserve { padding: 10px 13px; font-size: 12px; }
            .history-container { margin: 28px auto 45px; }
            .history-card { padding: 20px 16px; }
            .search-form { flex-direction: column; align-items: stretch; }
            .search-button { width: 100%; }
            .history-stats { grid-template-columns: repeat(2, 1fr); }
            .booking-body { grid-template-columns: repeat(2, 1fr); }
        }

        @media (max-width: 450px) {
            .history-list-heading {
                align-items: flex-start;
                flex-direction: column;
            }
            .history-stats { gap: 9px; }
            .stat-card { padding: 14px; }
            .booking-header { padding: 16px; }
            .booking-body {
                grid-template-columns: 1fr;
                padding: 15px;
            }
            .booking-note { margin: 0 15px 15px; }
            .booking-actions { padding: 14px 15px; }
        }
    </style>
</head>

<body>

<header class="standalone-header">

    <a class="standalone-brand" href="index.php" aria-label="<?= h($restaurant['name'] ?? 'NTKRestaurant') ?>">
        <img class="standalone-logo-img" src="<?= h('../' . assetUrl('assets/images/ntk-logo.png')) ?>" alt="<?= h($restaurant['name'] ?? 'NTKRestaurant') ?>">
    </a>

    <nav>
        <a href="index.php">Trang chủ</a>
        <a href="index.php#gioi-thieu">Giới thiệu</a>
        <a href="menu.php">Thực đơn</a>
        <a href="reservation.php">Đặt bàn</a>
        <a class="active" href="booking-history.php">Lịch sử đặt bàn</a>
    </nav>

    <div class="standalone-header-actions">
        <a class="standalone-reserve" href="reservation.php">
            Đặt bàn ngay
        </a>
        <button type="button" class="mobile-nav-toggle" aria-controls="site-mobile-drawer" aria-expanded="false" aria-label="Mở menu điều hướng">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
        </button>
    </div>

</header>
<?php $mobileActivePage = 'booking-history'; include __DIR__ . '/partials/mobile-drawer.php'; ?>

<main class="history-container">

    <section class="history-intro">
        <span><?= h(mb_strtoupper($restaurant['name'] ?? 'NTKRestaurant', 'UTF-8')) ?></span>

        <h1>Lịch sử đặt bàn</h1>

        <p>
            Theo dõi tất cả yêu cầu đặt bàn của bạn.
            Chỉ cần nhập số điện thoại đã sử dụng khi đặt bàn.
        </p>
    </section>

    <section class="history-card">

        <?php if ($success): ?>
            <div class="alert success">
                <strong><?= h($success) ?></strong>
            </div>
        <?php endif; ?>

        <?php foreach ($errors as $error): ?>
            <div class="alert error">
                <?= h($error) ?>
            </div>
        <?php endforeach; ?>

        <h2 class="search-heading">Tra cứu lịch sử</h2>

        <p class="search-description">
            Nhập số điện thoại đã sử dụng khi đặt bàn để xem
            tất cả các lượt đặt bàn tương ứng.
        </p>

        <form method="POST" action="booking-history.php" class="search-form">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= h($csrfToken) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="search"
            >

            <div class="field">
                <label for="phone">Số điện thoại *</label>

                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    required
                    maxlength="20"
                    placeholder="Nhập số điện thoại đã đặt bàn"
                    value="<?= h($phone) ?>"
                >
            </div>

            <button type="submit" class="search-button">
                Tra cứu lịch sử
            </button>

        </form>

        <?php if ($searched && empty($errors)): ?>

            <?php if ($totalBookings > 0): ?>

                <div class="history-stats">

                    <div class="stat-card">
                        <small>Tổng lượt đặt</small>
                        <strong><?= $totalBookings ?></strong>
                    </div>

                    <div class="stat-card">
                        <small>Chờ xác nhận</small>
                        <strong><?= $pendingCount ?></strong>
                    </div>

                    <div class="stat-card">
                        <small>Đã xác nhận</small>
                        <strong><?= $confirmedCount ?></strong>
                    </div>

                    <div class="stat-card">
                        <small>Đã hủy</small>
                        <strong><?= $cancelledCount ?></strong>
                    </div>

                </div>

                <div class="history-list-heading">
                    <h2>Các lượt đặt bàn của bạn</h2>
                    <span><?= $totalBookings ?> lượt đặt bàn</span>
                </div>

                <?php foreach ($bookings as $booking): ?>

                    <?php
                    $bookingDateTime = new DateTime(
                        $booking['reservation_date'] . ' ' .
                        $booking['reservation_time']
                    );

                    $canCancel = in_array(
                        $booking['status'],
                        ['pending', 'confirmed'],
                        true
                    ) && $bookingDateTime > new DateTime();
                    ?>

                    <article class="booking-item">

                        <div class="booking-header">

                            <div>
                                <div class="booking-code">
                                    <?= h(formatBookingCode($booking['id'])) ?>
                                </div>

                                <small class="booking-created">
                                    Ngày gửi:
                                    <?= h(date(
                                        'd/m/Y H:i',
                                        strtotime($booking['created_at'])
                                    )) ?>
                                </small>
                            </div>

                            <span class="status <?= h(getBookingStatusClass($booking['status'])) ?>">
                                <?= h(getBookingStatusLabel($booking['status'])) ?>
                            </span>

                        </div>

                        <div class="booking-body">

                            <div class="detail-item">
                                <small>Họ và tên</small>
                                <strong>
                                    <?= h($booking['customer_name']) ?>
                                </strong>
                            </div>

                            <div class="detail-item">
                                <small>Ngày đặt</small>
                                <strong>
                                    <?= h(date(
                                        'd/m/Y',
                                        strtotime($booking['reservation_date'])
                                    )) ?>
                                </strong>
                            </div>

                            <div class="detail-item">
                                <small>Giờ đặt</small>
                                <strong>
                                    <?= h(substr($booking['reservation_time'], 0, 5)) ?>
                                </strong>
                            </div>

                            <div class="detail-item">
                                <small>Số lượng khách</small>
                                <strong>
                                    <?= (int)$booking['guests'] ?> người
                                </strong>
                            </div>

                            <div class="detail-item">
                                <small>Khu vực</small>
                                <strong>
                                    <?= h($booking['area_name'] ?: 'Không xác định') ?>
                                </strong>
                            </div>

                            <div class="detail-item">
                                <small>Bàn</small>
                                <strong>
                                    <?= h(
                                        $booking['table_name']
                                        ?: $booking['table_code']
                                        ?: 'Không xác định'
                                    ) ?>

                                    <?php if (!empty($booking['table_code'])): ?>
                                        (<?= h($booking['table_code']) ?>)
                                    <?php endif; ?>
                                </strong>
                            </div>

                            <?php if (!empty($booking['email'])): ?>
                                <div class="detail-item">
                                    <small>Email</small>
                                    <strong>
                                        <?= h($booking['email']) ?>
                                    </strong>
                                </div>
                            <?php endif; ?>

                        </div>

                        <?php if (!empty($booking['note'])): ?>

                            <div class="booking-note">
                                <strong>Ghi chú:</strong>
                                <?= nl2br(h($booking['note'])) ?>
                            </div>

                        <?php endif; ?>

                        <?php if ($canCancel): ?>

                            <div class="booking-actions">

                                <p>
                                    Bạn có thể hủy lượt đặt này
                                    nếu không thể đến nhà hàng.
                                </p>

                                <form
                                    method="POST"
                                    action="booking-history.php"
                                    onsubmit="return confirm('Bạn có chắc chắn muốn hủy lượt đặt bàn <?= h(formatBookingCode($booking['id'])) ?> không?');"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= h($csrfToken) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="cancel"
                                    >

                                    <input
                                        type="hidden"
                                        name="phone"
                                        value="<?= h($phone) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="booking_id"
                                        value="<?= (int)$booking['id'] ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="cancel-button"
                                    >
                                        Hủy đặt bàn
                                    </button>

                                </form>

                            </div>

                        <?php else: ?>

                            <div class="booking-actions">
                                <p>
                                    <?php if ($booking['status'] === 'cancelled'): ?>
                                        Lượt đặt bàn này đã được hủy.
                                    <?php elseif ($booking['status'] === 'rejected'): ?>
                                        Yêu cầu đặt bàn này đã bị từ chối.
                                    <?php elseif ($booking['status'] === 'seated'): ?>
                                        Khách đã nhận bàn / đang phục vụ.
                                    <?php else: ?>
                                        Lượt đặt bàn đã đến hoặc qua thời gian sử dụng.
                                    <?php endif; ?>
                                </p>
                            </div>

                        <?php endif; ?>

                    </article>

                <?php endforeach; ?>

            <?php else: ?>

                <div class="empty-history">
                    <strong>Chưa tìm thấy lịch sử đặt bàn</strong>

                    <p>
                        Số điện thoại này chưa có lượt đặt bàn nào.
                        Vui lòng kiểm tra lại hoặc tạo một yêu cầu đặt bàn mới.
                    </p>

                    <a href="reservation.php">
                        Đặt bàn ngay
                    </a>
                </div>

            <?php endif; ?>

        <?php endif; ?>

        <div class="history-help">
            Bạn muốn đặt bàn mới?
            <a href="reservation.php">Đặt bàn ngay</a>
        </div>

    </section>

</main>

<footer class="reservation-footer">

    <strong>
        <?= h($restaurant['name'] ?? 'NTKRestaurant') ?>
    </strong>

    <br>

    Địa chỉ: <?= h($restaurant['address'] ?? '02 Võ Oanh, Thạnh Mỹ Tây, Hồ Chí Minh') ?>

    <br>

    Điện thoại: <?= h($restaurant['phone'] ?? '0777815075') ?>

    <br>

    Email: <?= h($restaurant['email'] ?? 'trangianguyen123@gmail.com') ?>

</footer>

</body>
</html>
