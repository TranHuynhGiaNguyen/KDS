<?php

/**
 * SmartDine - Hệ thống Xác thực & Phân quyền theo Vai trò (RBAC)
 */

require_once __DIR__ . '/session-bootstrap.php';
smartdineSessionStart();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/login-throttle.php';

/*
|--------------------------------------------------------------------------
| CẤU HÌNH VAI TRÒ
|--------------------------------------------------------------------------
*/

if (!defined('SMARTDINE_ROLES')) {
    define('SMARTDINE_ROLES', [
        'admin',
        'shift_manager',
        'staff',
        'kitchen'
    ]);
}

/*
|--------------------------------------------------------------------------
| KIỂM TRA ĐĂNG NHẬP
|--------------------------------------------------------------------------
*/

function isLoggedIn(): bool
{
    return isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] > 0;
}

/*
|--------------------------------------------------------------------------
| LẤY THÔNG TIN NGƯỜI DÙNG
|--------------------------------------------------------------------------
*/

function currentUser(): ?array
{
    if (!isLoggedIn()) {
        return null;
    }

    return [
        'id'       => $_SESSION['user_id'] ?? null,
        'username' => $_SESSION['username'] ?? '',
        'fullname' => $_SESSION['fullname'] ?? '',
        'role'     => $_SESSION['role'] ?? 'staff',
        'email'    => $_SESSION['email'] ?? '',
        'phone'    => $_SESSION['phone'] ?? ''
    ];
}

/*
|--------------------------------------------------------------------------
| LẤY VAI TRÒ
|--------------------------------------------------------------------------
*/

function currentRole(): ?string
{
    return isLoggedIn()
        ? ($_SESSION['role'] ?? null)
        : null;
}

function isAdmin(): bool
{
    return currentRole() === 'admin';
}

function isShiftManager(): bool
{
    return currentRole() === 'shift_manager';
}

function isManagerOrAdmin(): bool
{
    return in_array(currentRole(), ['admin', 'shift_manager'], true);
}

function isStaff(): bool
{
    return currentRole() === 'staff';
}

function isKitchen(): bool
{
    return currentRole() === 'kitchen';
}

/*
|--------------------------------------------------------------------------
| TÊN VAI TRÒ
|--------------------------------------------------------------------------
*/

function getRoleName($role): string
{
    switch ($role) {
        case 'admin':
            return 'Quản trị viên';

        case 'shift_manager':
            return 'Quản lý ca';

        case 'kitchen':
            return 'Đầu bếp KDS';

        case 'staff':
            return 'Nhân viên phục vụ';

        default:
            return 'Không xác định';
    }
}

/*
|--------------------------------------------------------------------------
| BADGE VAI TRÒ
|--------------------------------------------------------------------------
*/

function getRoleBadgeHtml($role): string
{
    switch ($role) {
        case 'admin':
            return '<span class="role-badge role-admin"><i class="role-dot"></i> Quản trị viên</span>';

        case 'shift_manager':
            return '<span class="role-badge role-shift-manager"><i class="role-dot"></i> Quản lý ca</span>';

        case 'kitchen':
            return '<span class="role-badge role-kitchen"><i class="role-dot"></i> Bếp KDS</span>';

        case 'staff':
            return '<span class="role-badge role-staff"><i class="role-dot"></i> Phục vụ</span>';

        default:
            return '<span class="role-badge">Không xác định</span>';
    }
}

/*
|--------------------------------------------------------------------------
| BADGE TRẠNG THÁI
|--------------------------------------------------------------------------
*/

function getStatusBadgeHtml($status): string
{
    if ($status === 'active') {
        return '<span class="status-badge status-active"><span class="status-indicator"></span> Đang hoạt động</span>';
    }

    return '<span class="status-badge status-inactive"><span class="status-indicator"></span> Đã khóa</span>';
}

/*
|--------------------------------------------------------------------------
| XỬ LÝ ĐĂNG NHẬP
|--------------------------------------------------------------------------
*/


function loginUser($username, $password): array
{
    $username = trim((string) $username);
    $password = (string) $password;

    if ($username === '' || $password === '') {
        return [
            'success' => false,
            'message' => 'Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu!'
        ];
    }

    $invalid = [
        'success' => false,
        'message' => 'Tài khoản hoặc mật khẩu không chính xác!'
    ];

    try {
        $pdo = getDbConnection();

        if (!$pdo) {
            throw new RuntimeException('Database unavailable.');
        }

        $user = getUserByUsername($username);
        $userId = $user ? (int) $user['id'] : null;
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        $role = $user['role'] ?? '';
        $storedPassword = (string) ($user['password'] ?? '');

        $result = kdsLoginThrottle(
            $pdo,
            $userId,
            $ip,
            static function () use (
                $user,
                $role,
                $password,
                $storedPassword
            ): bool {
                if (
                    !$user ||
                    ($user['status'] ?? '') !== 'active' ||
                    !in_array($role, SMARTDINE_ROLES, true)
                ) {
                    return false;
                }

                return $storedPassword !== '' &&
                    password_verify($password, $storedPassword);
            }
        );

        // Periodically remove expired records.
        try {
            if (random_int(1, 100) === 1) {
                kdsLoginThrottleCleanup($pdo);
            }
        } catch (Throwable $cleanupError) {
            error_log('Login throttle cleanup failed.');
        }

        if ($result['blocked']) {
            $retryAfter = max(1, (int) $result['retry_after']);

            return [
                'success' => false,
                'message' => 'Quá nhiều lần đăng nhập sai. Vui lòng thử lại sau '
                    . $retryAfter . ' giây.'
            ];
        }

        if (!$result['success']) {
            return $invalid;
        }

        if (
            password_needs_rehash(
                $storedPassword,
                PASSWORD_DEFAULT
            )
        ) {
            updateUserPassword($user['id'], $password);
        }

        updateLastLogin($user['id']);

        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Session regeneration failed.');
        }

        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['fullname'] = $user['fullname'];
        $_SESSION['role'] = $role;
        $_SESSION['phone'] = $user['phone'] ?? '';
        $_SESSION['email'] = $user['email'] ?? '';

        $_SESSION['staff_user'] = $user['username'];
        $_SESSION['staff_name'] = $user['fullname'];

        unset($user['password']);

        return [
            'success' => true,
            'message' => 'Đăng nhập thành công!',
            'user' => $user
        ];
    } catch (Throwable $e) {
        error_log('SmartDine authentication failed.');

        return [
            'success' => false,
            'message' => 'Hệ thống đăng nhập tạm thời không khả dụng. Vui lòng thử lại sau.'
        ];
    }
}


/*
|--------------------------------------------------------------------------
| ĐĂNG XUẤT
|--------------------------------------------------------------------------
*/

function logoutUser(): void
{
    require_once __DIR__ . '/session-logout.php';

    smartdineDestroyCurrentSession();
}

/*
|--------------------------------------------------------------------------
| TRANG MẶC ĐỊNH THEO VAI TRÒ
|--------------------------------------------------------------------------
*/

function getDefaultPageForRole($role): string
{
    switch ($role) {
        case 'admin':
        case 'shift_manager':
            return 'admin';

        case 'kitchen':
            return 'kitchen';

        case 'staff':
            return 'staff';

        default:
            return 'login';
    }
}

/*
|--------------------------------------------------------------------------
| DANH SÁCH QUYỀN TRUY CẬP
|--------------------------------------------------------------------------
*/

function getRolePermissions(): array
{
    return [

        /*
        |--------------------------------------------------------------------------
        | QUẢN TRỊ VIÊN
        |--------------------------------------------------------------------------
        */

        'admin' => [
            'attendance',
            'admin',
            'users',
            'dishes',
            'tables',
            'staff',
            'table-order',
            'kitchen',
            'bills',
            'menu',
            'cart',
            'tracking',
            'reservation',
            'payment',
            'profile',
            'vouchers',
            'reservations',
            'ratings'
        ],

        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ CA (Tất cả chức năng trừ Mã khuyến mãi & Quản lý tài khoản NV)
        |--------------------------------------------------------------------------
        */

        'shift_manager' => [
            'attendance',
            'admin',
            'dishes',
            'tables',
            'staff',
            'table-order',
            'kitchen',
            'bills',
            'menu',
            'cart',
            'tracking',
            'reservation',
            'reservations',
            'payment',
            'ratings',
            'profile'
        ],

        /*
        |--------------------------------------------------------------------------
        | NHÂN VIÊN PHỤC VỤ
        |--------------------------------------------------------------------------
        */

        'staff' => [
            'attendance',
            'staff',
            'table-order',
            'bills',
            'menu',
            'cart',
            'tracking',
            'reservation',
            'reservations',
            'payment',
            'profile'
        ],

        /*
        |--------------------------------------------------------------------------
        | NHÂN VIÊN BẾP
        |--------------------------------------------------------------------------
        */

        'kitchen' => [
            'attendance',
            'kitchen',
            'bills',
            'menu',
            'profile'
        ]
    ];
}

/*
|--------------------------------------------------------------------------
| KIỂM TRA QUYỀN TRUY CẬP TRANG
|--------------------------------------------------------------------------
*/

function canRoleAccessPage($role, $page): bool
{
    $permissions = getRolePermissions();

    if (!isset($permissions[$role])) {
        return false;
    }

    return in_array(
        $page,
        $permissions[$role],
        true
    );
}

/*
|--------------------------------------------------------------------------
| TÊN HIỂN THỊ CÁC TRANG
|--------------------------------------------------------------------------
*/

if (!defined('PAGE_LABELS')) {
    define('PAGE_LABELS', [

        'login'        => 'Đăng nhập',

        'staff'        => 'Sơ đồ bàn',

        'table-order'  => 'Đơn hàng / Bàn',

        'payment'      => 'Thanh toán',

        'kitchen'      => 'Màn hình bếp',

        'bills'        => 'Lịch sử bill',

        'admin'        => 'Tổng quan quản trị',

        'users'        => 'Quản lý nhân viên',

        'dishes'       => 'Quản lý thực đơn',

        'tables'       => 'Quản lý bàn & khu vực',

        'menu'         => 'Thực đơn',

        'cart'         => 'Giỏ hàng',

        'tracking'     => 'Theo dõi đơn hàng',

        'reservation'  => 'Đặt bàn',

        'profile'      => 'Hồ sơ cá nhân',

        'vouchers'     => 'Quản lý mã giảm giá',

        'reservations' => 'Quản lý đặt bàn',

        'ratings'      => 'Đánh giá nhân viên'
    ]);
}

/*
|--------------------------------------------------------------------------
| DANH SÁCH TRANG BẮT BUỘC ĐĂNG NHẬP
|--------------------------------------------------------------------------
*/

function getProtectedPages(): array
{
    return [
        'staff',
        'table-order',
        'kitchen',
        'admin',
        'users',
        'payment',
        'dishes',
        'tables',
        'bills',
        'profile',
        'vouchers',
        'reservations',
        'ratings'
    ];
}

/*
|--------------------------------------------------------------------------
| KIỂM TRA VÀ ĐIỀU HƯỚNG PHÂN QUYỀN
|--------------------------------------------------------------------------
*/

function enforceAuthorization(&$page): void
{
    $isAuthed = isLoggedIn();

    $role = currentRole();

    /*
    |--------------------------------------------------------------------------
    | NGƯỜI CHƯA ĐĂNG NHẬP
    |--------------------------------------------------------------------------
    */

    if (!$isAuthed) {

        $protectedPages = getProtectedPages();

        if (
            in_array($page, $protectedPages, true) ||
            empty($page)
        ) {
            $page = 'login';
        }

        return;
    }

    /*
    |--------------------------------------------------------------------------
    | KIỂM TRA VAI TRÒ SESSION
    |--------------------------------------------------------------------------
    */

    if (!in_array($role, SMARTDINE_ROLES, true)) {

        logoutUser();

        $page = 'login';

        return;
    }

    /*
    |--------------------------------------------------------------------------
    | ĐIỀU HƯỚNG KHI ĐÃ ĐĂNG NHẬP
    |--------------------------------------------------------------------------
    */

    if (empty($page) || $page === 'login') {

        $page = getDefaultPageForRole($role);

        return;
    }

    /*
    |--------------------------------------------------------------------------
    | KIỂM TRA QUYỀN TRUY CẬP
    |--------------------------------------------------------------------------
    */

    if (!canRoleAccessPage($role, $page)) {

        $pageLabel = PAGE_LABELS[$page] ?? $page;

        $_SESSION['flash_error'] =
            'Bạn không có quyền truy cập chức năng "' .
            $pageLabel .
            '"!';

        $page = getDefaultPageForRole($role);

        return;
    }
}
