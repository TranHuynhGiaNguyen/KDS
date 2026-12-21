<?php

ob_start();

require_once __DIR__ . '/includes/session-bootstrap.php';

smartdineSessionStart();

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

/*
|--------------------------------------------------------------------------
| CẤU HÌNH CHUNG
|--------------------------------------------------------------------------
*/

$allowedPages = [
    'attendance',
    'bills',
    'staff',
    'table-order',
    'kitchen',
    'admin',
    'users',
    'dishes',
    'tables',
    'login',
    'home',
    'menu',
    'qr-order',
    'cart',
    'tracking',
    'reservation',
    'booking-history',
    'payment',
    'profile',
    'vouchers',
    'reservations',
    'ratings'
];

$pageTitles = [
    'attendance'   => 'Chấm công — NTKRestaurant',
    'login'        => 'Đăng nhập hệ thống — NTKRestaurant',
    'admin'        => 'Tổng quan Quản trị — NTKRestaurant',
    'users'        => 'Quản lý tài khoản nhân viên — NTKRestaurant',
    'dishes'       => 'Quản lý Thực đơn & Món ăn — NTKRestaurant',
    'tables'       => 'Quản lý Bàn & Khu vực — NTKRestaurant',
    'staff'        => 'Sơ đồ bàn & Vận hành — NTKRestaurant',
    'table-order'  => 'Chi tiết đơn hàng bàn — NTKRestaurant',
    'kitchen'      => 'Màn hình bếp KDS — NTKRestaurant',
    'bills'        => 'Lịch sử bill — NTKRestaurant',
    'menu'         => 'Thực đơn món ăn — NTKRestaurant',
    'cart'         => 'Giỏ hàng & Đặt món — NTKRestaurant',
    'tracking'     => 'Theo dõi món ăn — NTKRestaurant',
    'reservation'  => 'Đặt bàn trước — NTKRestaurant',
    'payment'      => 'Thanh toán đơn hàng — NTKRestaurant',
    'profile'      => 'Hồ sơ cá nhân — NTKRestaurant',
    'vouchers'     => 'Quản lý Mã giảm giá — NTKRestaurant',
    'reservations' => 'Quản lý đặt bàn — NTKRestaurant',
    'ratings'      => 'Đánh giá nhân viên — NTKRestaurant'

];

/*
|--------------------------------------------------------------------------
| HÀM HỖ TRỢ
|--------------------------------------------------------------------------
*/

if (!function_exists('assetUrl')) {
    function assetUrl(string $path): string
    {
        $file = __DIR__ . '/' . ltrim($path, '/');

        return $path . (
            is_file($file)
            ? '?v=' . filemtime($file)
            : ''
        );
    }
}

if (!function_exists('active')) {
    function active(string $name, string $page): string
    {
        return $name === $page ? 'active' : '';
    }
}

/*
|--------------------------------------------------------------------------
| XỬ LÝ ĐĂNG XUẤT
|--------------------------------------------------------------------------
| Phải xử lý trước khi xác định trang và phân quyền.
|--------------------------------------------------------------------------
*/

// Chặn đăng xuất bằng phương thức GET
if (
    (isset($_GET['logout']) && $_GET['logout'] === '1') ||
    (isset($_GET['action']) && $_GET['action'] === 'logout')
) {
    http_response_code(405);
    header('Allow: POST');
    exit('Phương thức đăng xuất không hợp lệ.');
}

// Xử lý đăng xuất bằng POST và CSRF
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' &&
    ($_POST['action'] ?? '') === 'logout'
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
        http_response_code(403);
        exit('CSRF token không hợp lệ.');
    }

    logoutUser();

    header('Location: index.php?page=login', true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| KHỞI TẠO CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/*
|--------------------------------------------------------------------------
| XÁC ĐỊNH TRANG
|--------------------------------------------------------------------------
*/

$page = isset($_GET['page'])
    ? trim((string) $_GET['page'])
    : '';

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' &&
    !isset($_POST['login_submit']) &&
    ($page === '' || $page === 'home')
) {
    header('Location: homepage/index.php');
    exit;
}

if ($page === 'reservation') {
    header('Location: homepage/reservation.php');
    exit;
}

if ($page === 'booking-history') {
    header('Location: homepage/booking-history.php');
    exit;
}

if ($page === 'qr-order') {
    $qrParam    = trim((string) ($_GET['qr'] ?? ''));
    $tableParam = trim((string) ($_GET['table'] ?? ''));
    $qs = [];
    if ($qrParam !== '') {
        $qs['qr'] = $qrParam;
    }
    if ($tableParam !== '') {
        $qs['table'] = $tableParam;
    }
    $targetUrl = 'qr-order.php' . ($qs !== [] ? ('?' . http_build_query($qs)) : '');
    header('Location: ' . $targetUrl);
    exit;
}

if (!in_array($page, $allowedPages, true)) {
    $page = isLoggedIn()
        ? getDefaultPageForRole(currentRole())
        : 'login';
}

/*
|--------------------------------------------------------------------------
| XỬ LÝ ĐĂNG NHẬP
|--------------------------------------------------------------------------
*/

$loginError = '';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['login_submit'])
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
        http_response_code(403);
        exit('Phiên đăng nhập không hợp lệ. Vui lòng tải lại trang.');
    }

    $username = is_string($_POST['username'] ?? null)
        ? trim($_POST['username'])
        : '';

    $password = is_string($_POST['password'] ?? null)
        ? $_POST['password']
        : '';

    if ($username === '' || $password === '') {

        $loginError = 'Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu.';
    } else {

        $result = loginUser($username, $password);

        if (!empty($result['success'])) {

            $role = currentRole();
            $defaultPage = getDefaultPageForRole($role);

            if (!in_array($defaultPage, $allowedPages, true)) {
                $defaultPage = 'login';
            }

            header('Location: index.php?page=' . urlencode($defaultPage));
            exit;
        }

        $loginError = $result['message']
            ?? 'Đăng nhập thất bại. Vui lòng thử lại.';
    }
}

/*
|--------------------------------------------------------------------------
| PHÂN QUYỀN RBAC
|--------------------------------------------------------------------------
*/

enforceAuthorization($page);

if (!in_array($page, $allowedPages, true)) {
    $page = isLoggedIn()
        ? getDefaultPageForRole(currentRole())
        : 'login';
}

/*
|--------------------------------------------------------------------------
| XÁC ĐỊNH GIAO DIỆN
|--------------------------------------------------------------------------
*/

$currentTitle = $pageTitles[$page] ?? 'NTKRestaurant System';

$isDashboard = in_array(
    $page,
    [
        'attendance',
        'staff',
        'table-order',
        'kitchen',
        'bills',
        'admin',
        'users',
        'payment',
        'dishes',
        'tables',
        'profile',
        'vouchers',
        'reservations',
        'ratings'
    ],
    true
);

$bodyClass = $page === 'login'
    ? 'login-page-body'
    : ($isDashboard ? 'dashboard-body' : 'customer-body');

/*
|--------------------------------------------------------------------------
| DANH SÁCH FILE TRANG
|--------------------------------------------------------------------------
*/

$dashboardPages = [
    'attendance'   => 'attendance.php',
    'staff'        => 'staff.php',
    'table-order'  => 'table-order.php',
    'kitchen'      => 'kitchen.php',
    'bills'        => 'bills.php',
    'admin'        => 'admin.php',
    'users'        => 'users.php',
    'payment'      => 'payment.php',
    'dishes'       => 'dishes.php',
    'tables'       => 'tables.php',
    'vouchers'     => 'vouchers.php',
    'reservations' => 'reservations.php',
    'ratings'      => 'ratings.php',
    'profile'      => 'profile.php'
];

$customerPages = [
    'menu'     => 'menu.php',
    'cart'     => 'cart.php',
    'tracking' => 'tracking.php'
];

/*
|--------------------------------------------------------------------------
| KIỂM TRA FILE TRANG
|--------------------------------------------------------------------------
*/

if ($page === 'login') {

    $pageFile = __DIR__ . '/pages/login.php';
} elseif ($isDashboard && isset($dashboardPages[$page])) {

    $pageFile = __DIR__ . '/pages/' . $dashboardPages[$page];
} elseif (isset($customerPages[$page])) {

    $pageFile = __DIR__ . '/pages/' . $customerPages[$page];
} else {

    $pageFile = '';
}

if ($pageFile !== '' && !is_file($pageFile)) {

    error_log('SmartDine: Không tìm thấy file trang: ' . $pageFile);

    http_response_code(500);

    exit('Lỗi hệ thống: Không tìm thấy nội dung trang.');
}

?>

<!doctype html>
<html lang="vi">

<head>

    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1">

    <title>
        <?= htmlspecialchars($currentTitle, ENT_QUOTES, 'UTF-8') ?>
    </title>

    <link
        rel="icon"
        type="image/png"
        href="<?= htmlspecialchars(assetUrl('assets/images/ntk-favicon.png'), ENT_QUOTES, 'UTF-8') ?>">

    <!-- CSS CHÍNH -->
    <link
        rel="stylesheet"
        href="<?= htmlspecialchars(assetUrl('assets/css/style.css'), ENT_QUOTES, 'UTF-8') ?>">

    <link
        rel="stylesheet"
        href="<?= htmlspecialchars(assetUrl('assets/css/mobile-nav.css'), ENT_QUOTES, 'UTF-8') ?>">

    <!-- ADMIN & ĐÁNH GIÁ -->
    <?php if (in_array($page, ['admin', 'ratings'], true)): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/revenue.css'), ENT_QUOTES, 'UTF-8') ?>">

    <?php endif; ?>

    <?php if ($page === 'admin'): ?>

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/ai-report.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- SƠ ĐỒ BÀN -->
    <?php if (in_array($page, ['staff', 'tables'], true)): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/visual-floor.css'), ENT_QUOTES, 'UTF-8') ?>">

    <?php endif; ?>

    <?php if ($page === 'tables'): ?>

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/vendor/qrcode.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- THANH TOÁN -->
    <?php if ($page === 'payment'): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/payment.css'), ENT_QUOTES, 'UTF-8') ?>">

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/receipt.css'), ENT_QUOTES, 'UTF-8') ?>">

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/vendor/qrcode.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/payment.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- BẾP KDS -->
    <?php if ($page === 'kitchen'): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/kitchen.css'), ENT_QUOTES, 'UTF-8') ?>">

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/orders.css'), ENT_QUOTES, 'UTF-8') ?>">

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/kitchen.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- LỊCH SỬ BILL -->
    <?php if ($page === 'bills'): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/orders.css'), ENT_QUOTES, 'UTF-8') ?>">

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/bills.css'), ENT_QUOTES, 'UTF-8') ?>">

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/receipt.css'), ENT_QUOTES, 'UTF-8') ?>">

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/bills.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- CHI TIẾT ĐƠN HÀNG -->
    <?php if ($page === 'table-order'): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/receipt.css'), ENT_QUOTES, 'UTF-8') ?>">

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/orders.css'), ENT_QUOTES, 'UTF-8') ?>">

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/vendor/qrcode.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

        <script
            defer
            src="<?= htmlspecialchars(assetUrl(currentRole() === 'staff' ? 'assets/js/order-items.js' : 'assets/js/order-items-classic.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- THAO TÁC BÀN -->
    <?php if (in_array($page, ['staff', 'table-order'], true)): ?>

        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/table-actions.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

    <?php endif; ?>

    <!-- GIAO DIỆN KHÁCH HÀNG -->
    <?php if (!$isDashboard && $page !== 'login'): ?>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/ai-ordering.css'), ENT_QUOTES, 'UTF-8') ?>">

    <?php endif; ?>

    <?php if ($page === 'attendance'): ?>
        <script defer
            src="<?= htmlspecialchars(
                        assetUrl('assets/js/vendor/qrcode.js'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"></script>
        <link rel="stylesheet"
            href="<?= htmlspecialchars(
                        assetUrl('assets/css/attendance-management.css'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">
        <script defer
            src="<?= htmlspecialchars(
                        assetUrl('assets/js/attendance-management.js'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"></script>
        <link rel="stylesheet"
            href="<?= htmlspecialchars(
                        assetUrl('assets/css/attendance-schedule.css'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">
        <script defer
            src="<?= htmlspecialchars(
                        assetUrl('assets/js/attendance-schedule.js'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"></script>

        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(
                        assetUrl('assets/css/attendance.css'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">

        <script
            defer
            src="<?= htmlspecialchars(
                        assetUrl('assets/js/attendance.js'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"></script>

    <?php endif; ?>

    <!-- POS QR CHẤM CÔNG CHO ADMIN / QUẢN LÝ CA -->
    <?php if ($isDashboard && isManagerOrAdmin()): ?>
        <?php if (!in_array($page, ['tables', 'payment', 'table-order', 'attendance'], true)): ?>
            <script
                defer
                src="<?= htmlspecialchars(assetUrl('assets/js/vendor/qrcode.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
        <?php endif; ?>
        <link
            rel="stylesheet"
            href="<?= htmlspecialchars(assetUrl('assets/css/pos-qr-attendance.css'), ENT_QUOTES, 'UTF-8') ?>">
        <script
            defer
            src="<?= htmlspecialchars(assetUrl('assets/js/pos-qr-attendance.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
    <?php endif; ?>

    <!-- JAVASCRIPT CHUNG -->
    <script
        defer
        src="<?= htmlspecialchars(assetUrl('assets/js/mobile-drawer.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
    <script
        defer
        src="<?= htmlspecialchars(assetUrl('assets/js/app.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

</head>

<body class="<?= htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8') ?>">

    <?php if ($page === 'login'): ?>

        <?php include $pageFile; ?>

    <?php elseif ($isDashboard): ?>

        <!-- SIDEBAR -->
        <?php include __DIR__ . '/includes/sidebar.php'; ?>

        <main class="dashboard-main">

            <!-- THÔNG BÁO LỖI -->
            <?php if (!empty($_SESSION['flash_error'])): ?>

                <div class="flash-alert flash-error">

                    <svg
                        width="20"
                        height="20"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="8" x2="12" y2="12"></line>
                        <line x1="12" y1="16" x2="12.01" y2="16"></line>
                    </svg>

                    <span>
                        <?= htmlspecialchars($_SESSION['flash_error'], ENT_QUOTES, 'UTF-8') ?>
                    </span>

                </div>

                <?php unset($_SESSION['flash_error']); ?>

            <?php endif; ?>

            <!-- THÔNG BÁO THÀNH CÔNG -->
            <?php if (!empty($_SESSION['flash_success'])): ?>

                <div class="flash-alert flash-success">

                    <svg
                        width="20"
                        height="20"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>

                    <span>
                        <?= htmlspecialchars($_SESSION['flash_success'], ENT_QUOTES, 'UTF-8') ?>
                    </span>

                </div>

                <?php unset($_SESSION['flash_success']); ?>

            <?php endif; ?>


            <!-- NỘI DUNG TRANG -->
            <?php
            if ($page === 'attendance') {
                define('SMARTDINE_ATTENDANCE_PAGE', true);
            }

            include $pageFile;
            ?>


        </main>

        <?php
        if (isManagerOrAdmin()) {
            include __DIR__ . '/includes/pos-qr-attendance-widget.php';
        }
        ?>

    <?php else: ?>

        <!-- THANH ĐIỀU HƯỚNG KHÁCH HÀNG -->
        <?php include __DIR__ . '/includes/customer-nav.php'; ?>

        <main class="customer-main">

            <?php include $pageFile; ?>

        </main>

        <!-- AI ORDERING WIDGET -->
        <?php include __DIR__ . '/includes/customer-ai-widget.php'; ?>

    <?php endif; ?>

</body>

</html>