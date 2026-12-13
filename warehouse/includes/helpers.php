<?php

/**
 * Warehouse Management System - Các hàm dùng chung cho bảo mật, URL, session và dữ liệu.
 */

if (!function_exists('warehouse_base_url')) {
    function warehouse_base_url(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $appRoot = realpath(__DIR__ . '/..');
        $docReal = $docRoot !== '' ? realpath($docRoot) : false;

        if ($appRoot !== false && $docReal !== false) {
            $normApp = rtrim(str_replace('\\', '/', $appRoot), '/');
            $normDoc = rtrim(str_replace('\\', '/', $docReal), '/');

            if (stripos($normApp, $normDoc) === 0) {
                $rel = substr($normApp, strlen($normDoc));
                $cached = $rel === '' ? '' : '/' . ltrim($rel, '/');
                return $cached;
            }
        }

        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        if ($scriptName !== '' && preg_match('#^(.*?/warehouse)(?:/|$)#i', $scriptName, $m)) {
            $cached = $m[1];
            return $cached;
        }

        $cached = '/KDS/warehouse';
        return $cached;
    }
}

if (!function_exists('warehouse_url')) {
    function warehouse_url(string $path = ''): string
    {
        $base = rtrim(warehouse_base_url(), '/');
        $clean = ltrim($path, '/');
        if ($clean === '') {
            return $base === '' ? '/' : $base . '/';
        }
        return ($base === '' ? '' : $base) . '/' . $clean;
    }
}

if (!function_exists('kds_base_url')) {
    /** Lấy đường dẫn gốc của ứng dụng SmartDine KDS cha (chuẩn hóa / trên mọi HĐH, tránh // hoặc \). */
    function kds_base_url(): string
    {
        $whBase = rtrim(str_replace('\\', '/', warehouse_base_url()), '/');
        if ($whBase === '') {
            return '';
        }

        $parent = str_replace('\\', '/', dirname($whBase));
        if ($parent === '/' || $parent === '\\' || $parent === '.') {
            return '';
        }

        return rtrim($parent, '/');
    }
}

if (!function_exists('kds_url')) {
    /** Tạo URL an toàn trỏ về trang quản trị/ứng dụng SmartDine KDS cha. */
    function kds_url(string $path = ''): string
    {
        $base = kds_base_url();
        $clean = ltrim($path, '/');
        if ($clean === '') {
            return $base === '' ? '/' : $base . '/';
        }

        return ($base === '' ? '' : $base) . '/' . $clean;
    }
}

if (!function_exists('kds_asset_url')) {
    /** Tạo URL tài nguyên thuộc thư mục gốc KDS kèm version chống cache cũ. */
    function kds_asset_url(string $relativePath): string
    {
        $clean = ltrim($relativePath, '/\\');
        $fullPath = __DIR__ . '/../../' . $clean;
        $ver = is_file($fullPath) ? (string) filemtime($fullPath) : '1';
        return kds_url($clean) . '?v=' . $ver;
    }
}

if (!function_exists('asset_url')) {
    function asset_url(string $relativePath): string
    {
        $clean = ltrim($relativePath, '/\\');
        $fullPath = __DIR__ . '/../' . $clean;
        $ver = is_file($fullPath) ? (string) filemtime($fullPath) : '1';
        return warehouse_url($clean) . '?v=' . $ver;
    }
}

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('warehouse_is_https_request')) {
    /** Kiểm tra HTTPS trực tiếp hoặc qua reverse proxy (Cloudflare/Nginx). */
    function warehouse_is_https_request(): bool
    {
        $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $cfVisitor      = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || ($forwardedProto === 'https')
            || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on')
            || (strpos($cfVisitor, '"https"') !== false);
    }
}

if (!function_exists('warehouse_session_start')) {
    function warehouse_session_start(): void
    {
        require_once __DIR__ .
            '/../../includes/session-bootstrap.php';

        smartdineSessionStart();
    }
}

if (!function_exists('warehouse_try_kds_sso')) {
    function warehouse_try_kds_sso(mysqli $authConn): bool
    {
        warehouse_session_start();

        $userId = (int) ($_SESSION['user_id'] ?? 0);

        if ($userId <= 0) {
            return false;
        }

        $stmt = $authConn->prepare(
            'SELECT id, username, fullname, role, status
             FROM users
             WHERE id = ?
             LIMIT 1'
        );

        $stmt->bind_param('i', $userId);
        $stmt->execute();

        $user = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$user || ($user['status'] ?? '') !== 'active') {
            return false;
        }

        $role = strtolower(trim((string) ($user['role'] ?? '')));

        if (!in_array($role, ['admin', 'shift_manager'], true)) {
            return false;
        }

        $_SESSION['username'] = (string) $user['username'];
        $_SESSION['fullname'] = (string) (
            $user['fullname'] ?? $user['username']
        );
        $_SESSION['role'] = $role;
        $_SESSION['loggedin'] = true;
        $_SESSION['auth_src'] = 'smartdine_kds';

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return true;
    }
}

if (!function_exists('redirect_to')) {
    function redirect_to(string $relativePath): void
    {
        header('Location: ' . warehouse_url($relativePath));
        exit;
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        warehouse_session_start();
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('verify_csrf_token')) {
    function verify_csrf_token(?string $token): bool
    {
        warehouse_session_start();
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (!is_string($sessionToken) || $sessionToken === '' || !is_string($token) || $token === '') {
            return false;
        }
        return hash_equals($sessionToken, $token);
    }
}

if (!function_exists('require_csrf')) {
    function require_csrf(): void
    {
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!verify_csrf_token(is_string($token) ? $token : null)) {
            http_response_code(403);
            die('Phiên làm việc không hợp lệ hoặc đã hết hạn (CSRF). Vui lòng tải lại trang và thử lại.');
        }
    }
}

if (!function_exists('set_flash')) {
    function set_flash(string $key, string $message): void
    {
        warehouse_session_start();
        $_SESSION['_flash'][$key] = $message;
    }
}

if (!function_exists('get_flash')) {
    function get_flash(string $key): ?string
    {
        warehouse_session_start();
        if (!isset($_SESSION['_flash'][$key])) {
            return null;
        }
        $msg = (string) $_SESSION['_flash'][$key];
        unset($_SESSION['_flash'][$key]);
        return $msg;
    }
}

if (!function_exists('clear_output_buffers')) {
    function clear_output_buffers(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }
}

if (!function_exists('excel_safe')) {
    /**
     * Ngăn ngừa Spreadsheet/CSV Formula Injection khi xuất dữ liệu chuỗi.
     */
    function excel_safe($value)
    {
        if (is_int($value) || is_float($value) || $value === null) {
            return $value;
        }
        $str = (string) $value;
        if ($str === '') {
            return '';
        }
        $firstChar = substr($str, 0, 1);
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }
        return $str;
    }
}

if (!function_exists('content_disposition_header')) {
    function content_disposition_header(string $filename): string
    {
        $asciiFallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        if ($asciiFallback === '' || $asciiFallback === '.xlsx') {
            $asciiFallback = 'export.xlsx';
        }
        return 'Content-Disposition: attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }
}

if (!function_exists('parse_vnd_price')) {
    /**
     * Chuyển chuỗi giá VNĐ về số nguyên không âm; trả về null nếu không hợp lệ hoặc âm.
     */
    function parse_vnd_price($val): ?int
    {
        $s = trim((string) ($val ?? ''));
        if ($s === '') {
            return 0;
        }
        if (strpos($s, '-') !== false) {
            return null;
        }
        $s = str_ireplace(['đ', 'vnd', ' '], '', $s);

        if (preg_match('/k$/i', $s)) {
            $num = preg_replace('/[^0-9.,]/', '', rtrim($s, 'kK'));
            $num = str_replace(',', '.', $num);
            if ($num === '' || !is_numeric($num)) {
                return null;
            }
            $parsed = (int) round(((float) $num) * 1000);
            return $parsed >= 0 ? $parsed : null;
        }

        if (preg_match('/[a-zA-Z]/', $s)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $s);
        if ($digits === '') {
            return null;
        }
        return (int) $digits;
    }
}

if (!function_exists('table_has_column')) {
    function table_has_column(mysqli $conn, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return $cache[$key] = false;
        }

        $colEsc = $conn->real_escape_string($column);
        $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$colEsc}'");
        return $cache[$key] = ($res && $res->num_rows > 0);
    }
}

if (!function_exists('record_stock_transaction')) {
    function record_stock_transaction(
        mysqli $conn,
        int $productId,
        string $type,
        int $quantity,
        string $reason,
        ?string $reference,
        string $createdBy,
        ?string $createdAt = null
    ): void {
        if (!in_array($type, ['in', 'out'], true) || $quantity <= 0) {
            throw new InvalidArgumentException('Loại giao dịch hoặc số lượng không hợp lệ.');
        }

        $refVal = ($reference !== null && trim($reference) !== '') ? trim($reference) : null;
        $reasonVal = trim($reason) !== '' ? trim($reason) : ($type === 'in' ? 'Nhập kho' : 'Xuất kho');
        $actor = trim($createdBy) !== '' ? trim($createdBy) : 'system';

        if ($createdAt !== null && preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?$/', $createdAt) === 1) {
            $ts = strlen($createdAt) === 10 ? ($createdAt . ' ' . date('H:i:s')) : $createdAt;
            $stmt = $conn->prepare(
                "INSERT INTO stock_transactions (product_id, transaction_type, quantity, reason, reference, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param('isissss', $productId, $type, $quantity, $reasonVal, $refVal, $actor, $ts);
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO stock_transactions (product_id, transaction_type, quantity, reason, reference, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())"
            );
            $stmt->bind_param('isisss', $productId, $type, $quantity, $reasonVal, $refVal, $actor);
        }
        $stmt->execute();
        $stmt->close();
    }
}

if (!function_exists('parse_warehouse_import_date')) {
    /**
     * Phân tích cột Ngày tháng năm nhập từ Excel (serial number, dd/mm/yyyy, dd-mm-yyyy, yyyy-mm-dd).
     */
    function parse_warehouse_import_date($rawCell): ?string
    {
        if (is_int($rawCell) || is_float($rawCell) || (is_string($rawCell) && is_numeric(trim($rawCell)) && (float) trim($rawCell) > 1000)) {
            $num = (float) trim((string) $rawCell);
            if ($num >= 1 && $num <= 100000 && class_exists(\PhpOffice\PhpSpreadsheet\Shared\Date::class)) {
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($num)->format('Y-m-d');
                } catch (Throwable $e) {
                    return null;
                }
            }
        }

        $str = trim((string) ($rawCell ?? ''));
        if ($str === '') {
            return null;
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'Y/m/d', 'j/n/Y', 'j-n-Y'] as $fmt) {
            $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $str);
            if ($dt !== false && $dt->format($fmt) === $str) {
                return $dt->format('Y-m-d');
            }
        }

        return null;
    }
}

if (!function_exists('upsert_stock_alert')) {
    /**
     * Tạo hoặc cập nhật ngưỡng cảnh báo, đồng thời gộp sạch bản ghi trùng lặp nếu chưa có UNIQUE KEY.
     */
    function upsert_stock_alert(mysqli $conn, int $productId, int $minQuantity, int $isActive = 1): void
    {
        if ($minQuantity < 0) {
            throw new InvalidArgumentException('Ngưỡng cảnh báo tối thiểu phải >= 0.');
        }

        $stmt = $conn->prepare("SELECT id FROM stock_alerts WHERE product_id = ? ORDER BY id ASC");
        $stmt->bind_param('i', $productId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (!empty($rows)) {
            $primaryId = (int) $rows[0]['id'];
            $upd = $conn->prepare("UPDATE stock_alerts SET min_quantity = ?, is_active = ? WHERE id = ?");
            $upd->bind_param('iii', $minQuantity, $isActive, $primaryId);
            $upd->execute();
            $upd->close();

            if (count($rows) > 1) {
                $del = $conn->prepare("DELETE FROM stock_alerts WHERE product_id = ? AND id <> ?");
                $del->bind_param('ii', $productId, $primaryId);
                $del->execute();
                $del->close();
            }
            return;
        }

        $ins = $conn->prepare("INSERT INTO stock_alerts (product_id, min_quantity, is_active) VALUES (?, ?, ?)");
        $ins->bind_param('iii', $productId, $minQuantity, $isActive);
        $ins->execute();
        $ins->close();
    }
}

if (!function_exists('warehouse_svg')) {
    /**
     * Trả về icon SVG nội tuyến chuẩn giao diện SmartDine Kho (không dùng emoji/icon font).
     */
    function warehouse_svg(string $name, int $size = 16, string $extraClass = ''): string
    {
        static $paths = [
            'alert-triangle' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line>',
            'arrow-left'     => '<line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline>',
            'bar-chart'      => '<line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>',
            'calendar'       => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>',
            'check'          => '<polyline points="20 6 9 17 4 12"></polyline>',
            'check-circle'   => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>',
            'chevron-left'   => '<polyline points="15 18 9 12 15 6"></polyline>',
            'chevron-right'  => '<polyline points="9 18 15 12 9 6"></polyline>',
            'chevrons-left'  => '<polyline points="11 17 6 12 11 7"></polyline><polyline points="18 17 13 12 18 7"></polyline>',
            'chevrons-right' => '<polyline points="13 17 18 12 13 7"></polyline><polyline points="6 17 11 12 6 7"></polyline>',
            'clipboard'      => '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"></path><rect x="8" y="2" width="8" height="4" rx="1" ry="1"></rect><line x1="8" y1="11" x2="16" y2="11"></line><line x1="8" y1="15" x2="13" y2="15"></line>',
            'download'       => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line>',
            'edit'           => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>',
            'file-plus'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="18" x2="12" y2="12"></line><line x1="9" y1="15" x2="15" y2="15"></line>',
            'file-text'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline>',
            'folder-up'      => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path><polyline points="12 11 12 17"></polyline><polyline points="9 14 12 11 15 14"></polyline>',
            'history'        => '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>',
            'loader'         => '<line x1="12" y1="2" x2="12" y2="6"></line><line x1="12" y1="18" x2="12" y2="22"></line><line x1="4.93" y1="4.93" x2="7.76" y2="7.76"></line><line x1="16.24" y1="16.24" x2="19.07" y2="19.07"></line><line x1="2" y1="12" x2="6" y2="12"></line><line x1="18" y1="12" x2="22" y2="12"></line><line x1="4.93" y1="19.07" x2="7.76" y2="16.24"></line><line x1="16.24" y1="7.76" x2="19.07" y2="4.93"></line>',
            'package'        => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline><line x1="12" y1="22.08" x2="12" y2="12"></line>',
            'plus'           => '<line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line>',
            'save'           => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline>',
            'search'         => '<circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line>',
            'trash'          => '<polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>',
            'upload'         => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line>',
            'x-circle'       => '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>',
        ];

        $body = $paths[$name] ?? '';
        if ($body === '') {
            return '';
        }

        $safeSize = max(10, min(64, $size));
        $class = trim('wh-icon ' . $extraClass);

        return '<svg class="' . e($class) . '" width="' . $safeSize . '" height="' . $safeSize . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
    }
}

if (!function_exists('warehouse_flash_alert')) {
    /**
     * Render thông báo flash kèm icon SVG tương ứng trạng thái.
     */
    function warehouse_flash_alert(string $type, string $message): string
    {
        if ($message === '') {
            return '';
        }

        $meta = [
            'success' => ['class' => 'flash-success', 'icon' => 'check-circle'],
            'warning' => ['class' => 'flash-warning', 'icon' => 'alert-triangle'],
            'error'   => ['class' => 'flash-error',   'icon' => 'x-circle'],
        ];
        $chosen = $meta[$type] ?? $meta['error'];

        return '<div class="flash-alert ' . $chosen['class'] . '">'
            . warehouse_svg($chosen['icon'], 18)
            . '<span>' . e($message) . '</span>'
            . '</div>';
    }
}
