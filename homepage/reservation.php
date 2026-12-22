<?php
/*
|--------------------------------------------------------------------------
| PUBLIC RESERVATION - ĐẶT BÀN DÀNH CHO KHÁCH
|--------------------------------------------------------------------------
| - Không yêu cầu đăng nhập.
| - Khách tự chọn bàn.
| - Kiểm tra bàn trống theo ngày, giờ, số người và khu vực.
| - Chống đặt trùng lịch.
| - Lưu yêu cầu với trạng thái pending.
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

if (!$pdo) {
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

function reservationJson($data, $statusCode = 200)
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getAvailableTables(
    PDO $pdo,
    int $areaId,
    int $guests,
    string $date,
    string $time
): array {
    $start = new DateTime($date . ' ' . $time);
    $end = clone $start;
    $end->modify('+120 minutes');

    $sql = "
        SELECT
            t.id,
            t.code,
            t.name,
            t.capacity,
            a.name AS area_name,
            CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM public_reservations r
                    WHERE r.table_id = t.id
                      AND r.status IN ('pending', 'confirmed', 'seated')
                      AND TIMESTAMP(r.reservation_date, r.reservation_time)
                          < :requested_end
                      AND DATE_ADD(
                          TIMESTAMP(r.reservation_date, r.reservation_time),
                          INTERVAL r.duration_minutes MINUTE
                      ) > :requested_start
                )
                THEN 0
                ELSE 1
            END AS is_available
        FROM dining_tables t
        INNER JOIN restaurant_areas a ON a.id = t.area_id
        WHERE t.area_id = :area_id
          AND t.status = 'active'
          AND a.status = 'active'
          AND t.capacity >= :guests
        ORDER BY t.capacity ASC, t.sort_order ASC, t.id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':requested_end' => $end->format('Y-m-d H:i:s'),
        ':requested_start' => $start->format('Y-m-d H:i:s'),
        ':area_id' => $areaId,
        ':guests' => $guests
    ]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| TẠO BẢNG ĐẶT BÀN NẾU CHƯA CÓ
|--------------------------------------------------------------------------
*/

$pdo->exec("
    CREATE TABLE IF NOT EXISTS public_reservations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        customer_name VARCHAR(120) NOT NULL,
        phone VARCHAR(20) NOT NULL,
        email VARCHAR(120) DEFAULT NULL,
        guests INT NOT NULL,
        reservation_date DATE NOT NULL,
        reservation_time TIME NOT NULL,
        duration_minutes INT NOT NULL DEFAULT 120,
        area_id INT NOT NULL,
        table_id INT NOT NULL,
        note TEXT DEFAULT NULL,
        status ENUM('pending','confirmed','seated','cancelled','rejected')
            NOT NULL DEFAULT 'pending',
        seated_at DATETIME DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_reservation_date (reservation_date),
        INDEX idx_reservation_phone (phone),
        INDEX idx_reservation_table (table_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

ensureReservationRateLimitSchema($pdo);

/*
|--------------------------------------------------------------------------
| TOKEN BẢO VỆ FORM & MỐC THỜI GIAN MỞ FORM (CHỐNG BOT)
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['public_reservation_token'])) {
    $_SESSION['public_reservation_token'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['public_reservation_form_ts'])) {
    $_SESSION['public_reservation_form_ts'] = time();
}

/*
|--------------------------------------------------------------------------
| LẤY DANH SÁCH KHU VỰC
|--------------------------------------------------------------------------
*/

$areas = $pdo->query("
    SELECT id, name, description
    FROM restaurant_areas
    WHERE status = 'active'
    ORDER BY sort_order ASC, id ASC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| AJAX: LẤY DANH SÁCH BÀN THEO NGÀY, GIỜ, SỐ NGƯỜI, KHU VỰC
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'GET'
    && ($_GET['action'] ?? '') === 'available_tables'
) {
    $date = trim($_GET['date'] ?? '');
    $time = trim($_GET['time'] ?? '');
    $areaId = filter_var($_GET['area_id'] ?? '', FILTER_VALIDATE_INT);
    $guests = filter_var($_GET['guests'] ?? '', FILTER_VALIDATE_INT);

    if (
        !$date ||
        !$time ||
        !$areaId ||
        !$guests ||
        $guests < 1 ||
        $guests > 30
    ) {
        reservationJson([
            'success' => false,
            'message' => 'Vui lòng nhập đầy đủ ngày, giờ, số người và khu vực.'
        ], 400);
    }

    $dateTime = DateTime::createFromFormat('!Y-m-d H:i', $date . ' ' . $time);

    if (
        !$dateTime ||
        $dateTime->format('Y-m-d H:i') !== $date . ' ' . $time
    ) {
        reservationJson([
            'success' => false,
            'message' => 'Ngày hoặc giờ không hợp lệ.'
        ], 400);
    }

    if ($dateTime < new DateTime()) {
        reservationJson([
            'success' => false,
            'message' => 'Không thể chọn thời gian đã qua.'
        ], 400);
    }

    $areaCheck = $pdo->prepare("
        SELECT id
        FROM restaurant_areas
        WHERE id = ? AND status = 'active'
    ");
    $areaCheck->execute([$areaId]);

    if (!$areaCheck->fetch()) {
        reservationJson([
            'success' => false,
            'message' => 'Khu vực không hợp lệ hoặc đã ngừng hoạt động.'
        ], 400);
    }

    $tables = getAvailableTables(
        $pdo,
        (int)$areaId,
        (int)$guests,
        $date,
        $time
    );

    reservationJson([
        'success' => true,
        'tables' => $tables
    ]);
}

/*
|--------------------------------------------------------------------------
| KHỞI TẠO FORM
|--------------------------------------------------------------------------
*/

$errors = [];
$success = '';
$bookingCode = '';

$form = [
    'customer_name' => '',
    'phone' => '',
    'email' => '',
    'guests' => '2',
    'reservation_date' => '',
    'reservation_time' => '18:00',
    'area_id' => '',
    'table_id' => '',
    'note' => ''
];

/*
|--------------------------------------------------------------------------
| XỬ LÝ GỬI FORM ĐẶT BÀN
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    foreach ($form as $key => $value) {
        $form[$key] = trim($_POST[$key] ?? $value);
    }

    $token = $_POST['reservation_token'] ?? '';
    $botCheckPassed = true;

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['public_reservation_token'], $token)
    ) {
        $errors[] = 'Phiên gửi biểu mẫu không hợp lệ. Vui lòng tải lại trang.';
        $botCheckPassed = false;
    } else {
        $botTrap = checkReservationBotTrap(
            $_POST,
            (int) ($_SESSION['public_reservation_form_ts'] ?? 0)
        );
        if (!$botTrap['ok']) {
            $errors[] = $botTrap['message'];
            $botCheckPassed = false;
        }
    }

    if ($form['customer_name'] === '') {
        $errors[] = 'Vui lòng nhập họ và tên.';
    }

    $normalizedPhone = normalizeReservationPhone($form['phone']);
    if (!isValidReservationPhone($normalizedPhone)) {
        $errors[] = 'Số điện thoại Việt Nam không hợp lệ (ví dụ: 0901234567).';
    }

    if (
        $form['email'] !== '' &&
        !filter_var($form['email'], FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = 'Email không hợp lệ.';
    }

    $guests = filter_var($form['guests'], FILTER_VALIDATE_INT);

    if (!$guests || $guests < 1 || $guests > 30) {
        $errors[] = 'Số lượng khách phải từ 1 đến 30.';
    }

    $dateTime = DateTime::createFromFormat(
        '!Y-m-d H:i',
        $form['reservation_date'] . ' ' . $form['reservation_time']
    );

    if (
        !$dateTime ||
        $dateTime->format('Y-m-d H:i') !==
            $form['reservation_date'] . ' ' . $form['reservation_time']
    ) {
        $errors[] = 'Ngày hoặc giờ đặt bàn không hợp lệ.';
    } elseif ($dateTime < new DateTime()) {
        $errors[] = 'Không thể đặt bàn vào thời gian đã qua.';
    }

    $areaId = filter_var($form['area_id'], FILTER_VALIDATE_INT);
    $tableId = filter_var($form['table_id'], FILTER_VALIDATE_INT);

    if (!$areaId) {
        $errors[] = 'Vui lòng chọn khu vực.';
    }

    if (!$tableId) {
        $errors[] = 'Vui lòng chọn bàn.';
    }

    if ($areaId) {
        $areaCheck = $pdo->prepare("
            SELECT id
            FROM restaurant_areas
            WHERE id = ? AND status = 'active'
        ");
        $areaCheck->execute([$areaId]);

        if (!$areaCheck->fetch()) {
            $errors[] = 'Khu vực đã chọn không còn hoạt động.';
        }
    }

    if (!$errors && $botCheckPassed) {
        try {
            $clientIp = getReservationClientIp();
            $pdo->beginTransaction();

            /*
             * Lớp 2: Kiểm tra giới hạn tần suất theo IP và SĐT (atomic FOR UPDATE).
             * Chỉ trừ lượt khi lưu đơn thành công để không phạt khách gặp bàn vừa bị chọn.
             */
            $rlState = checkReservationRateLimitInTx($pdo, $clientIp, $normalizedPhone);
            if (!$rlState['allowed']) {
                throw new Exception($rlState['message']);
            }

            /*
             * Lớp 1a: Giới hạn tối đa số đơn đang chờ duyệt (pending) trên 1 SĐT.
             */
            if (countActivePendingByPhone($pdo, $normalizedPhone, $form['phone']) >= RESERVATION_MAX_PENDING_PER_PHONE) {
                throw new Exception(
                    'Số điện thoại này đang có ' . RESERVATION_MAX_PENDING_PER_PHONE . ' yêu cầu chờ xác nhận. Vui lòng chờ nhà hàng xử lý hoặc hủy bớt tại trang Tra cứu đặt bàn.'
                );
            }

            $startDateTime = new DateTime(
                $form['reservation_date'] . ' ' . $form['reservation_time']
            );

            $endDateTime = clone $startDateTime;
            $endDateTime->modify('+120 minutes');
            $startSql = $startDateTime->format('Y-m-d H:i:s');
            $endSql = $endDateTime->format('Y-m-d H:i:s');

            /*
             * Lớp 1b: Kiểm tra trùng lịch theo khoảng 120 phút đối với cùng SĐT đã chuẩn hóa.
             */
            if (hasOverlappingPhoneReservation($pdo, $normalizedPhone, $startSql, $endSql, $form['phone'])) {
                throw new Exception(
                    'Bạn đã có yêu cầu đặt bàn bằng số điện thoại này trong cùng khung giờ (120 phút).'
                );
            }

            /*
             * Khóa dòng bàn được chọn trong lúc xử lý
             * để hạn chế hai yêu cầu cùng chọn một bàn.
             */
            $lockTable = $pdo->prepare("
                SELECT id, code, name, capacity
                FROM dining_tables
                WHERE id = ?
                  AND area_id = ?
                  AND status = 'active'
                  AND capacity >= ?
                FOR UPDATE
            ");

            $lockTable->execute([
                $tableId,
                $areaId,
                $guests
            ]);

            $table = $lockTable->fetch(PDO::FETCH_ASSOC);

            if (!$table) {
                throw new Exception(
                    'Bàn bạn chọn không còn hợp lệ hoặc không đủ sức chứa. Vui lòng chọn bàn khác.'
                );
            }

            /*
             * Kiểm tra lại lịch trùng của bàn ngay trước khi lưu.
             * Khoảng sử dụng bàn mặc định là 120 phút.
             */
            $checkConflict = $pdo->prepare("
                SELECT id
                FROM public_reservations
                WHERE table_id = :table_id
                  AND status IN ('pending', 'confirmed', 'seated')
                  AND TIMESTAMP(reservation_date, reservation_time)
                      < :requested_end
                  AND DATE_ADD(
                      TIMESTAMP(reservation_date, reservation_time),
                      INTERVAL duration_minutes MINUTE
                  ) > :requested_start
                LIMIT 1
            ");

            $checkConflict->execute([
                ':table_id' => $tableId,
                ':requested_end' => $endSql,
                ':requested_start' => $startSql
            ]);

            if ($checkConflict->fetch()) {
                throw new Exception(
                    'Rất tiếc, bàn này vừa được đặt vào khung giờ bạn chọn. Vui lòng chọn bàn khác.'
                );
            }

            /*
             * Lưu đặt bàn với SĐT đã chuẩn hóa.
             */
            $insert = $pdo->prepare("
                INSERT INTO public_reservations (
                    customer_name,
                    phone,
                    email,
                    guests,
                    reservation_date,
                    reservation_time,
                    duration_minutes,
                    area_id,
                    table_id,
                    note,
                    status
                ) VALUES (
                    :customer_name,
                    :phone,
                    :email,
                    :guests,
                    :reservation_date,
                    :reservation_time,
                    120,
                    :area_id,
                    :table_id,
                    :note,
                    'pending'
                )
            ");

            $insert->execute([
                ':customer_name' => $form['customer_name'],
                ':phone' => $normalizedPhone,
                ':email' => $form['email'] ?: null,
                ':guests' => $guests,
                ':reservation_date' => $form['reservation_date'],
                ':reservation_time' => $form['reservation_time'],
                ':area_id' => $areaId,
                ':table_id' => $tableId,
                ':note' => $form['note'] ?: null
            ]);

            $newId = $pdo->lastInsertId();

            $bookingCode = 'SD' . str_pad(
                (string)$newId,
                6,
                '0',
                STR_PAD_LEFT
            );

            consumeReservationRateLimitInTx($pdo, $rlState);

            $pdo->commit();
            pruneReservationRateLimits($pdo);

            $success = 'Đặt bàn thành công! Yêu cầu của bạn đang chờ nhà hàng xác nhận.';

            $_SESSION['public_reservation_token'] = bin2hex(random_bytes(32));
            $_SESSION['public_reservation_form_ts'] = time();

            $form = [
                'customer_name' => '',
                'phone' => '',
                'email' => '',
                'guests' => '2',
                'reservation_date' => '',
                'reservation_time' => '18:00',
                'area_id' => '',
                'table_id' => '',
                'note' => ''
            ];

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $errors[] = $e instanceof PDOException
                ? 'Có lỗi khi lưu đặt bàn. Vui lòng thử lại.'
                : $e->getMessage();
        }
    }
}

$minDate = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Đặt bàn | <?= h($restaurant['name'] ?? 'NTKRestaurant') ?></title>

    <link rel="icon" type="image/png" href="<?= h('../' . assetUrl('assets/images/ntk-favicon.png')) ?>">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400&display=swap">
    <link rel="stylesheet" href="<?= h('../' . assetUrl('assets/css/home.css')) ?>">
    <link rel="stylesheet" href="<?= h('../' . assetUrl('assets/css/mobile-nav.css')) ?>">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: 'Be Vietnam Pro', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background:
                radial-gradient(circle at 10% 10%, rgba(244,123,8,.10), transparent 28%),
                radial-gradient(circle at 90% 20%, rgba(244,123,8,.07), transparent 25%),
                linear-gradient(180deg, #fff8f1 0%, #f7f4f0 52%, #fff8f1 100%);
            color: #181c26;
            -webkit-font-smoothing: antialiased;
        }

        a {
            text-decoration: none;
        }

        /* HEADER VÀ LOGO */
        .standalone-header {
            width: 100%;
            min-height: 76px;
            height: auto;
            padding: 12px 5%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 25px;
            background: linear-gradient(180deg, rgba(19, 23, 38, .98) 0%, rgba(19, 23, 38, .92) 100%);
            border-bottom: 1px solid rgba(255, 255, 255, .12);
            box-shadow: 0 6px 24px rgba(19, 23, 38, .18);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            color: #fff;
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
            font-weight: 600;
            font-size: 14px;
            padding: 4px 0;
            text-shadow: none;
            white-space: nowrap;
        }

        .standalone-header nav a::after {
            display: none;
        }

        .standalone-header nav a:hover,
        .standalone-header nav a.active {
            color: #ff9838;
        }

        /* TRA CỨU ĐẶT BÀN */
        .standalone-header nav .booking-lookup-link {
            color: #ffb45f;
            font-weight: 700;
        }

        .standalone-header nav .booking-lookup-link:hover {
            color: #fff;
            text-decoration: underline;
        }

        .standalone-header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .standalone-phone {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 14px;
            border: 1px solid rgba(255, 255, 255, .28);
            border-radius: 9px;
            background: rgba(255, 255, 255, .08);
            color: #fff;
            font-size: 13px;
            font-weight: 700;
            text-shadow: none;
            white-space: nowrap;
            transition: .2s ease;
        }

        .standalone-phone:hover {
            border-color: #f47b08;
            color: #fff;
            background: rgba(255, 255, 255, .16);
        }

        .standalone-reserve {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: auto;
            background: #f47b08;
            color: #fff;
            padding: 12px 20px;
            border-radius: 9px;
            font-weight: 800;
            font-size: 14px;
            white-space: nowrap;
        }

        .standalone-reserve:hover {
            background: #e06d04;
            color: #fff;
            transform: translateY(-1px);
        }

        /* NỘI DUNG */
        .reservation-container {
            width: min(1050px, calc(100% - 30px));
            margin: 48px auto 70px;
        }

        .reservation-intro {
            text-align: center;
            margin-bottom: 30px;
        }

        .reservation-intro .eyebrow {
            color: #f47b08;
            font-weight: 800;
            letter-spacing: 2px;
            font-size: 13px;
        }

        .reservation-intro h1 {
            font-size: clamp(30px, 5vw, 44px);
            margin: 12px 0;
        }

        .reservation-intro p {
            color: #667085;
            line-height: 1.7;
            max-width: 620px;
            margin: 0 auto;
        }

        .reservation-card {
            background: rgba(255,255,255,.94);
            padding: 38px;
            border: 1px solid rgba(244,123,8,.12);
            border-radius: 24px;
            box-shadow:
                0 24px 70px rgba(50, 35, 20, .10),
                0 4px 18px rgba(50, 35, 20, .05);
            backdrop-filter: blur(8px);
        }

        .form-section-title {
            font-size: 18px;
            font-weight: 800;
            margin: 0 0 20px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 19px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        .field label {
            font-size: 14px;
            font-weight: 700;
        }

        .field input,
        .field select,
        .field textarea {
            width: 100%;
            padding: 14px 15px;
            border: 1px solid #e2e5e8;
            border-radius: 11px;
            font: inherit;
            background: #fff;
            color: #181c26;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }

        .field input:focus,
        .field select:focus,
        .field textarea:focus {
            outline: none;
            border-color: #f47b08;
            background: #fffdfa;
            box-shadow: 0 0 0 4px rgba(244, 123, 8, .10);
        }

        .field textarea {
            min-height: 95px;
            resize: vertical;
        }

        .section-divider {
            border: 0;
            border-top: 1px solid #eee;
            margin: 27px 0;
        }

        /* CHỌN BÀN */
        .table-help {
            color: #667085;
            font-size: 13px;
            line-height: 1.6;
            margin: -8px 0 17px;
        }

        .table-status {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 17px;
            font-size: 13px;
            color: #555;
        }

        .status-item {
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }

        .status-dot {
            width: 11px;
            height: 11px;
            display: inline-block;
            border-radius: 50%;
        }

        .dot-available {
            background: #20a464;
        }

        .dot-unavailable {
            background: #dc5555;
        }

        .dot-selected {
            background: #f47b08;
        }

        .table-list {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 13px;
        }

        .table-option {
            position: relative;
        }

        .table-option input {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .table-option label {
            min-height: 112px;
            border: 1px solid #dfe3e8;
            border-radius: 12px;
            padding: 15px 12px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            gap: 7px;
            text-align: center;
            cursor: pointer;
            transition: .2s;
            background: #fff;
        }

        .table-option label strong {
            font-size: 17px;
        }

        .table-option label span {
            font-size: 13px;
            color: #667085;
        }

        .table-option label .table-state {
            font-weight: 700;
            color: #16834d;
        }

        .table-option input:checked + label {
            border: 2px solid #f47b08;
            background: #fff6ec;
            box-shadow: 0 4px 15px rgba(244, 123, 8, .12);
        }

        .table-option.unavailable label {
            background: #f5f5f5;
            color: #999;
            cursor: not-allowed;
            border-color: #e4e4e4;
        }

        .table-option.unavailable label .table-state {
            color: #c33;
        }

        .table-message {
            border-radius: 9px;
            padding: 13px 15px;
            background: #f5f7fa;
            color: #667085;
            font-size: 14px;
            line-height: 1.6;
        }

        .table-message.error-message {
            background: #fff0f0;
            color: #a32121;
        }

        .table-message.success-message {
            background: #edf9f0;
            color: #176b35;
        }

        .selected-table-info {
            display: none;
            margin-top: 15px;
            padding: 13px 15px;
            border-radius: 9px;
            background: #fff6ec;
            color: #9a4c00;
            font-size: 14px;
        }

        /* NÚT VÀ THÔNG BÁO */
        .submit-button {
            width: 100%;
            border: 0;
            border-radius: 9px;
            background: #f47b08;
            color: white;
            padding: 16px;
            font-size: 16px;
            font-weight: 800;
            cursor: pointer;
            margin-top: 25px;
            transition: .2s;
        }

        .submit-button:hover {
            background: #e06d04;
        }

        .submit-button:disabled {
            opacity: .6;
            cursor: not-allowed;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 9px;
            margin-bottom: 18px;
            line-height: 1.7;
            font-size: 14px;
        }

        .alert.error {
            background: #fff0f0;
            color: #a32121;
        }

        .alert.success {
            width: 100%;
            box-sizing: border-box;
            margin: 0 0 30px;
            padding: 0;
            border: 1px solid #f2d2a9;
            border-radius: 20px;
            overflow: hidden;
            background: #fff8ef;
            color: #6f451d;
            box-shadow: 0 12px 32px rgba(244, 123, 8, .10);
        }

        .success-top {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 14px;
            min-height: 78px;
            padding: 18px 24px;
            box-sizing: border-box;
            background: linear-gradient(135deg, #fff0dc 0%, #fff8ef 100%);
            border-bottom: 1px solid #f3dfc2;
        }

        .success-icon {
            width: 44px;
            height: 44px;
            flex: 0 0 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #f47b08;
            color: #fff;
            font-size: 25px;
            font-weight: 900;
            line-height: 1;
            box-shadow: 0 6px 16px rgba(244, 123, 8, .25);
        }

        .success-title {
            margin: 0;
            color: #9a4f00;
            font-size: 16px;
            font-weight: 800;
            line-height: 1.55;
        }

        .success-content {
            padding: 24px 26px 25px;
            text-align: center;
        }

        .success-label {
            display: block;
            margin: 0 0 9px;
            color: #7b6a59;
            font-size: 13px;
            font-weight: 800;
            letter-spacing: .2px;
        }

        .booking-code {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            min-height: 58px;
            box-sizing: border-box;
            padding: 12px 18px;
            border: 2px dashed #f47b08;
            border-radius: 12px;
            background: #fffdf9;
            color: #9a4f00;
            font-size: 25px;
            font-weight: 900;
            letter-spacing: 2px;
            line-height: 1;
            box-shadow: 0 5px 16px rgba(244, 123, 8, .08);
        }

        .success-note {
            max-width: 680px;
            margin: 15px auto 0;
            color: #6f6258;
            font-size: 13px;
            line-height: 1.75;
        }

        .success-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-width: 175px;
            min-height: 44px;
            box-sizing: border-box;
            margin-top: 16px;
            padding: 11px 20px;
            border-radius: 10px;
            background: #f47b08;
            color: #fff !important;
            font-size: 14px;
            font-weight: 800;
            line-height: 1;
            text-decoration: none;
            box-shadow: 0 7px 18px rgba(244, 123, 8, .25);
            transition: transform .18s ease, background .18s ease, box-shadow .18s ease;
        }

        .success-link:hover {
            background: #d96800;
            color: #fff !important;
            text-decoration: none;
            transform: translateY(-1px);
            box-shadow: 0 10px 22px rgba(244, 123, 8, .32);
        }

        /* FOOTER */
        .reservation-footer {
            text-align: center;
            background: #181c26;
            color: #fff;
            padding: 30px 15px;
            line-height: 1.8;
        }

        /* RESPONSIVE */
        @media (max-width: 980px) {
            .standalone-header {
                padding: 12px 16px;
                gap: 12px;
            }
            .standalone-header nav {
                display: none;
            }
            .standalone-phone {
                display: none;
            }
        }

        @media (max-width: 700px) {
            .alert.success {
                border-radius: 16px;
            }

            .success-top {
                min-height: auto;
                padding: 15px 16px;
            }

            .success-content {
                padding: 18px 16px 20px;
            }

            .success-icon {
                width: 38px;
                height: 38px;
                flex-basis: 38px;
                font-size: 21px;
            }

            .success-title {
                font-size: 14px;
            }

            .booking-code {
                min-height: 52px;
                font-size: 21px;
            }

            .success-link {
                width: 100%;
                max-width: 250px;
            }

            .standalone-header {
                padding: 12px 14px;
                gap: 10px;
            }

            .standalone-header-actions {
                margin-left: auto;
                gap: 8px;
            }

            .standalone-reserve {
                padding: 10px 13px;
                font-size: 12px;
            }

            .reservation-container {
                margin: 28px auto 45px;
            }

            .reservation-card {
                padding: 20px 16px;
                border-radius: 18px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .field.full {
                grid-column: auto;
            }

            .table-list {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 380px) {
            .standalone-brand .standalone-logo-img {
                height: 40px;
            }

            .standalone-reserve {
                padding: 8px 10px;
                font-size: 12px;
            }
        }
    </style>
</head>

<body>

<!-- HEADER: LOGO VÀ MENU HOMEPAGE -->
<header class="standalone-header">

    <a class="standalone-brand" href="index.php" aria-label="<?= h($restaurant['name'] ?? 'NTKRestaurant') ?>">
        <img class="standalone-logo-img" src="<?= h('../' . assetUrl('assets/images/ntk-logo.png')) ?>" alt="<?= h($restaurant['name'] ?? 'NTKRestaurant') ?>">
    </a>

    <nav>
        <a href="index.php">Trang chủ</a>
        <a href="index.php#gioi-thieu">Giới thiệu</a>
        <a href="menu.php">Thực đơn</a>
        <a class="active" href="reservation.php">Đặt bàn</a>
        <a href="booking-history.php" class="booking-lookup-link">
            Tra cứu đặt bàn
        </a>
    </nav>

    <div class="standalone-header-actions">
        <a class="standalone-phone" href="../index.php?page=login">
            Đăng nhập
        </a>
        <a class="standalone-reserve" href="reservation.php">
            Đặt bàn ngay
        </a>
        <button type="button" class="mobile-nav-toggle" aria-controls="site-mobile-drawer" aria-expanded="false" aria-label="Mở menu điều hướng">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
        </button>
    </div>

</header>
<?php $mobileActivePage = 'reservation'; include __DIR__ . '/partials/mobile-drawer.php'; ?>

<main class="reservation-container">

    <section class="reservation-intro">
        <span class="eyebrow"><?= h(mb_strtoupper($restaurant['name'] ?? 'NTKRestaurant', 'UTF-8')) ?></span>
        <h1>Đặt bàn ngay</h1>
        <p>
            Chọn thời gian, khu vực và bàn phù hợp.
            Nhà hàng sẽ tiếp nhận và xác nhận yêu cầu đặt bàn của bạn.
        </p>
    </section>

    <section class="reservation-card">

        <?php if ($success): ?>
            <div class="alert success">
                <div class="success-top">
                    <div class="success-icon">✓</div>
                    <p class="success-title">
                        <?= h($success) ?>
                    </p>
                </div>

                <?php if ($bookingCode): ?>
                    <div class="success-content">
                        <span class="success-label">Mã đặt bàn của bạn</span>

                        <div class="booking-code">
                            <?= h($bookingCode) ?>
                        </div>

                        <p class="success-note">
                            Vui lòng lưu lại mã đặt bàn để đối chiếu khi nhận bàn và dùng số điện thoại đã đăng ký để tra cứu.
                            Nhà hàng sẽ liên hệ với bạn để xác nhận yêu cầu.
                        </p>

                        <a href="booking-history.php" class="success-link">
                            → Tra cứu đặt bàn
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($errors as $error): ?>
            <div class="alert error">
                <?= h($error) ?>
            </div>
        <?php endforeach; ?>

        <form method="POST" action="" id="reservationForm">

            <input
                type="hidden"
                name="reservation_token"
                value="<?= h($_SESSION['public_reservation_token']) ?>"
            >

            <div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;opacity:0;pointer-events:none;" aria-hidden="true">
                <label for="website">Website</label>
                <input type="text" id="website" name="website" tabindex="-1" autocomplete="off" value="">
            </div>

            <h2 class="form-section-title">Thông tin khách hàng</h2>

            <div class="form-grid">

                <div class="field full">
                    <label for="customer_name">Họ và tên *</label>
                    <input
                        type="text"
                        id="customer_name"
                        name="customer_name"
                        required
                        maxlength="120"
                        value="<?= h($form['customer_name']) ?>"
                        placeholder="Nhập họ và tên"
                    >
                </div>

                <div class="field">
                    <label for="phone">Số điện thoại *</label>
                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        required
                        maxlength="20"
                        value="<?= h($form['phone']) ?>"
                        placeholder="Nhập số điện thoại"
                    >
                </div>

                <div class="field">
                    <label for="email">Email</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        maxlength="120"
                        value="<?= h($form['email']) ?>"
                        placeholder="example@gmail.com"
                    >
                </div>

            </div>

            <hr class="section-divider">

            <h2 class="form-section-title">Thông tin đặt bàn</h2>

            <div class="form-grid">

                <div class="field">
                    <label for="guests">Số lượng khách *</label>
                    <input
                        type="number"
                        id="guests"
                        name="guests"
                        min="1"
                        max="30"
                        required
                        value="<?= h($form['guests']) ?>"
                    >
                </div>

                <div class="field">
                    <label for="area_id">Khu vực *</label>
                    <select id="area_id" name="area_id" required>
                        <option value="">-- Chọn khu vực --</option>

                        <?php foreach ($areas as $area): ?>
                            <option
                                value="<?= (int)$area['id'] ?>"
                                <?= (string)$form['area_id'] === (string)$area['id'] ? 'selected' : '' ?>
                            >
                                <?= h($area['name']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="field">
                    <label for="reservation_date">Ngày đặt *</label>
                    <input
                        type="date"
                        id="reservation_date"
                        name="reservation_date"
                        min="<?= h($minDate) ?>"
                        required
                        value="<?= h($form['reservation_date']) ?>"
                    >
                </div>

                <div class="field">
                    <label for="reservation_time">Giờ đặt *</label>
                    <input
                        type="time"
                        id="reservation_time"
                        name="reservation_time"
                        required
                        value="<?= h($form['reservation_time']) ?>"
                    >
                </div>

            </div>

            <hr class="section-divider">

            <h2 class="form-section-title">Chọn bàn</h2>

            <p class="table-help">
                Sau khi chọn ngày, giờ, số lượng khách và khu vực,
                hệ thống sẽ hiển thị những bàn phù hợp để bạn lựa chọn.
            </p>

            <div class="table-status">
                <span class="status-item">
                    <i class="status-dot dot-available"></i>
                    Còn trống
                </span>

                <span class="status-item">
                    <i class="status-dot dot-unavailable"></i>
                    Đã được đặt
                </span>

                <span class="status-item">
                    <i class="status-dot dot-selected"></i>
                    Đang chọn
                </span>
            </div>

            <div id="tableMessage" class="table-message">
                Vui lòng chọn ngày, giờ, số người và khu vực để xem bàn.
            </div>

            <div id="tableList" class="table-list"></div>

            <div id="selectedTableInfo" class="selected-table-info"></div>

            <input
                type="hidden"
                name="table_id"
                id="table_id"
                value="<?= h($form['table_id']) ?>"
            >

            <hr class="section-divider">

            <div class="field">
                <label for="note">Ghi chú</label>
                <textarea
                    id="note"
                    name="note"
                    maxlength="1000"
                    placeholder="Ví dụ: Có trẻ em, cần ghế trẻ em, yêu cầu vị trí ngồi..."
                ><?= h($form['note']) ?></textarea>
            </div>

            <button class="submit-button" type="submit" id="submitButton">
                Gửi yêu cầu đặt bàn
            </button>

        </form>

    </section>

</main>

<footer class="reservation-footer">
    <strong><?= h($restaurant['name'] ?? 'NTKRestaurant') ?></strong>
    <br>
    Địa chỉ: <?= h($restaurant['address'] ?? '02 Võ Oanh, Thạnh Mỹ Tây, Hồ Chí Minh') ?>
    <br>
    Điện thoại: <?= h($restaurant['phone'] ?? '0777815075') ?>
    <br>
    Email: <?= h($restaurant['email'] ?? 'trangianguyen123@gmail.com') ?>
</footer>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const dateInput = document.getElementById('reservation_date');
    const timeInput = document.getElementById('reservation_time');
    const guestsInput = document.getElementById('guests');
    const areaInput = document.getElementById('area_id');

    const tableList = document.getElementById('tableList');
    const tableMessage = document.getElementById('tableMessage');
    const tableIdInput = document.getElementById('table_id');
    const selectedTableInfo = document.getElementById('selectedTableInfo');

    const form = document.getElementById('reservationForm');
    const submitButton = document.getElementById('submitButton');

    let requestNumber = 0;

    function clearSelectedTable() {
        tableIdInput.value = '';
        selectedTableInfo.style.display = 'none';
        selectedTableInfo.textContent = '';
    }

    function showMessage(message, type = '') {
        tableMessage.textContent = message;
        tableMessage.className = 'table-message';

        if (type === 'error') {
            tableMessage.classList.add('error-message');
        }

        if (type === 'success') {
            tableMessage.classList.add('success-message');
        }
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, function (char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];
        });
    }

    async function loadAvailableTables() {

        const date = dateInput.value;
        const time = timeInput.value;
        const guests = guestsInput.value;
        const areaId = areaInput.value;

        const currentRequest = ++requestNumber;

        tableList.innerHTML = '';
        clearSelectedTable();

        if (!date || !time || !guests || !areaId) {
            showMessage(
                'Vui lòng chọn ngày, giờ, số người và khu vực để xem bàn.'
            );
            return;
        }

        if (Number(guests) < 1 || Number(guests) > 30) {
            showMessage('Số lượng khách phải từ 1 đến 30.', 'error');
            return;
        }

        showMessage('Đang kiểm tra bàn phù hợp...');

        const params = new URLSearchParams({
            action: 'available_tables',
            date: date,
            time: time,
            guests: guests,
            area_id: areaId
        });

        try {
            const response = await fetch(
                'reservation.php?' + params.toString(),
                {
                    method: 'GET',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                }
            );

            const result = await response.json();

            if (currentRequest !== requestNumber) {
                return;
            }

            if (!response.ok || !result.success) {
                showMessage(
                    result.message || 'Không thể tải danh sách bàn.',
                    'error'
                );
                return;
            }

            renderTables(result.tables || []);

        } catch (error) {
            if (currentRequest !== requestNumber) {
                return;
            }

            showMessage(
                'Không thể kết nối đến máy chủ. Vui lòng thử lại.',
                'error'
            );
        }
    }

    function renderTables(tables) {

        tableList.innerHTML = '';
        clearSelectedTable();

        if (tables.length === 0) {
            showMessage(
                'Không có bàn phù hợp với số lượng khách trong khu vực này.',
                'error'
            );
            return;
        }

        let availableCount = 0;

        tables.forEach(function (table) {

            const isAvailable = Number(table.is_available) === 1;

            if (isAvailable) {
                availableCount++;
            }

            const item = document.createElement('div');
            item.className = 'table-option' +
                (isAvailable ? '' : ' unavailable');

            const input = document.createElement('input');
            input.type = 'radio';
            input.name = 'table_choice';
            input.id = 'table_' + table.id;
            input.value = table.id;
            input.disabled = !isAvailable;

            const label = document.createElement('label');
            label.htmlFor = input.id;

            const tableName = table.name || table.code || ('Bàn ' + table.id);
            const tableCode = table.code || ('B' + table.id);

            label.innerHTML = `
                <strong>${escapeHtml(tableName)}</strong>
                <span>Mã: ${escapeHtml(tableCode)}</span>
                <span>Sức chứa: ${escapeHtml(table.capacity)} người</span>
                <span class="table-state">
                    ${isAvailable ? 'Còn trống' : 'Đã được đặt'}
                </span>
            `;

            input.addEventListener('change', function () {
                if (this.checked) {
                    tableIdInput.value = this.value;

                    selectedTableInfo.style.display = 'block';
                    selectedTableInfo.textContent =
                        'Bạn đang chọn: ' + tableName +
                        ' (' + tableCode + ') - Sức chứa ' +
                        table.capacity + ' người.';
                }
            });

            item.appendChild(input);
            item.appendChild(label);
            tableList.appendChild(item);
        });

        if (availableCount > 0) {
            showMessage(
                'Tìm thấy ' + tables.length +
                ' bàn phù hợp, trong đó có ' +
                availableCount + ' bàn còn trống.',
                'success'
            );
        } else {
            showMessage(
                'Các bàn phù hợp trong khu vực này đã được đặt hết. Vui lòng đổi giờ hoặc khu vực.',
                'error'
            );
        }
    }

    dateInput.addEventListener('change', loadAvailableTables);
    timeInput.addEventListener('change', loadAvailableTables);
    guestsInput.addEventListener('change', loadAvailableTables);
    areaInput.addEventListener('change', loadAvailableTables);

    form.addEventListener('submit', function (event) {

        if (!tableIdInput.value) {
            event.preventDefault();

            showMessage(
                'Bạn cần chọn một bàn còn trống trước khi gửi yêu cầu.',
                'error'
            );

            tableList.scrollIntoView({
                behavior: 'smooth',
                block: 'center'
            });

            return;
        }

        submitButton.disabled = true;
        submitButton.textContent = 'Đang gửi yêu cầu...';
    });

    // Nếu trang được tải lại sau khi có lỗi, tải lại danh sách bàn.
    if (
        dateInput.value &&
        timeInput.value &&
        guestsInput.value &&
        areaInput.value
    ) {
        loadAvailableTables();
    }

});
</script>

</body>
</html>
